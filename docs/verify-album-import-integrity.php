<?php
/**
 * Album Importer — 导入完整性闸门的自检脚本（可跑、会变红）。
 *
 * 覆盖三件事：
 *   ① 正常多批导入：正文张数 = 附件数 = 源图数，源目录被移动，state=done。
 *   ② 正文整批丢失后的自愈：清空 post_content 再收尾，必须按 menu_order 重建回全部图片。
 *   ③ 闸门拦截：源目录里多出未入库的图 / 本批有失败项时，**不得**移动源目录，state=incomplete。
 *
 * 用法：
 *   wp eval-file wp-content/plugins/wpgenius/docs/verify-album-import-integrity.php --path=... --allow-root
 *
 * 脚本自建源目录与图集，结束时全部清理（删文章 + 删附件 + 删目录）。
 *
 * @package WP_Genius
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$GLOBALS['w2p_fail'] = 0;
$GLOBALS['w2p_pass'] = 0;

/**
 * 断言。
 *
 * @param string $name   用例名。
 * @param bool   $cond   条件。
 * @param string $detail 说明。
 */
function w2p_check( $name, $cond, $detail = '' ) {
	if ( $cond ) {
		++$GLOBALS['w2p_pass'];
		WP_CLI::log( "PASS  {$name}" );
		return;
	}

	++$GLOBALS['w2p_fail'];
	WP_CLI::log( "FAIL  {$name}" . ( '' !== $detail ? "  ({$detail})" : '' ) );
}

/**
 * 建一个测试源目录。
 *
 * @param string $name   目录名。
 * @param int    $count  图片张数。
 * @param bool   $bad    是否追加一个不是图片的文件。
 * @return string 目录绝对路径。
 */
function w2p_make_dir( $name, $count, $bad = false ) {
	$dir = '/mnt/pictures/Processing/' . $name;

	if ( is_dir( $dir ) ) {
		w2p_rmdir( $dir );
	}
	mkdir( $dir, 0755, true );

	// 1x1 透明 PNG，够 wp_generate_attachment_metadata 正常处理。
	$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==' );

	for ( $i = 1; $i <= $count; $i++ ) {
		file_put_contents( sprintf( '%s/%03d.png', $dir, $i ), $png );
	}

	if ( $bad ) {
		file_put_contents( $dir . '/999.png', 'this is definitely not an image' );
	}

	return $dir;
}

/**
 * 递归删目录。
 *
 * @param string $dir 目录。
 */
function w2p_rmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	foreach ( (array) scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $dir . '/' . $entry;

		if ( is_dir( $path ) && ! is_link( $path ) ) {
			w2p_rmdir( $path );
		} else {
			@unlink( $path );
		}
	}

	@rmdir( $dir );
}

/**
 * 建一篇图集。
 *
 * @param string $dir 源目录。
 * @return int|WP_Error
 */
function w2p_make_album( $dir ) {
	return W2P_Album_Importer::create_album(
		array(
			'abs_path'    => $dir,
			'title'       => 'ZZVERIFY ' . basename( $dir ),
			'number'      => '',
			'date'        => '',
			'studio'      => '',
			'human_names' => array(),
		),
		1
	);
}

/**
 * 跑完一篇的全部批次。
 *
 * @param int    $album_id 图集 ID。
 * @param string $dir      源目录。
 * @param int    $limit    每批张数。
 * @return array 最后一批的返回。
 */
function w2p_run_batches( $album_id, $dir, $limit = 5 ) {
	$offset = 0;
	$last   = array();

	for ( $guard = 0; $guard < 50; $guard++ ) {
		$res = W2P_Album_Importer::import_image_batch( $album_id, $dir, $offset, $limit );

		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}

		$last   = $res;
		$offset = $res['next_offset'];

		if ( $res['done'] ) {
			break;
		}
	}

	return $last;
}

/**
 * 正文里的 wp-image id（按出现顺序）。
 *
 * @param int $album_id 图集 ID。
 * @return int[]
 */
function w2p_content_ids( $album_id ) {
	global $wpdb;

	$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $album_id ) );

	preg_match_all( '/wp-image-(\d+)/', $content, $m );

	return array_map( 'intval', $m[1] );
}

