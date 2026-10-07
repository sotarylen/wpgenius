<?php
/**
 * Album Importer — Grabber（抓取落库编排）
 *
 * 把 W2P_Album_Source 抓回来的结构化数据落成一篇 albums 草稿。
 *
 * ## 这个类只做 ①，②③ 是别的模组的事
 *
 * 老雷的采集链路是三段分离的：
 *   ① 本类：抓远端 URL → 建草稿（正文里放**远端** `<img>`）
 *   ② SMART AUI：保存/发布时把远端图抓回本地 uploads（不卸载 MinIO）
 *   ③ media-engine：转格式 + 回写 URL + 卸载 MinIO
 *
 * 所以本类**刻意不下载任何图片**。草稿是暂存区：选中发布走 ②③，不选中直接删，
 * 媒体库不留垃圾。别在这里加图片入库逻辑。
 *
 * ## 为什么不复用 W2P_Album_Importer::create_album()
 *
 * 那个方法的入参契约是「本地目录 + src_key 幂等键」，为离线导入设计：
 * 它会写 `_w2p_album_src_key` / `_w2p_album_import_state` 等 meta、
 * 要求源目录真实存在、并把 state 置为 importing。这些对远端抓取都不成立
 * （源在别人服务器上），硬套会写出一堆无意义 meta、还可能被 `scan()` 当成
 * 「已导入过」而跳过。所以这里独立建文章，复用其中**纯写入**的那几块能力。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_Album_Grabber
 */
class W2P_Album_Grabber {

	/**
	 * 标记「本文由抓取器创建」的 meta。
	 *
	 * 用途：批量重跑时靠它区分「远端抓的草稿」与「本地导入的图集」，
	 * 以及给后续的清理/批量发布筛选用。值存源页URL。
	 */
	const META_SOURCE_URL = '_w2p_album_grab_source';

	/**
	 * 标记抓取时的源站 slug（值如 xiuren）。
	 */
	const META_SOURCE_SLUG = '_w2p_album_grab_site';

	/**
	 * 建一篇草稿。
	 *
	 * @param array  $data    W2P_Album_Source::fetch_album() 的返回。
	 * @param string $site    源站 slug。
	 * @param array  $args    {
	 *     @type string $studio   工作室名（photostudio 词条）；空则不写。
	 *     @type string $status   文章状态；缺省 draft（草稿是暂存区，默认就该是草稿）。
	 *     @type int    $author   作者 ID。
	 *     @type string $title    覆盖标题；空则用源站标题。
	 * }
	 * @return array|WP_Error {
	 *     @type int    $post_id   文章 ID
	 *     @type string $title     最终标题
	 *     @type array  $applied   各字段的写入结果（便于前端如实回报）
	 * }
	 */
	public static function create_draft( $data, $site, $args = array() ) {
		$data = (array) $data;

		$title = ! empty( $args['title'] ) ? trim( (string) $args['title'] ) : trim( (string) ( $data['title'] ?? '' ) );

		if ( '' === $title ) {
			return new WP_Error( 'w2p_grab_no_title', __( 'Fetched record has no title.', 'wp-genius' ) );
		}

		$status  = ! empty( $args['status'] ) ? (string) $args['status'] : 'draft';
		$author  = ! empty( $args['author'] ) ? (int) $args['author'] : get_current_user_id();
		$studio  = trim( (string) ( $args['studio'] ?? '' ) );
		$images  = (array) ( $data['images'] ?? array() );
		$number  = (string) ( $data['number'] ?? '' );
		$date    = (string) ( $data['date'] ?? '' );
		$model   = trim( (string) ( $data['model'] ?? '' ) );
		$src_url = (string) ( $data['url'] ?? '' );

		/*
		 * 建文章时先带正文。
		 *
		 * ⚠️ 这里写的是**远端** `<img>` URL，不是本地附件 —— 交给 ② 去抓。
		 * 刻意不带 `wp-image-{id}` class：那个 class 的语义是「已对应到本地附件」，
		 * 此刻还没有附件，写上去会让 SMART AUI 的去重判断误以为已处理过。
		 */
		$content = self::build_content( $images );

		$post_id = self::insert_draft_without_fetch( $title, $content, $status, $author );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$post_id = (int) $post_id;

		$applied = array(
			'count'  => self::write_count( $post_id, count( $images ) ),
			'number' => self::write_number( $post_id, $number ),
			'date'   => self::write_date( $post_id, $date ),
			'studio' => self::write_studio( $post_id, $studio ),
			'model'  => self::write_model( $post_id, $model ),
			'images' => count( $images ),
		);

		if ( '' !== $src_url ) {
			update_post_meta( $post_id, self::META_SOURCE_URL, esc_url_raw( $src_url ) );
		}
		if ( '' !== $site ) {
			update_post_meta( $post_id, self::META_SOURCE_SLUG, sanitize_key( $site ) );
		}

		// 默认分类（Adult Albums，实测 11657 篇既有图集都挂它）。
		self::apply_default_category( $post_id );

		/*
		 * 封面留空。这里**不能**调 finalize_album()：它会写 import_state、
		 * 并把源目录移进 _已导入/ —— 那套是给本地离线导入设计的，远端抓取没有源目录。
		 * 封面由 ② 入库之后 SMART AUI 的 auto_set_featured_image 负责。
		 */

		return array(
			'post_id' => $post_id,
			'title'   => $title,
			'status'  => $status,
			'applied' => $applied,
			'edit'    => get_edit_post_link( $post_id, 'raw' ),
		);
	}

