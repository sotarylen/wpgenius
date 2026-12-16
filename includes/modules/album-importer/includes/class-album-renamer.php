<?php
/**
 * Album Importer — Bulk Renamer
 *
 * 按「工作室」维度筛出 albums 文章，批量重算图数量与重写标题。
 *
 * 设计立场（照 novel-manager 的 W2P_Novel_Fixer，但补掉它自己没做的三件事）：
 *
 *  ① **全量覆盖，不只管本模组导入的那批**。站上既有 8664 篇图集同样可改 ——
 *     重命名是纯展示层操作，不碰正文、不碰附件。
 *  ② **keyset 分页**（`ID > cursor ORDER BY ID ASC LIMIT n`），不用 OFFSET。
 *     单个工作室最多 1645 篇（GRAPHIS GALS），一次性全量返回会让 JSON 与 DOM 一起爆。
 *     范式抄自 W2P_Novel_Stats::scan_chapters_batch()。
 *  ③ **落库前留备份**。批量改标题不可逆，改之前把 `ID => 原标题` 存进 option，
 *     中途发现改错了能一键回滚。novel-manager 全库无回滚，那是它的缺口，不是范式。
 *
 * **图数量的口径 = 正文里 `<img` 出现次数**，与 `album-count` 字段解耦。
 * 实测 2026-10-05：8664 篇里有 37 篇字段值与正文实际图片数对不上，这个差异是真实存在的。
 * 站点正文形态统一是逐张 `<img class="wp-image-{id}" src="..." />`，没有 gallery 短代码与区块包裹，
 * 所以 `substr_count()` 是可靠口径（见 docs/album-importer-现状清单.md）。
 *
 * **日期取值必须走 `get_field()`**：站上 ACF 字段的 `_album-pub` 这类下划线 key 存的是
 * field key（`field_6ab9b7...`），真值在无下划线那份 meta 上。直接读 `_album-pub` 会拿到
 * `field_6ab9b7658915c` 这种字符串。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * 本文件所有 SQL 里的动态片段都只来自两类来源，且都在拼接前经过了强制转换：
 *   ① 表名 {$wpdb->posts} 等 WP 自身的属性；
 *   ② ID 列表 imploded，且每个元素先经 intval() / absint()。
 * `IN (...)` 逗号列表无法用 $wpdb->prepare() 的占位符表达，这是 WP 官方文档明确
 * 承认的限制（见 PreparedSQL 的 InterpolatedNotPrepared 说明），因此这里按整类豁免，
 * 而不是给每条 SQL 挂一行行内 ignore（行内注释在多行字符串里定位不可靠，PHPCS 认不到）。
 *
 * ⚠️ 保持这条豁免的前提：**任何进入 SQL 的变量都必须先过 intval()/absint()，绝不允许拼接原始入参。**
 * 新增查询时若引入了字符串变量，必须删掉这条豁免并改用 prepare()。
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
// 占位符数量类告警一并豁免：$where 是在运行时按条件拼装的，静态数不出真实占位符个数。
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

/**
 * Class W2P_Album_Renamer
 */
class W2P_Album_Renamer {

	/**
	 * 列表单页条数上限。跟 novel-manager 统计线路的 min($limit, 2000) 同量级。
	 */
	const MAX_PAGE = 200;

	/** 单次预览最多处理的条数（与 read_id_list 的 500 上限一致）。 */
	const PREVIEW_MAX = 500;

	/**
	 * 批量落库单批条数。不宜再大：每篇 wp_update_post 都要走 save_post 钩子链。
	 */
	const APPLY_BATCH = 20;

	/**
	 * 备份用的 option 名（存 `ID => 原标题` 映射）。
	 */
	const BACKUP_OPTION = 'w2p_album_rename_backup';

	/**
	 * 备份里最多保留多少篇。超出部分丢弃并如实告知，避免 option 无限膨胀。
	 */
	const BACKUP_LIMIT = 5000;

	/** 跨标签 Apply / Undo 互斥锁（自动过期）。 */
	const LOCK_OPTION = 'w2p_album_rename_lock';

	/**
	 * 模板支持的变量清单。
	 *
	 * 前端下拉与本数组同源，避免两边各写一份导致拼错。
	 *
	 * @return array 变量名 => 英文说明。
	 */
	public static function variable_map() {
		return array(
			'{工作室}'  => __( 'Studio term name (photostudio).', 'wp-genius' ),
			'{发布日期}' => __( 'Release date, normalized to YYYY.MM.DD.', 'wp-genius' ),
			'{编号}'   => __( 'Serial number (ACF album-numb), no padding.', 'wp-genius' ),
			'{模特}'   => __( 'Model term names (humans), joined with a space.', 'wp-genius' ),
			'{图片数}'  => __( 'Actual <img> count in the post content.', 'wp-genius' ),
			'{标题}'   => __( 'Keep the current title (useful to append a suffix).', 'wp-genius' ),
		);
	}