/**
 * 附件 id（按 menu_order）。
 *
 * @param int $album_id 图集 ID。
 * @return int[]
 */
function w2p_attachment_ids( $album_id ) {
	global $wpdb;

	return array_map(
		'intval',
		(array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment' ORDER BY menu_order ASC, ID ASC",
				$album_id
			)
		)
	);
}

/**
 * 清理一篇图集 + 它的源目录。
 *
 * @param int    $album_id 图集 ID。
 * @param string $dir      源目录。
 */
function w2p_cleanup( $album_id, $dir ) {
	$moved = (string) get_post_meta( $album_id, W2P_Album_Importer::META_SRC_MOVED, true );

	if ( '' !== $moved ) {
		w2p_rmdir( $moved );
	}

	W2P_Album_Importer::discard_album( $album_id );
	w2p_rmdir( $dir );
}

echo "=== ① 正常多批导入（12 张 / 每批 5 张）===\n";

$dir1 = w2p_make_dir( '_w2p_verify_ok', 12 );
$id1  = w2p_make_album( $dir1 );

if ( is_wp_error( $id1 ) ) {
	WP_CLI::log( 'CREATE ERROR: ' . $id1->get_error_message() );
	return;
}

$last1 = w2p_run_batches( $id1, $dir1, 5 );

w2p_check( '① 导入无错误', empty( $last1['error'] ), $last1['error'] ?? '' );
w2p_check( '① 附件 12 张', 12 === count( w2p_attachment_ids( $id1 ) ), '实际 ' . count( w2p_attachment_ids( $id1 ) ) );
w2p_check( '① 正文 12 张', 12 === count( w2p_content_ids( $id1 ) ), '实际 ' . count( w2p_content_ids( $id1 ) ) );
w2p_check( '① 正文顺序 = menu_order', w2p_content_ids( $id1 ) === w2p_attachment_ids( $id1 ) );
w2p_check( '① state=done', 'done' === get_post_meta( $id1, W2P_Album_Importer::META_STATE, true ), (string) get_post_meta( $id1, W2P_Album_Importer::META_STATE, true ) );
w2p_check( '① 源目录已移走', ! is_dir( $dir1 ) && '' !== (string) get_post_meta( $id1, W2P_Album_Importer::META_SRC_MOVED, true ) );
w2p_check( '① 收尾未报 incomplete', empty( $last1['finalized']['incomplete'] ) );

echo "\n=== ② 正文整批丢失后的自愈（复现线上 16 篇的形态）===\n";

global $wpdb;
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = '' WHERE ID = %d", $id1 ) );
clean_post_cache( $id1 );

w2p_check( '② 清空后正文 0 张', 0 === count( w2p_content_ids( $id1 ) ) );

$moved1 = (string) get_post_meta( $id1, W2P_Album_Importer::META_SRC_MOVED, true );
$fix1   = W2P_Album_Importer::finalize_album( $id1, $moved1 );

w2p_check( '② 收尾未报错', ! is_wp_error( $fix1 ) );
w2p_check( '② 正文重建为 12 张', 12 === count( w2p_content_ids( $id1 ) ), '实际 ' . count( w2p_content_ids( $id1 ) ) );
w2p_check( '② 重建后顺序 = menu_order', w2p_content_ids( $id1 ) === w2p_attachment_ids( $id1 ) );
w2p_check( '② 收尾判为完整', empty( $fix1['incomplete'] ) );

echo "\n=== ③ 闸门：源目录里有图没入库时不许移动 ===\n";

$dir3 = w2p_make_dir( '_w2p_verify_gate', 6 );
$id3  = w2p_make_album( $dir3 );

if ( is_wp_error( $id3 ) ) {
	WP_CLI::log( 'CREATE ERROR: ' . $id3->get_error_message() );
	return;
}

// 先把 6 张导完（此时 total=6，会收尾并移动）。
$last3 = w2p_run_batches( $id3, $dir3, 5 );

w2p_check( '③ 前置：6 张正常导完', 6 === count( w2p_attachment_ids( $id3 ) ) );