	/**
	 * 建文章，但**不让 SMART AUI 在这一步把远端图抓回来**。
	 *
	 * ⚠️ 这是整个模块最关键的一处性能设计，实测数据（2026-10-08）：
	 * 建一篇带 10 张外域 `<img>` 的草稿要 **56 秒**，58 张直接超时。
	 * 慢的不是 WP 也不是本类（`update_field` 0.01s、词条 0.13s），
	 * 而是 SMART AUI 挂在 `wp_insert_post_data` 上的过滤器会在
	 * `wp_insert_post()` 期间**同步下载每一张外域图**。
	 *
	 * 而那恰好是 ① 段**不该发生**的事：本阶段只落远端 URL，
	 * 图片由 ② 段（SMART AUI，在保存/发布时）接手。
	 * 不挡住它，一次批量 200 册就是 200 × 数十秒 ≈ 数小时起步。
	 *
	 * 做法沿用站内既有约定（auto-publish / smart-aui 自身都这么用）：
	 * 临时置 `$_POST['w2p_smart_aui_processed']`，SMART AUI 见到就整段跳过。
	 * **必须 try/finally 清标志**，否则同一请求后续所有保存都会被静默跳过抓图。
	 *
	 * @param string $title   标题。
	 * @param string $content 正文。
	 * @param string $status  状态。
	 * @param int    $author  作者 ID。
	 * @return int|WP_Error
	 */
	private static function insert_draft_without_fetch( $title, $content, $status, $author ) {
		// 万一外层已经置了标志（批量场景可能先关再逐篇处理），别重复置，先记原值。
		// 这里只读 $_POST 判断标志状态、不取任何用户输入（nonce 由 AJAX 层负责）。
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$had_flag  = isset( $_POST['w2p_smart_aui_processed'] );
		$prev_flag = $had_flag ? $_POST['w2p_smart_aui_processed'] : null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$_POST['w2p_smart_aui_processed'] = true;

		try {
			$result = wp_insert_post(
				array(
					'post_type'    => 'albums',
					'post_status'  => $status,
					'post_title'   => $title,
					'post_content' => $content,
					'post_author'  => $author ? $author : get_current_user_id(),
				),
				true
			);
		} finally {
			// 恢复原状：内层若本来没有标志就删掉，别污染后续请求。
			if ( $had_flag ) {
				$_POST['w2p_smart_aui_processed'] = $prev_flag;
			} else {
				unset( $_POST['w2p_smart_aui_processed'] );
			}
		}

		return $result;
	}

	/**
	 * 把图片 URL 列表拼成正文。
	 *
	 * 逐行 `<img>`，与站上既有图集形态一致（导入侧也是这个形态）。
	 * 用 `<br>` 而不是空行分隔：正文里 58 张图若用空行，行高会拉得很夸张。
	 *
	 * @param array $images 图片 URL 数组。
	 * @return string
	 */
	private static function build_content( $images ) {
		$lines = array();

		foreach ( $images as $url ) {
			$url = esc_url( (string) $url );

			if ( '' !== $url ) {
				$lines[] = '<img src="' . $url . '" />';
			}
		}

		return implode( '<br>' . "\n", $lines );
	}