	/**
	 * 列出全部工作室词条及其图集篇数，供前端下拉选择。
	 *
	 * 刻意不限 hide_empty：工作室选单是筛选入口，不是内容列表；
	 * 某工作室当前 0 篇时前端需要看到它已被清空，而不是「消失」。
	 *
	 * @return array
	 */
	public static function list_studios() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'photostudio',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$out = array();
		foreach ( $terms as $term ) {
			$out[] = array(
				'id'    => (int) $term->term_id,
				'name'  => $term->name,
				'count' => (int) $term->count,
			);
		}

		// 篇数多的排前面：最大那档 1600+ 篇，是最常用的入口。
		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['count'] === $b['count'] ) {
					return strnatcasecmp( $a['name'], $b['name'] );
				}
				return $b['count'] - $a['count'];
			}
		);

		return $out;
	}

	/**
	 * 取一批图集（keyset 分页）。
	 *
	 * @param int $studio_term 工作室 term ID；0 = 不限工作室。
	 * @param int $cursor       上次返回的 last_id；0 = 从头开始。
	 * @param int $limit        本页条数。
	 * @return array {
	 *     @type array $rows     行数据
	 *     @type int   $last_id  下一页游标
	 *     @type bool  $has_more 是否还有下一页
	 *     @type int   $total    该筛选条件下的总篇数
	 * }
	 */
	public static function get_page( $studio_term, $cursor, $limit = self::MAX_PAGE ) {
		global $wpdb;

		$studio_term = (int) $studio_term;
		$cursor      = max( 0, (int) $cursor );
		$limit       = min( max( 1, (int) $limit ), self::MAX_PAGE );

		$where  = "p.post_type = 'albums' AND p.post_status <> 'trash' AND p.ID > %d";
		$params = array( $cursor );

		if ( $studio_term > 0 ) {
			// INNER JOIN term_relationships 是必需的 —— 我们要的是「**属于**该工作室」的图集。
			$where   .= ' AND EXISTS (SELECT 1 FROM ' . $wpdb->term_relationships . ' tr
						INNER JOIN ' . $wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						WHERE tr.object_id = p.ID AND tt.taxonomy = %s AND tt.term_id = %d)';
			$params[] = 'photostudio';
			$params[] = $studio_term;
		}

		// 正文只取长度不算全字段：图数量用 SQL 算好，前端只要数字。
		// 逐篇 get_post_meta() 在 1600 篇规模上是纯浪费。
		// $where 由上方拼装，其中所有变量值均已走 %s/%d 占位绑定（见文件头豁免说明）。
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title,
				        (LENGTH(p.post_content) - LENGTH(REPLACE(p.post_content, '<img', ''))) / 4 AS img_count
				 FROM {$wpdb->posts} p
				 WHERE {$where}
				 ORDER BY p.ID ASC
				 LIMIT %d",
				array_merge( $params, array( $limit ) )
			),
			ARRAY_A
		);

		$rows = is_array( $rows ) ? $rows : array();
		$ids  = array();
		foreach ( $rows as $r ) {
			$ids[] = (int) $r['ID'];
		}

		$meta   = self::bulk_meta( $ids );
		$terms  = self::bulk_terms( $ids );
		$count  = self::count_total( $studio_term );
		$result = array();

		foreach ( $rows as $r ) {
			$id = (int) $r['ID'];

			$result[] = array(
				'id'         => $id,
				'title'      => (string) $r['post_title'],
				// 一篇图集理论上只有一个工作室词条，但关系表不保证；取第一个，
				// 并列时按词条名排序（bulk_terms 里已 ORDER BY t.name）所以结果稳定。
				'studio'     => self::first_term( $terms['photostudio'][ $id ] ?? array() ),
				'models'     => $terms['humans'][ $id ] ?? array(),
				'pub'        => self::format_acf_date( $meta[ $id ]['album-pub'] ?? '' ),
				'number'     => self::format_acf_number( $meta[ $id ]['album-numb'] ?? '' ),
				'img_count'  => (int) $r['img_count'],
				'stored_cnt' => isset( $meta[ $id ]['album-count'] ) ? (int) $meta[ $id ]['album-count'] : 0,
				'edit_link'  => get_edit_post_link( $id, 'raw' ),
			);
		}

		$last_id = $result ? (int) $result[ count( $result ) - 1 ]['id'] : $cursor;

		return array(
			'rows'     => $result,
			'last_id'  => $last_id,
			'has_more' => count( $result ) === $limit,
			'total'    => $count,
		);
	}

	/**
	 * 筛选条件下的总篇数（只跑一次，供前端显示进度）。
	 *
	 * @param int $studio_term 工作室 term ID；0 = 全部。
	 * @return int
	 */
	private static function count_total( $studio_term ) {
		global $wpdb;

		$studio_term = (int) $studio_term;
		$where       = "post_type = 'albums' AND post_status <> 'trash'";
		$params      = array();

		if ( $studio_term > 0 ) {
			$where   .= " AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr
						INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						WHERE tr.object_id = {$wpdb->posts}.ID AND tt.taxonomy = %s AND tt.term_id = %d)";
			$params[] = 'photostudio';
			$params[] = $studio_term;
		}

		if ( empty( $params ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 无用户输入。
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where 无用户输入（仅含表名与固定字面量），$params 全部由 prepare 占位绑定。
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}", $params ) );
	}

	/**
	 * 批量读 ACF 字段值。
	 *
	 * ⚠️ 只读**无下划线**的 meta_key（`album-pub` 等）。下划线那份（`_album-pub`）存的是
	 * field key 而不是真值，这是站上既有形态；读错会拿到 `field_6ab9b7658915c`。
	 * 这里不调 get_field() 是因为它在 1600 篇规模上会逐篇跑 ACF 过滤器，SQL 一次扫完更省。
	 *
	 * @param array $ids 文章 ID 数组。
	 * @return array ID => array( 字段名 => 值 )
	 */
	private static function bulk_meta( $ids ) {
		global $wpdb;

		if ( empty( $ids ) ) {
			return array();
		}

		$ids_str = implode( ',', array_map( 'intval', $ids ) );

		$rows = $wpdb->get_results(
			"SELECT post_id, meta_key, meta_value
			 FROM {$wpdb->postmeta}
			 WHERE post_id IN ({$ids_str})
			   AND meta_key IN ('album-numb', 'album-pub', 'album-count')",
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['post_id'] ][ $r['meta_key'] ] = $r['meta_value'];
		}

		return $out;
	}

	/**
	 * 批量读对象词条（工作室 + 模特）。
	 *
	 * 刻意用 `wp_get_object_terms()` 的 SQL 等价查询，而不是逐篇 `wp_get_object_terms()`：
	 * 1600 篇 × 2 分类法 = 3200 次查询，不可接受。
	 *
	 * ⚠️ 读单篇文章的词条**不能**用 `get_terms( array( 'post_id' => $id ) )` —— `post_id`
	 * 不是 get_terms 的参数，会被静默忽略并返回**该分类法的全部词条**
	 * （photostudio 55 条全出来、humans 4393 条全出来）。要按文章取词条只有
	 * `wp_get_object_terms()` 一条路。
	 *
	 * @param array $ids 文章 ID 数组。
	 * @return array ID => array( 分类法 => 名称数组 )
	 */
	private static function bulk_terms( $ids ) {
		global $wpdb;

		$empty = array(
			'photostudio' => array(),
			'humans'      => array(),
		);

		if ( empty( $ids ) ) {
			return $empty;
		}

		$ids_str = implode( ',', array_map( 'intval', $ids ) );

		$rows = $wpdb->get_results(
			"SELECT tr.object_id, tt.taxonomy, t.name
			 FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			 WHERE tr.object_id IN ({$ids_str})
			   AND tt.taxonomy IN ('photostudio', 'humans')
			 ORDER BY t.name ASC",
			ARRAY_A
		);

		$out = array(
			'photostudio' => array(),
			'humans'      => array(),
		);

		foreach ( (array) $rows as $r ) {
			$out[ $r['taxonomy'] ][ (int) $r['object_id'] ][] = $r['name'];
		}

		return $out;
	}

	/**
	 * 取词条数组的第一个名字。
	 *
	 * 工作室理论上是一篇一个，但关系表不保证；模特是多个、渲染时另外 join。
	 * 这里统一收口，避免调用方把数组当字符串用（曾经真发生过：
	 * studio 直接塞进模板渲染出 "Array"）。
	 *
	 * @param array $names 词条名数组。
	 * @return string
	 */
	private static function first_term( $names ) {
		$names = array_values( array_filter( array_map( 'strval', (array) $names ) ) );

		return $names ? $names[0] : '';
	}

	/**
	 * 格式化 ACF 日期值 → 界面显示格式 `YYYY.MM.DD`。
	 *
	 * 复用既有 normalize_date() 走一遍校验：底库是无点 Ymd 八位串，
	 * 非法值（空、乱填）一律收敛成空串，绝不把 `field_xxx` 或 `00000000` 塞进标题。
	 *
	 * @param string $raw 底库值。
	 * @return string
	 */
	private static function format_acf_date( $raw ) {
		$ymd = W2P_Album_Importer::normalize_date( $raw );

		return '' === $ymd ? '' : W2P_Album_Importer::format_date_display( $ymd );
	}

	/**
	 * ACF 编号值 → 无前导零的数字串。
	 *
	 * @param string $raw 底库值。
	 * @return string
	 */
	private static function format_acf_number( $raw ) {
		$digits = preg_replace( '/[^0-9]/', '', (string) $raw );

		return '' === $digits ? '' : (string) (int) $digits;
	}

	/**
	 * 把一行数据按模板渲染成新标题。
	 *
	 * @param array  $row  一行图集数据（get_page 的 rows 元素）。
	 * @param string $tpl  模板串，如 `{工作室} {发布日期} {编号} {模特}`。
	 * @return string 新标题。渲染后为空则回退成原标题（宁可不改，也不能把标题洗成空）。
	 */
	public static function render_title( $row, $tpl ) {
		$tpl = trim( (string) $tpl );
		if ( '' === $tpl ) {
			return (string) $row['title'];
		}

		$models = array_filter( array_map( 'strval', (array) ( $row['models'] ?? array() ) ) );

		$replacements = array(
			'{工作室}'  => (string) ( $row['studio'] ?? '' ),
			'{发布日期}' => (string) ( $row['pub'] ?? '' ),
			'{编号}'   => (string) ( $row['number'] ?? '' ),
			'{模特}'   => implode( ' ', $models ),
			'{图片数}'  => (string) (int) ( $row['img_count'] ?? 0 ),
			'{标题}'   => (string) $row['title'],
		);

		// strtr 一次全替换，不做 preg_replace_callback —— 变量集合是固定六项，没有正则的必要。
		$new = trim( strtr( $tpl, $replacements ) );

		// 连续空白压平：某个变量为空时模板里会留下双空格 / 悬空括号。
		$new = trim( preg_replace( '/\s+/u', ' ', $new ) );

		if ( '' === $new ) {
			return (string) $row['title'];
		}

		// 标题里不能带换行/制表符，否则列表页与前台排版会错乱。
		$new = str_replace( array( "\r", "\n", "\t" ), ' ', $new );

		// 文件名非法字符：WordPress 会把它们换成短横线，直接会导致 slug 与预期不符。
		$new = str_replace( array( '/', '\\', ':', '*', '?', '"', '<', '>', '|' ), '', $new );

		return trim( $new );
	}

	/**
	 * 只替换标题里的某一个变量，其余原样保留。
	 *
	 * 做法是**认旧值 → 整体替换**，不猜边界。
	 *
	 * 曾经的实现是「按正则定位该变量在标题里的片段再替换」，实测在真实数据上会改坏：
	 * `[XIUREN秀人网] 2022.12.22 NO.6034 陆萱萱` 规范工作室时被截成
	 * `XiuRen 秀人IUREN秀人网]`（非贪婪 + 可选括号吃掉了 `[XI` 又留下 `UREN…]`），
	 * 日期与编号更是互相咬错位置。原因很直白：站上既有标题形态太杂
	 * （`(purged)`、`[八木奈々]`、`Vol.`、`NO.`、裸日期并存），任何一套正则都覆盖不全，
	 * 而覆盖不全的后果是**静默改错几千篇标题**。
	 *
	 * 现在改成：先算出该变量的**规范值**（来自 ACF 与词条，是可信来源），
	 * 再在原标题里找**与旧值完全一致**的字面串。找不到就明确报 miss，绝不动手。
	 * 认不出的标题交给人看一眼，比自动改错强。
	 *
	 * @param array  $row 一行图集数据。
	 * @param string $key 变量名，如 `{工作室}` / `{发布日期}` / `{图片数}`。
	 * @return array {
	 *     @type string $title 改后的标题；识别不出时为 ''
	 *     @type bool   $hit   是否成功定位
	 * }
	 */
	public static function patch_single_variable( $row, $key ) {
		$title = (string) $row['title'];
		$key   = trim( (string) $key );

		$models = array_values( array_filter( array_map( 'strval', (array) ( $row['models'] ?? array() ) ) ) );
		$miss   = array(
			'title' => '',
			'hit'   => false,
		);

		// 规范值：来自 ACF 字段与词条，不是从标题里猜出来的。
		$value = '';
		// 旧值候选：标题里可能出现的写法，逐个试字面匹配。
		$candidates = array();

		switch ( $key ) {
			case '{工作室}':
				$value = (string) ( $row['studio'] ?? '' );
				// 标题里的工作室多为 [X] / 【X】 / (X) / 裸 X；把带括号与裸身都列上。
				if ( '' !== $value ) {
					$candidates = array(
						$value,
						'[' . $value . ']',
						'【' . $value . '】',
						'(' . $value . ')',
					);
				}
				break;

			case '{发布日期}':
				$value = (string) ( $row['pub'] ?? '' );
				if ( '' !== $value ) {
					// 底库是 Ymd；显示形态常见三种，全列上。
					$digits     = preg_replace( '/[^0-9]/', '', $value );
					$candidates = array(
						$value,
						$digits,
						str_replace( '.', '-', $value ),
						str_replace( '.', '/', $value ),
					);
				}
				break;

			case '{编号}':
				$value = (string) ( $row['number'] ?? '' );
				if ( '' !== $value ) {
					// 标题里常见 NO.2312 / NO2312 / Vol.001 / 裸 2312。
					$candidates = array(
						$value,
						'NO.' . $value,
						'NO' . $value,
						'No.' . $value,
						'VOL.' . $value,
						'VOL' . $value,
						'Vol.' . $value,
						'vol.' . $value,
					);
				}
				break;

			case '{模特}':
				// 模特不做「规范值替换」：一个标题里可能有多个模特，
				// 换掉其中一个必然错位。唯一安全的局部操作是「删掉旧名、拼上新名」，
				// 而旧名就是词条名本身——所以退化成整体规范化（见下）。
				return self::patch_by_template( $row, '{模特}' );

			case '{图片数}':
				// 图片数在标题里没有权威写法（「87P」「[87]」「87 张」都有人用），
				// 猜边界必错。改成用「其余变量重建 + 保留图片数写法」也无从下手。
				// 明确不支持，让界面只提供模板模式。
				return $miss;

			default:
				return $miss;
		}

		if ( '' === $value || empty( $candidates ) ) {
			return $miss;
		}

		// 长的候选优先（[XiuRen 秀人] 应先于 XiuRen 秀人 命中，否则会截半）。
		$candidates = array_values( array_unique( array_filter( $candidates ) ) );
		usort(
			$candidates,
			static function ( $a, $b ) {
				$la = function_exists( 'mb_strlen' ) ? mb_strlen( $a ) : strlen( $a );
				$lb = function_exists( 'mb_strlen' ) ? mb_strlen( $b ) : strlen( $b );
				return $lb - $la;
			}
		);

		foreach ( $candidates as $candidate ) {
			$pos = mb_strpos( $title, $candidate );
			if ( false === $pos ) {
				continue;
			}

			// 命中就直接换成规范值。替换结果与原标题是否真的不同，
			// 交给调用方（preview / apply）比对——这里不做无谓的自我判断。
			$new = mb_substr( $title, 0, $pos ) . $value . mb_substr( $title, $pos + mb_strlen( $candidate ) );

			return array(
				'title' => trim( $new ),
				'hit'   => true,
			);
		}

		return $miss;
	}

	/**
	 * 用「只含该变量」的模板重建标题，作为模特这类多值变量的退路。
	 *
	 * @param array  $row 行数据。
	 * @param string $key 变量名。
	 * @return array
	 */
	private static function patch_by_template( $row, $key ) {
		$value = self::render_title( $row, $key );

		if ( '' === $value || $value === (string) $row['title'] ) {
			return array(
				'title' => '',
				'hit'   => false,
			);
		}

		return array(
			'title' => $value,
			'hit'   => true,
		);
	}

	/**
	 * 生成预览：按模板渲染，或只替换单个变量。
	 *
	 * **不落库**，纯粹算给前端对照。渲染逻辑与 apply_titles() 走同一个 render_title()，
	 * 所以「预览里看到的」就是「应用后写进去的」——前端不另写一份模板引擎正是为此。
	 *
	 * @param array  $ids   文章 ID 数组。
	 * @param string $tpl   模板串；与 $patch 二选一，$tpl 优先。
	 * @param string $patch 单个变量名，如 `{工作室}`。
	 * @return array {
	 *     @type array $preview ID => 新标题（模板模式）或 array( title, hit )（单变量模式）
	 *     @type int   $changed 会发生变化的条数
	 * }
	 */
	public static function preview( $ids, $tpl = '', $patch = '' ) {
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );

		if ( empty( $ids ) ) {
			return array(
				'preview' => array(),
				'changed' => 0,
			);
		}

		$rows    = self::load_rows( $ids );
		$tpl     = trim( (string) $tpl );
		$out     = array();
		$changed = 0;

		foreach ( $rows as $id => $row ) {
			if ( '' !== $tpl ) {
				$new        = self::render_title( $row, $tpl );
				$out[ $id ] = $new;
				$changed   += ( $new !== $row['title'] ) ? 1 : 0;
				continue;
			}

			$patched    = self::patch_single_variable( $row, $patch );
			$out[ $id ] = array(
				'title' => $patched['title'],
				'hit'   => (bool) $patched['hit'],
			);
			$changed   += ( $patched['hit'] && $patched['title'] !== $row['title'] ) ? 1 : 0;
		}

		return array(
			'preview' => $out,
			'changed' => $changed,
		);
	}

	/**
	 * 按 ID 批量取行数据（预览专用）。
	 *
	 * 刻意不带分页：调用方传来的就是当前页勾选的那几十/几百条，一次取回即可。
	 *
	 * @param array $ids 文章 ID 数组。
	 * @return array ID => 行数据。
	 */
	private static function load_rows( $ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		// 上限护栏：与输入侧 read_id_list() 的 500 上限保持一致，避免跨页选择被静默截断到一页量。
		$ids     = array_slice( $ids, 0, self::PREVIEW_MAX );
		$ids_str = implode( ',', $ids );

		$rows = $wpdb->get_results(
			"SELECT ID, post_title,
			        (LENGTH(post_content) - LENGTH(REPLACE(post_content, '<img', ''))) / 4 AS img_count
			 FROM {$wpdb->posts}
			 WHERE post_type = 'albums' AND post_status <> 'trash' AND ID IN ({$ids_str})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids_str 全部经 absint，无注入面；IN 列表无法用 prepare 占位。
			ARRAY_A
		);

		$meta  = self::bulk_meta( $ids );
		$terms = self::bulk_terms( $ids );
		$out   = array();

		foreach ( (array) $rows as $r ) {
			$id = (int) $r['ID'];

			$out[ $id ] = array(
				'id'        => $id,
				'title'     => (string) $r['post_title'],
				'studio'    => self::first_term( $terms['photostudio'][ $id ] ?? array() ),
				'models'    => $terms['humans'][ $id ] ?? array(),
				'pub'       => self::format_acf_date( $meta[ $id ]['album-pub'] ?? '' ),
				'number'    => self::format_acf_number( $meta[ $id ]['album-numb'] ?? '' ),
				'img_count' => (int) $r['img_count'],
			);
		}

		return $out;
	}

	/**
	 * 重算并回写 `album-count`。
	 *
	 * @param array $ids 文章 ID 数组。
	 * @return array {
	 *     @type int   $updated 实际改写条数
	 *     @type array $detail  ID => array( old, new )
	 * }
	 */
	public static function recalc_counts( $ids ) {
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );

		if ( empty( $ids ) ) {
			return array(
				'updated' => 0,
				'detail'  => array(),
			);
		}

		global $wpdb;

		$ids_str = implode( ',', $ids );

		// 一条 SQL 算出全部实际图数，不逐篇 get_post()。
		$counts = $wpdb->get_results(
			"SELECT ID, (LENGTH(post_content) - LENGTH(REPLACE(post_content, '<img', ''))) / 4 AS imgs
			 FROM {$wpdb->posts} WHERE ID IN ({$ids_str})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids_str 全部经 absint，无注入面；IN 列表无法用 prepare 占位。
			ARRAY_A
		);

		$stored = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta}
			 WHERE post_id IN ({$ids_str}) AND meta_key = 'album-count'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids_str 全部经 absint，无注入面；IN 列表无法用 prepare 占位。
			ARRAY_A
		);

		$stored_map = array();
		foreach ( (array) $stored as $r ) {
			$stored_map[ (int) $r['post_id'] ] = (int) $r['meta_value'];
		}

		$detail  = array();
		$updated = 0;

		foreach ( (array) $counts as $c ) {
			$id  = (int) $c['ID'];
			$new = (int) $c['imgs'];
			$old = $stored_map[ $id ] ?? null;

			if ( $old === $new ) {
				continue;
			}

			$detail[ $id ] = array(
				'old' => $old,
				'new' => $new,
			);

			// 走 update_field 而非裸 update_post_meta：ACF 需要同步 field reference 等内部状态。
			update_field( 'album-count', $new, $id );
			++$updated;
		}

		return array(
			'updated' => $updated,
			'detail'  => $detail,
		);
	}

	/**
	 * 批量写入新标题。
	 *
	 * 调用方负责分批（每批 self::APPLY_BATCH 条）与进度反馈。
	 *
	 * @param array $items ID => 新标题 的映射，或 array( array( 'id'=>…, 'title'=>… ), … )。
	 * @return array {
	 *     @type int   $updated 改写条数
	 *     @type array $skipped 跳过的 ID => 原因
	 * }
	 */
	public static function apply_titles( $items, $allow_empty = false, $preserve_whitespace = false ) {
		$pairs = self::normalize_items( $items, $allow_empty, $preserve_whitespace );

		$updated   = 0;
		$skipped   = array();
		$retryable = array();

		foreach ( $pairs as $id => $new_title ) {
			$post = get_post( $id );

			if ( ! $post || 'albums' !== $post->post_type || 'trash' === $post->post_status ) {
				$skipped[ $id ] = __( 'not an album', 'wp-genius' );
				continue;
			}

			if ( $post->post_title === $new_title ) {
				// 已经是目标标题就不写：省掉一次 save_post 钩子链（实测每篇 4~7 条 SQL）。
				continue;
			}

			$result = wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => wp_slash( $new_title ),
				),
				true
			);

			if ( is_wp_error( $result ) || ! $result ) {
				$skipped[ $id ] = is_wp_error( $result ) ? $result->get_error_message() : __( 'update failed', 'wp-genius' );
				$retryable[]    = $id;
				continue;
			}

			++$updated;
		}

		return array(
			'updated'   => $updated,
			'skipped'   => $skipped,
			'retryable' => $retryable,
		);
	}

	/**
	 * 把入参统一成 `ID => 标题` 映射，两种形态都吃。
	 *
	 * @param array $items              原始入参。
	 * @param bool  $allow_empty        允许空标题（回滚恢复原始空标题时需要）。
	 * @param bool  $preserve_whitespace 保留首尾空白与反斜杠（回滚原标题时使用）。
	 * @return array
	 */
	private static function normalize_items( $items, $allow_empty = false, $preserve_whitespace = false ) {
		$out = array();

		foreach ( (array) $items as $key => $value ) {
			if ( is_array( $value ) ) {
				$id = isset( $value['id'] ) ? absint( $value['id'] ) : 0;
				$ti = isset( $value['title'] ) ? (string) $value['title'] : '';
			} else {
				$id = absint( $key );
				$ti = (string) $value;
			}

			if ( ! $preserve_whitespace ) {
				$ti = trim( $ti );
			}

			if ( $id > 0 && ( $allow_empty || '' !== $ti ) ) {
				$out[ $id ] = $ti;
			}
		}

		return $out;
	}

	/**
	 * 记录原标题，供回滚用。
	 *
	 * 快照按 operation id 累积：首批（op_start=1）建立快照并记录每篇标题，后续批次
	 * 只接受同一个 op_id、只补记尚未出现过的 ID（保留首次写入前的原始标题）。
	 * 另一个操作（新 op_id）不能覆盖进行中的快照，除非它显式作为新操作的首批。
	 * 空标题、首尾空白和反斜杠都按原样保存；超出上限或落库校验失败时返回
	 * WP_Error，调用方必须拒绝本次写入。
	 *
	 * @param array  $items    ID => 新标题 的映射（写入前的状态才是回滚目标）。
	 * @param string $op_id    操作 ID（同一次 Apply 的全部批次共享）。
	 * @param bool   $is_start 是否本次操作的首批。
	 * @return array|WP_Error 备份统计。
	 */
	public static function save_backup( $items, $op_id = '', $is_start = false ) {
		$pairs = self::normalize_items( $items );
		$op_id = (string) $op_id;

		if ( '' === $op_id ) {
			// Legacy direct calls without an operation id: fresh snapshot per call.
			$is_start = true;
		}

		$state = get_option( self::BACKUP_OPTION );

		// Replaying op_start for the same operation must not wipe its first snapshot.
		if ( $is_start && '' !== $op_id && is_array( $state ) && isset( $state['op_id'] ) && (string) $state['op_id'] === $op_id && ! empty( $state['titles'] ) ) {
			$is_start = false;
		}

		if ( $is_start ) {
			$state = array(
				'op_id'  => $op_id,
				'time'   => current_time( 'mysql' ),
				'titles' => array(),
			);
		} elseif ( ! is_array( $state ) || ! isset( $state['op_id'] ) || (string) $state['op_id'] !== $op_id || empty( $state['titles'] ) ) {
			return new WP_Error(
				'w2p_album_rename_op_mismatch',
				__( 'The rename snapshot no longer matches this operation. Reload and start again.', 'wp-genius' )
			);
		}

		$state['titles'] = isset( $state['titles'] ) && is_array( $state['titles'] ) ? $state['titles'] : array();

		$added = 0;
		foreach ( array_keys( $pairs ) as $id ) {
			if ( array_key_exists( $id, $state['titles'] ) ) {
				continue; // First seen title wins across batches/retries.
			}
			if ( 'albums' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) ) {
				continue; // Only live real albums enter the snapshot.
			}
			// Raw title (no display filters): keeps '' / whitespace / backslashes exactly as stored.
			$state['titles'][ $id ] = (string) get_post_field( 'post_title', $id, 'raw' );
			++$added;
		}

		if ( count( $state['titles'] ) > self::BACKUP_LIMIT ) {
			return new WP_Error(
				'w2p_album_rename_limit',
				sprintf(
					/* translators: %d: max snapshot rows. */
					__( 'The rename backup would exceed %d rows. Split the operation into smaller batches.', 'wp-genius' ),
					self::BACKUP_LIMIT
				)
			);
		}

		if ( $added > 0 || $is_start ) {
			update_option( self::BACKUP_OPTION, $state, false );
			$stored = get_option( self::BACKUP_OPTION );
			$valid  = is_array( $stored ) && isset( $stored['op_id'] ) && (string) $stored['op_id'] === $op_id
				&& isset( $stored['titles'] ) && is_array( $stored['titles'] ) && count( $stored['titles'] ) === count( $state['titles'] );
			if ( $valid ) {
				foreach ( $state['titles'] as $sid => $stitle ) {
					if ( ! array_key_exists( $sid, $stored['titles'] ) || (string) $stored['titles'][ $sid ] !== (string) $stitle ) {
						$valid = false;
						break;
					}
				}
			}
			if ( ! $valid ) {
				return new WP_Error(
					'w2p_album_rename_failed',
					__( 'Could not persist the rename backup. No titles were changed.', 'wp-genius' )
				);
			}
			$state = $stored;
		}

		return array(
			'saved'     => count( (array) $state['titles'] ),
			'truncated' => 0,
			'time'      => isset( $state['time'] ) ? $state['time'] : '',
			'op_id'     => $op_id,
		);
	}

	/**
	 * 回滚到最近一次备份。
	 *
	 * 成功后只清除已真正恢复的条目；写库失败（retryable）的行保留在快照里供重试；
	 * restored 是实际更新条数，不是快照条数。
	 *
	 * @return array|WP_Error
	 */
	public static function rollback() {
		$state = get_option( self::BACKUP_OPTION );

		if ( ! is_array( $state ) || empty( $state['titles'] ) ) {
			return new WP_Error( 'w2p_album_no_backup', __( 'No rename backup found.', 'wp-genius' ) );
		}

		$pairs   = array();
		$missing = 0;

		foreach ( (array) $state['titles'] as $id => $title ) {
			$id = absint( $id );
			if ( $id > 0 && get_post( $id ) ) {
				$pairs[ $id ] = (string) $title;
			} else {
				++$missing;
			}
		}

		$result    = self::apply_titles( $pairs, true, true );
		$retryable = array_flip( array_map( 'absint', isset( $result['retryable'] ) ? (array) $result['retryable'] : array() ) );

		$remaining = array();
		foreach ( (array) $state['titles'] as $id => $title ) {
			$id = absint( $id );
			if ( $id > 0 && isset( $retryable[ $id ] ) ) {
				$remaining[ $id ] = $title;
			}
		}

		$backup_error = '';
		if ( empty( $remaining ) ) {
			delete_option( self::BACKUP_OPTION );
			$after = get_option( self::BACKUP_OPTION );
			if ( is_array( $after ) && ! empty( $after['titles'] ) ) {
				$backup_error = __( 'Restored titles, but the backup snapshot could not be cleared.', 'wp-genius' );
			}
		} else {
			$state['titles'] = $remaining;
			$state['time']   = current_time( 'mysql' );
			update_option( self::BACKUP_OPTION, $state, false );
			$after = get_option( self::BACKUP_OPTION );
			if ( ! is_array( $after ) || ! isset( $after['titles'] ) || $after['titles'] !== $remaining ) {
				$backup_error = __( 'Restored some titles, but the remaining backup snapshot could not be saved.', 'wp-genius' );
			}
		}

		$result['restored']     = $result['updated'];
		$result['failed']       = count( $remaining );
		$result['missing']      = $missing;
		$result['time']         = isset( $state['time'] ) ? $state['time'] : '';
		$result['backup_error'] = $backup_error;

		return $result;
	}

	/**
	 * Short cross-tab lock shared by Apply and Undo (expires automatically).
	 *
	 * @param string $owner Lock owner token (op id / undo token).
	 * @return bool
	 */
	public static function acquire_lock( $owner ) {
		global $wpdb;
		$owner = (string) $owner;
		$value = time() . '|' . $owner;

		$existing = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned lock row; table name is core $wpdb->options.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION )
		);
		if ( is_string( $existing ) ) {
			$parts = explode( '|', $existing, 2 );
			if ( (int) $parts[0] >= time() - 30 ) {
				return false;
			}
			// Remove the stale row only if it is still the same value we read.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See above.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
					self::LOCK_OPTION,
					$existing
				)
			);
			if ( 1 !== (int) $deleted ) {
				return false;
			}
		}

		// INSERT IGNORE on the unique option_name key: exactly one concurrent caller wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See above.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK_OPTION,
				$value
			)
		);

		if ( 1 === (int) $inserted ) {
			wp_cache_delete( self::LOCK_OPTION, 'options' );
			return true;
		}

		return false;
	}

	/**
	 * Release the lock if owned by this token.
	 *
	 * @param string $owner Lock owner token.
	 * @return void
	 */
	public static function release_lock( $owner ) {
		global $wpdb;
		$existing = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned lock row; table name is core $wpdb->options.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION )
		);
		if ( is_string( $existing ) ) {
			$parts = explode( '|', $existing, 2 );
			if ( isset( $parts[1] ) && (string) $parts[1] === (string) $owner ) {
				// Compare-and-delete: only remove the row if it is still our exact value.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned lock row; table name is core $wpdb->options.
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
						self::LOCK_OPTION,
						$existing
					)
				);
				if ( 1 === (int) $deleted ) {
					wp_cache_delete( self::LOCK_OPTION, 'options' );
				}
			}
		}
	}

	/**
	 * 是否存在可回滚的快照。
	 *
	 * @return bool
	 */
	public static function has_backup() {
		$state = get_option( self::BACKUP_OPTION );

		return is_array( $state ) && ! empty( $state['titles'] );
	}
}
