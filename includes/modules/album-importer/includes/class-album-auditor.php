<?php
/**
 * Album Importer — 导入完整性审计（WP-CLI）
 *
 * 只回答一个问题：**已经进了 `_已导入/` 的图集，是不是真的导全了？**
 *
 * 三类问题，处理方式完全不同：
 *   content —— 附件都在、正文里少 `<img>`。可自动修（`sync_content()` 以附件为准重建正文）。
 *   files   —— 附件数 < `album-count`（建篇时记下的源图数），说明有源图根本没入库。
 *              源目录多半已经被清理，本地补不回来，要走「按编号重新抓取」。
 *   extra   —— 正文里的图比附件多，说明正文混进了别篇的图。**不自动改**，人工看。
 *
 * 用法：
 *   wp w2p album-audit            只体检，不改任何数据
 *   wp w2p album-audit --repair   体检并修复 content 类
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_Album_Auditor
 */
class W2P_Album_Auditor {

	/** 每类问题最多打印多少行明细（避免一次刷几百屏）。 */
	const MAX_ROWS = 40;

	/**
	 * 体检图集。
	 *
	 * 先用一条 SQL 把「附件数 / 正文图数 / album-count」三列拉出来粗筛，
	 * 只对可疑的几十篇再走精确校验（`check_complete()` 会逐篇查附件 + 扫源目录）。
	 * 16379 篇全量精确校验要几十分钟，没必要。
	 *
	 * @param bool  $repair    是否修复 content 类。
	 * @param int[] $album_ids 限定范围（空 = 全部）。
	 * @return array{ok:int,content:array,files:array,extra:array,fixed:int,still:array}
	 */
	public static function audit( $repair = false, $album_ids = array() ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title,
					(LENGTH(p.post_content) - LENGTH(REPLACE(p.post_content, '<img', ''))) / 4 AS imgs,
					(SELECT COUNT(*) FROM {$wpdb->posts} a WHERE a.post_parent = p.ID AND a.post_type = 'attachment' AND a.post_mime_type LIKE %s) AS atts,
					(SELECT CAST(pm.meta_value AS UNSIGNED) FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key = 'album-count' LIMIT 1) AS expected
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'albums'",
				'image/%',
				W2P_Album_Importer::META_SRC_KEY
			)
		);

		$scope = empty( $album_ids ) ? null : array_flip( array_map( 'intval', $album_ids ) );

		$result = array(
			'ok'      => 0,
			'content' => array(),
			'files'   => array(),
			'extra'   => array(),
			'fixed'   => 0,
			'still'   => array(),
		);

		foreach ( (array) $rows as $row ) {
			$id = (int) $row->ID;

			if ( null !== $scope && ! isset( $scope[ $id ] ) ) {
				continue;
			}

			$imgs     = (int) $row->imgs;
			$atts     = (int) $row->atts;
			$expected = (int) $row->expected;

			if ( 0 === $atts ) {
				// 一张图片附件都没有：仍要核源目录，避免只信 album-count 漏掉真正存在的源图。
				$check0       = W2P_Album_Importer::check_complete( $id, self::source_dir( $id ) );
				$missing_src0 = isset( $check0['missing_files'] ) && is_array( $check0['missing_files'] ) ? count( $check0['missing_files'] ) : 0;

				$result['files'][] = self::describe( $row, max( 0, $expected, $missing_src0 ), __( 'No attachment at all.', 'wp-genius' ) );
				continue;
			}

			// Always verify ids/content/source set: equal counts can still hide a wrong/duplicate ID.
			$check = W2P_Album_Importer::check_complete( $id, self::source_dir( $id ) );

			$missing_files = isset( $check['missing_files'] ) && is_array( $check['missing_files'] ) ? count( $check['missing_files'] ) : 0;

			if ( $check['missing_content'] > 0 ) {
				$result['content'][] = self::describe( $row, $check['missing_content'], '' );
				if ( $missing_files > 0 ) {
					$result['files'][] = self::describe( $row, $missing_files, __( 'Source files missing from the library.', 'wp-genius' ) );
				}
				continue;
			}

			if ( $missing_files > 0 ) {
				$result['files'][] = self::describe( $row, $missing_files, __( 'Source files missing from the library.', 'wp-genius' ) );
				continue;
			}

			if ( $imgs > $atts ) {
				$result['extra'][] = self::describe( $row, $imgs - $atts, '' );
				continue;
			}

			if ( $atts < $expected ) {
				$result['files'][] = self::describe( $row, $expected - $atts, '' );
				continue;
			}

			++$result['ok'];
		}

		if ( $repair ) {
			foreach ( $result['content'] as $item ) {
				$synced = W2P_Album_Importer::sync_content( $item['id'] );
				if ( is_wp_error( $synced ) ) {
					$result['still'][] = $item['id'];
					continue;
				}

				$after = W2P_Album_Importer::check_complete( $item['id'], '' );

				if ( 0 === $after['missing_content'] ) {
					++$result['fixed'];
				} else {
					$result['still'][] = $item['id'];
				}
			}
		}

		return $result;
	}

	/**
	 * 组装一行明细。
	 *
	 * @param object $row      SQL 行。
	 * @param int    $missing  缺失数量。
	 * @param string $note     附注。
	 * @return array
	 */
	private static function describe( $row, $missing, $note ) {
		return array(
			'id'       => (int) $row->ID,
			'atts'     => (int) $row->atts,
			'imgs'     => (int) $row->imgs,
			'expected' => (int) $row->expected,
			'missing'  => (int) $missing,
			'title'    => (string) $row->post_title,
			'note'     => $note,
		);
	}

	/**
	 * 取一篇图集的源目录（优先「已移动后的位置」，其次原始位置）。
	 *
	 * 源目录已经不存在时返回空串 —— `check_complete()` 会跳过文件比对，只查正文。
	 *
	 * @param int $album_id 图集 ID。
	 * @return string
	 */
	private static function source_dir( $album_id ) {
		$candidates = array(
			(string) get_post_meta( $album_id, W2P_Album_Importer::META_SRC_MOVED, true ),
			(string) get_post_meta( $album_id, W2P_Album_Importer::META_SRC_DIR, true ),
		);

		foreach ( $candidates as $dir ) {
			if ( '' !== $dir && is_dir( $dir ) ) {
				return $dir;
			}
		}

		return '';
	}

	/**
	 * 取某个工作室（photostudio 词条）下的全部图集 ID。
	 *
	 * @param string $studio 词条名或 slug。
	 * @return int[] 找不到时返回空数组。
	 */
	private static function studio_album_ids( $studio ) {
		global $wpdb;

		$studio = trim( (string) $studio );

		if ( '' === $studio ) {
			return array();
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tr.object_id FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tx ON tx.term_taxonomy_id = tr.term_taxonomy_id AND tx.taxonomy = 'photostudio'
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tx.term_id
				 WHERE t.name = %s OR t.slug = %s",
				$studio,
				$studio
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * 打印一组明细。
	 *
	 * @param array $items 明细行。
	 */
	private static function print_rows( $items ) {
		foreach ( array_slice( $items, 0, self::MAX_ROWS ) as $item ) {
			WP_CLI::line(
				sprintf(
					'  #%-8d atts=%-4d imgs=%-4d expected=%-4d missing=%-3d %s %s',
					$item['id'],
					$item['atts'],
					$item['imgs'],
					$item['expected'],
					$item['missing'],
					$item['note'],
					mb_substr( $item['title'], 0, 46 )
				)
			);
		}

		if ( count( $items ) > self::MAX_ROWS ) {
			WP_CLI::line( sprintf( '  ... and %d more', count( $items ) - self::MAX_ROWS ) );
		}
	}

	/**
	 * WP-CLI 入口。
	 *
	 * ## OPTIONS
	 *
	 * [--repair]
	 * : 修复「正文缺图」这一类（以附件为准重建正文，不删任何已有内容）。
	 *   修复会改已发布文章，**必须**同时给 `--studio` 或 `--all` 明确范围。
	 *
	 * [--studio=<name>]
	 * : 只处理某个工作室（photostudio 词条名或 slug），如 `MFStar 模范学院`。
	 *
	 * [--all]
	 * : 配合 `--repair` 时表示不限范围（全站修复）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp w2p album-audit
	 *     wp w2p album-audit --studio="MFStar 模范学院"
	 *     wp w2p album-audit --repair --studio="MFStar 模范学院"
	 *
	 * @param array $args       位置参数。
	 * @param array $assoc_args 命名参数。
	 */
	public static function cli_audit( $args, $assoc_args ) {
		$repair = ! empty( $assoc_args['repair'] );
		$studio = isset( $assoc_args['studio'] ) ? (string) $assoc_args['studio'] : '';
		$all    = ! empty( $assoc_args['all'] );

		// 修复是写操作，范围必须显式给：没有这一条，`--repair` 会一把改掉全站几十篇已发布文章。
		if ( $repair && '' === $studio && ! $all ) {
			WP_CLI::error( __( 'Refusing to repair without a scope. Pass --studio=<name>, or --all to repair every studio.', 'wp-genius' ) );
		}

		$scope = array();

		if ( '' !== $studio ) {
			$scope = self::studio_album_ids( $studio );

			if ( empty( $scope ) ) {
				/* translators: %s: studio name or slug. */
				WP_CLI::error( sprintf( __( 'No album found for studio "%s".', 'wp-genius' ), $studio ) );
			}
		}

		if ( '' !== $studio ) {
			/* translators: 1: studio name, 2: number of albums. */
			WP_CLI::line( sprintf( __( 'Scope: %1$s (%2$d albums).', 'wp-genius' ), $studio, count( $scope ) ) );
		}

		WP_CLI::line( __( 'Auditing imported albums...', 'wp-genius' ) );

		$result = self::audit( $repair, $scope );

		WP_CLI::line( '' );
		/* translators: %d: number of albums. */
		WP_CLI::line( sprintf( __( 'OK: %d albums are complete.', 'wp-genius' ), $result['ok'] ) );

		WP_CLI::line( '' );
		/* translators: %d: number of albums. */
		WP_CLI::line( sprintf( __( 'Body missing images (repairable): %d', 'wp-genius' ), count( $result['content'] ) ) );
		self::print_rows( $result['content'] );

		WP_CLI::line( '' );
		/* translators: %d: number of albums. */
		WP_CLI::line( sprintf( __( 'Fewer attachments than album-count (needs re-import): %d', 'wp-genius' ), count( $result['files'] ) ) );
		self::print_rows( $result['files'] );

		WP_CLI::line( '' );
		/* translators: %d: number of albums. */
		WP_CLI::line( sprintf( __( 'Body has more images than attachments (manual review): %d', 'wp-genius' ), count( $result['extra'] ) ) );
		self::print_rows( $result['extra'] );

		if ( ! $repair ) {
			WP_CLI::line( '' );
			WP_CLI::line( __( 'Run again with --repair --studio=<name> to fix the first group.', 'wp-genius' ) );
			return;
		}

		WP_CLI::line( '' );
		/* translators: %d: number of albums. */
		WP_CLI::success( sprintf( __( 'Repaired %d album(s).', 'wp-genius' ), $result['fixed'] ) );

		if ( ! empty( $result['still'] ) ) {
			WP_CLI::warning(
				sprintf(
					/* translators: %s: comma separated album IDs. */
					__( 'Still incomplete after repair: %s', 'wp-genius' ),
					implode( ', ', $result['still'] )
				)
			);
		}
	}
}
