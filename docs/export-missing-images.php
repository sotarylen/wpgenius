<?php
/**
 * 导出「附件数少于建篇时记录的源图数」的图集清单（CSV）。
 *
 * 数据来源直接复用 W2P_Album_Auditor::audit()，保证与 `wp w2p album-audit` 的口径完全一致，
 * 不另写一套判定逻辑（否则两份口径迟早打架）。
 *
 * 多给一列 `source_available`：源目录（原始位置或 `_已导入/`）是否还能在磁盘上找到。
 * 这一列决定「能不能就地补」——能补的走重新扫描导入，不能补的只能重新抓取。
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

global $wpdb;

$result = W2P_Album_Auditor::audit( false );
$items  = $result['files'];

$out = __DIR__ . '/album-missing-images-2026-10-19.csv';
$fh  = fopen( $out, 'w' );

// UTF-8 BOM：Excel 直接双击打开不会把中文显示成乱码。
fwrite( $fh, "\xEF\xBB\xBF" );

$header = array( 'post_id', 'studio', 'album_number', 'release_date', 'title', 'expected', 'attachments', 'missing', 'reason', 'state', 'source_available', 'source_path', 'edit_url' );

$rows        = array();
$by_studio   = array();
$available   = 0;
$unavailable = 0;

foreach ( $items as $item ) {
	$album_id = (int) $item['id'];

	$studio = (string) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT t.name FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tx ON tx.term_taxonomy_id = tr.term_taxonomy_id AND tx.taxonomy = 'photostudio'
			 INNER JOIN {$wpdb->terms} t ON t.term_id = tx.term_id
			 WHERE tr.object_id = %d LIMIT 1",
			$album_id
		)
	);

	$number = (string) get_post_meta( $album_id, 'album-numb', true );
	$date   = (string) get_post_meta( $album_id, 'album-pub', true );
	$state  = (string) get_post_meta( $album_id, W2P_Album_Importer::META_STATE, true );

	// 源目录可能已在 _已导入/ 下，两个位置都试。
	$candidates = array(
		(string) get_post_meta( $album_id, W2P_Album_Importer::META_SRC_DIR, true ),
		(string) get_post_meta( $album_id, W2P_Album_Importer::META_SRC_MOVED, true ),
	);

	$src_path = '';

	foreach ( $candidates as $dir ) {
		if ( '' !== $dir && is_dir( $dir ) ) {
			$src_path = $dir;
			break;
		}
	}

	if ( '' !== $src_path ) {
		++$available;
	} else {
		++$unavailable;
	}

	$missing = (int) $item['missing'];
	$reason  = 0 === (int) $item['atts'] ? 'no attachment at all' : 'source images never imported';

	$rows[] = array(
		$album_id,
		$studio,
		$number,
		$date,
		$item['title'],
		(int) $item['expected'],
		(int) $item['atts'],
		$missing,
		$reason,
		$state,
		'' !== $src_path ? 'yes' : 'no',
		$src_path,
		admin_url( 'post.php?post=' . $album_id . '&action=edit' ),
	);

	$key = '' !== $studio ? $studio : '(no studio)';

	if ( ! isset( $by_studio[ $key ] ) ) {
		$by_studio[ $key ] = array( 0, 0 );
	}

	++$by_studio[ $key ][0];
	$by_studio[ $key ][1] += $missing;
}

// 能就地补的排前面，其次按缺失张数从多到少 —— 打开就能先处理最值得处理的。
usort(
	$rows,
	static function ( $a, $b ) {
		if ( $a[10] !== $b[10] ) {
			return 'yes' === $a[10] ? -1 : 1;
		}

		return $b[7] <=> $a[7];
	}
);

fputcsv( $fh, $header );

foreach ( $rows as $row ) {
	fputcsv( $fh, $row );
}

fclose( $fh );

WP_CLI::log( '共 ' . count( $items ) . " 篇写入: {$out}" );
WP_CLI::log( "源目录还能找到: {$available} 篇（可重新扫描导入补）  找不到: {$unavailable} 篇（只能重新抓取）\n" );
echo "按工作室汇总（篇数 / 缺失张数）:\n";

arsort( $by_studio );

foreach ( $by_studio as $studio => $row ) {
	WP_CLI::log( sprintf( '  %-22s %3d 篇   %5d 张', $studio, $row[0], $row[1] ) );
}
