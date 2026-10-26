<?php
/**
 * 导出「昨晚修复过正文」的图集清单，供逐篇核对封面/图片。
 *
 * 口径：post_modified 落在修复窗口内（2026-10-18 23:41:00 ~ 23:42:30）。
 * 不靠 ID 硬编码，避免漏掉/多算。
 */

global $wpdb;

$out = '/var/www/html/web/wp-content/plugins/wpgenius/docs/album-repaired-2026-10-18.csv';
$fh  = fopen( $out, 'w' );

fwrite( $fh, "\xEF\xBB\xBF" );

$header = array(
	'post_id',
	'studio',
	'album_number',
	'release_date',
	'title',
	'imgs',
	'attachments',
	'cover_id',
	'first_image_id',
	'cover_ok',
	'state',
	'post_modified',
	'front_url',
	'edit_url',
);

$rows = $wpdb->get_results(
	"SELECT ID, post_title, post_modified
	 FROM {$wpdb->posts}
	 WHERE post_type = 'albums'
	   AND post_modified BETWEEN '2026-10-18 23:41:00' AND '2026-10-18 23:42:30'
	 ORDER BY ID"
);

$data     = array();
$cover_ok = 0;
$cover_no = 0;

foreach ( (array) $rows as $row ) {
	$id = (int) $row->ID;

	$studio = (string) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT t.name FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tx ON tx.term_taxonomy_id = tr.term_taxonomy_id AND tx.taxonomy = 'photostudio'
			 INNER JOIN {$wpdb->terms} t ON t.term_id = tx.term_id
			 WHERE tr.object_id = %d LIMIT 1",
			$id
		)
	);

	$imgs = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT (LENGTH(post_content) - LENGTH(REPLACE(post_content, '<img', ''))) / 4 FROM {$wpdb->posts} WHERE ID = %d",
			$id
		)
	);

	$atts = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'",
			$id
		)
	);

	$first = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment' ORDER BY menu_order ASC, ID ASC LIMIT 1",
			$id
		)
	);

	$cover = (int) get_post_thumbnail_id( $id );
	$ok    = ( $cover === $first );

	$ok ? ++$cover_ok : ++$cover_no;

	$data[] = array(
		$id,
		$studio,
		(string) get_post_meta( $id, 'album-numb', true ),
		(string) get_post_meta( $id, 'album-pub', true ),
		(string) $row->post_title,
		$imgs,
		$atts,
		$cover,
		$first,
		$ok ? 'yes' : 'no',
		(string) get_post_meta( $id, W2P_Album_Importer::META_STATE, true ),
		(string) $row->post_modified,
		get_permalink( $id ),
		admin_url( 'post.php?post=' . $id . '&action=edit' ),
	);
}

// 封面要动的排前面，其余按 studio + ID。
usort(
	$data,
	static function ( $a, $b ) {
		if ( $a[9] !== $b[9] ) {
			return 'no' === $a[9] ? -1 : 1;
		}

		if ( $a[1] !== $b[1] ) {
			return strcmp( $a[1], $b[1] );
		}

		return $a[0] <=> $b[0];
	}
);

fputcsv( $fh, $header );

foreach ( $data as $row ) {
	fputcsv( $fh, $row );
}

fclose( $fh );

echo '共 ' . count( $data ) . " 篇写入: {$out}\n";
echo "封面已对齐（= 首图）: {$cover_ok} 篇   封面仍是旧首图: {$cover_no} 篇\n\n";

echo "封面需要调整的:\n";
foreach ( $data as $row ) {
	if ( 'no' !== $row[9] ) {
		continue;
	}

	printf(
		"  #%-8d %-16s 封面 %-8d 应为 %-8d  %s\n",
		$row[0],
		$row[1],
		$row[7],
		$row[8],
		mb_substr( $row[4], 0, 40 )
	);
}