	/**
	 * 写「数量」字段。
	 *
	 * 写的是**远端实际抓到的张数**，不是附件数 —— 这一步只记「源站上有多少张」。
	 *
	 * @param int $post_id 文章 ID。
	 * @param int $count   图片数。
	 * @return bool
	 */
	private static function write_count( $post_id, $count ) {
		if ( (int) $count <= 0 ) {
			return false;
		}

		update_field( 'album-count', (int) $count, $post_id );

		return true;
	}

	/**
	 * 写「编号」字段。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $number  编号。
	 * @return bool
	 */
	private static function write_number( $post_id, $number ) {
		$digits = preg_replace( '/[^0-9]/', '', (string) $number );

		if ( '' === $digits ) {
			return false;
		}

		update_field( 'album-numb', (int) $digits, $post_id );

		return true;
	}

	/**
	 * 写「发行」字段。
	 *
	 * 底库必须是无点 Ymd八位串（带点写进去 ACF 会解析失败、回读变成当天日期），
	 * 所以这里复用既有的 normalize_date() 做归一化，非法值一律跳过——
	 * 绝不落脏值，那比留空更麻烦。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $date    日期（Ymd 形式）。
	 * @return bool
	 */
	private static function write_date( $post_id, $date ) {
		$ymd = W2P_Album_Importer::normalize_date( $date );

		if ( '' === $ymd ) {
			return false;
		}

		update_field( 'album-pub', $ymd, $post_id );

		return true;
	}

	/**
	 * 关联工作室（photostudio）。
	 *
	 * 「命中即用、不中即新建」—— 老雷明确要求。源站分类名（youmi / imiss）
	 * 与站上词条（YOUMI 尤蜜荟 / IMiss 爱蜜社）不同名，所以这里传的是调用方
	 * 映射后的规范名；传空则不写，绝不拿源站的英文 slug 去污染 55 条词条库。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $studio  工作室名。
	 * @return bool
	 */
	private static function write_studio( $post_id, $studio ) {
		if ( '' === trim( (string) $studio ) ) {
			return false;
		}

		$term_id = W2P_Album_Importer::resolve_or_create_term( $studio, 'photostudio' );

		if ( ! $term_id ) {
			return false;
		}

		wp_set_object_terms( $post_id, array( $term_id ), 'photostudio', false );

		return true;
	}

	/**
	 * 关联模特（humans）。
	 *
	 * 同上：命中复用、不中新建（老雷明确要求，且会自行批量修正名称）。
	 * 源站标题里常带「模特合集」这类**不是人名**的词，靠 resolve_or_create_term
	 * 的长度守卫与既有词条匹配挡住；真挡不住也会建成词条，由老雷后续批量修。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模特名。
	 * @return bool
	 */
	private static function write_model( $post_id, $model ) {
		if ( '' === trim( (string) $model ) ) {
			return false;
		}

		$term_id = W2P_Album_Importer::resolve_or_create_term( $model, 'humans' );

		if ( ! $term_id ) {
			return false;
		}

		wp_set_object_terms( $post_id, array( $term_id ), 'humans', false );

		return true;
	}

	/**
	 * 挂默认分类（Adult Albums）。
	 *
	 * 与导入侧保持一致。单独留一个方法是为了批量场景能显式调用 ——
	 * create_draft() 里默认已经挂过，重复调用是幂等的。
	 *
	 * @param int $post_id 文章 ID。
	 * @return bool
	 */
	public static function apply_default_category( $post_id ) {
		$cat = get_term_by( 'slug', 'adult-albums', 'category' );

		if ( ! $cat || is_wp_error( $cat ) ) {
			$cat = get_term_by( 'name', 'Adult Albums', 'category' );
		}

		if ( ! $cat || is_wp_error( $cat ) ) {
			return false;
		}

		wp_set_object_terms( $post_id, array( (int) $cat->term_id ), 'category', false );

		return true;
	}
}