/*
 * 把目录挪回原位（模拟「还没移动」），再塞一张新图 —— 于是「源图集合」比「已入库集合」多一张。
 * 这正是「50 张只导进 25 张就被移走」的形态。
 */
$moved3 = (string) get_post_meta( $id3, W2P_Album_Importer::META_SRC_MOVED, true );

if ( '' !== $moved3 && is_dir( $moved3 ) ) {
	rename( $moved3, $dir3 );
}

delete_post_meta( $id3, W2P_Album_Importer::META_SRC_MOVED );
delete_post_thumbnail( $id3 );
update_post_meta( $id3, W2P_Album_Importer::META_STATE, 'importing' );

file_put_contents( $dir3 . '/007.png', base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==' ) );

$gate = W2P_Album_Importer::finalize_album( $id3, $dir3 );

w2p_check( '③ 收尾报 incomplete', ! empty( $gate['incomplete'] ) );
w2p_check( '③ 缺 1 张源图', isset( $gate['missing_files'] ) && 1 === $gate['missing_files'], '实际 ' . ( $gate['missing_files'] ?? 'n/a' ) );
w2p_check( '③ 源目录仍在原地', is_dir( $dir3 ) );
w2p_check( '③ 未写 src_dir_moved', '' === (string) get_post_meta( $id3, W2P_Album_Importer::META_SRC_MOVED, true ) );
w2p_check( '③ state=incomplete', 'incomplete' === get_post_meta( $id3, W2P_Album_Importer::META_STATE, true ), (string) get_post_meta( $id3, W2P_Album_Importer::META_STATE, true ) );
w2p_check( '③ 未设封面', 0 === (int) get_post_thumbnail_id( $id3 ) );

echo "\n=== ④ 闸门：本批有失败项时不许移动（import_image_batch 传 false 的那条分支）===\n";

$dir4 = w2p_make_dir( '_w2p_verify_fail', 4 );
$id4  = w2p_make_album( $dir4 );

if ( is_wp_error( $id4 ) ) {
	WP_CLI::log( 'CREATE ERROR: ' . $id4->get_error_message() );
	return;
}

$last4 = w2p_run_batches( $id4, $dir4, 5 );

w2p_check( '④ 前置：4 张正常导完', 4 === count( w2p_attachment_ids( $id4 ) ) );

// 还原成「刚导完、还没移走」，再走 `$failed` 非空时用的那条分支。
$moved4 = (string) get_post_meta( $id4, W2P_Album_Importer::META_SRC_MOVED, true );

if ( '' !== $moved4 && is_dir( $moved4 ) ) {
	rename( $moved4, $dir4 );
}

delete_post_meta( $id4, W2P_Album_Importer::META_SRC_MOVED );
delete_post_thumbnail( $id4 );
update_post_meta( $id4, W2P_Album_Importer::META_STATE, 'importing' );

$gate4 = W2P_Album_Importer::finalize_album( $id4, false );

w2p_check( '④ 收尾报 incomplete', ! empty( $gate4['incomplete'] ) );
w2p_check( '④ 源目录仍在原地', is_dir( $dir4 ) );
w2p_check( '④ 未写 src_dir_moved', '' === (string) get_post_meta( $id4, W2P_Album_Importer::META_SRC_MOVED, true ) );
w2p_check( '④ state=incomplete', 'incomplete' === get_post_meta( $id4, W2P_Album_Importer::META_STATE, true ), (string) get_post_meta( $id4, W2P_Album_Importer::META_STATE, true ) );

echo "\n=== 清理 ===\n";

w2p_cleanup( $id1, $dir1 );
w2p_cleanup( $id3, $dir3 );
w2p_cleanup( $id4, $dir4 );

WP_CLI::log( '剩余测试目录: ' . ( is_dir( $dir1 ) || is_dir( $dir3 ) || is_dir( $dir4 ) ? '有' : '无' ) );

echo "\n----------------------------------------\n";
WP_CLI::log( sprintf( 'PASS %d / FAIL %d', $GLOBALS['w2p_pass'], $GLOBALS['w2p_fail'] ) );

if ( $GLOBALS['w2p_fail'] > 0 ) {
	WP_CLI::error( 'Self-check failed.' );
}

WP_CLI::success( 'Self-check passed.' );
