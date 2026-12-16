<?php
/**
 * Phase-2 album import consistency self-check (standalone, no WordPress).
 * Run from plugin root: php docs/verify-phase2-album-import.php
 */

// phpcs:disable
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wp_options']     = array();
$GLOBALS['post_meta']      = array();
$GLOBALS['raw_content']    = '';
$GLOBALS['post_types']     = array();
$GLOBALS['attachment_urls'] = array();
$GLOBALS['att_meta']       = array();
$GLOBALS['att_files']      = array();
$GLOBALS['gen_calls']      = 0;
$GLOBALS['gen_result']     = array( 'file' => 'x.jpg' );
$GLOBALS['updated_att_meta'] = array();
$GLOBALS['lock_result']    = 1;
$GLOBALS['attachment_count'] = 0;
$GLOBALS['existing_att']   = 0;
$GLOBALS['album_rows']     = array();

function __( $s, $d = null ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._\-]/', '', (string) $s ); }
function wp_unslash( $s ) { return is_array( $s ) ? array_map( 'wp_unslash', $s ) : stripslashes( (string) $s ); }
function wp_slash( $s ) { return is_array( $s ) ? array_map( 'wp_slash', $s ) : addslashes( (string) $s ); }
function current_time( $t = 'mysql' ) { return '2026-12-16 10:00:00'; }
function esc_url( $u ) { return (string) $u; }
function wp_cache_delete( ...$a ) { return true; }
function wp_get_attachment_url( $id ) { return $GLOBALS['attachment_urls'][ $id ] ?? ( 'https://example.test/uploads/img-' . $id . '.jpg' ); }
function wp_update_post( $arr ) { $GLOBALS['raw_content'] = stripslashes( (string) $arr['post_content'] ); return (int) $arr['ID']; }
function wp_get_attachment_metadata( $id ) { return $GLOBALS['att_meta'][ $id ] ?? array(); }
function wp_update_attachment_metadata( $id, $meta ) {
	if ( ! empty( $GLOBALS['meta_store_fail'] ) ) {
		return false;
	}
	$GLOBALS['att_meta'][ $id ] = $meta;
	$GLOBALS['updated_att_meta'][] = $id;
	return true;
}
function get_attached_file( $id ) { return $GLOBALS['att_files'][ $id ] ?? ''; }
function wp_generate_attachment_metadata( $id, $file ) { ++$GLOBALS['gen_calls']; return $GLOBALS['gen_result']; }
function get_post_type( $id ) { return $GLOBALS['post_types'][ $id ] ?? ( 10 === $id ? 'albums' : 'post' ); }
function get_post_meta( $id, $k, $single = true ) { return $GLOBALS['post_meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['post_meta'][ $id ][ $k ] = $v; return true; }
function get_post_thumbnail_id( $id ) { return 0; }

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

class StubWpdb2 {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $options = 'wp_options';
	public $last_sql = '';
	public function prepare( $query, $args = null ) {
		$args = is_array( $args ) ? $args : array_slice( func_get_args(), 1 );
		$i = 0;
		$this->last_sql = preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i ] ?? '';
			$i++;
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
		return $this->last_sql;
	}
	public function get_var( $sql ) {
		$this->last_sql = $sql;
		if ( false !== strpos( $sql, 'SELECT post_content' ) ) {
			return $GLOBALS['raw_content'];
		}
		if ( strpos( $sql, 'GET_LOCK' ) !== false ) {
			return $GLOBALS['lock_result'];
		}
		if ( strpos( $sql, "post_type = 'attachment'" ) !== false && strpos( $sql, 'COUNT(*)' ) !== false && strpos( $sql, '_wp_attachment_metadata' ) === false ) {
			return $GLOBALS['attachment_count'];
		}
		if ( strpos( $sql, 'meta_key' ) !== false && strpos( $sql, 'post_type = \'attachment\'' ) !== false && strpos( $sql, 'post_parent' ) !== false && strpos( $sql, '_wp_attachment_metadata' ) === false ) {
			return $GLOBALS['existing_att'];
		}
		if ( preg_match( "/SELECT option_value FROM \S+ WHERE option_name = '([^']+)'/", $sql, $m ) ) {
			return isset( $GLOBALS['wp_options'][ $m[1] ] ) ? $GLOBALS['wp_options'][ $m[1] ] : null;
		}
		return null;
	}
	public function get_results( $sql ) {
		$this->last_sql = $sql;
		if ( strpos( $sql, '_wp_attached_file' ) !== false ) {
			return $GLOBALS['album_rows'];
		}
		return array();
	}
	public function query( $sql ) {
		$this->last_sql = $sql;
		if ( preg_match( "/INSERT IGNORE INTO \S+ \(option_name, option_value, autoload\) VALUES \('([^']+)', '([^']*)'/", $sql, $m ) ) {
			if ( array_key_exists( $m[1], $GLOBALS['wp_options'] ) ) {
				return 0;
			}
			$GLOBALS['wp_options'][ $m[1] ] = stripslashes( $m[2] );
			return 1;
		}
		if ( preg_match( "/DELETE FROM \S+ WHERE option_name = '([^']+)' AND option_value = '([^']*)'/", $sql, $m ) ) {
			if ( isset( $GLOBALS['wp_options'][ $m[1] ] ) && stripslashes( $m[2] ) === $GLOBALS['wp_options'][ $m[1] ] ) {
				unset( $GLOBALS['wp_options'][ $m[1] ] );
				return 1;
			}
			return 0;
		}
		return 0;
	}
}
$GLOBALS['wpdb'] = new StubWpdb2();

require_once __DIR__ . '/../includes/modules/album-importer/includes/class-album-importer.php';
require_once __DIR__ . '/../includes/modules/album-importer/includes/class-album-renamer.php';

function rm( $class, $method ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m;
}
$fail = 0;
function check2( $name, $cond, $detail = '' ) {
	global $fail;
	if ( $cond ) { echo "PASS  $name\n"; } else { ++$fail; echo "FAIL  $name" . ( $detail ? " — $detail" : '' ) . "\n"; }
}

$m_ids = rm( 'W2P_Album_Importer', 'content_image_ids' );
$m_can = rm( 'W2P_Album_Importer', 'content_is_canonical' );

/* 1. IMG class parsing boundary (B18) */
$html = '<p>wp-image-99 in text</p><img src="x" class="hero wp-image-5 size-full" alt=""><img class="wp-image-50 size-full" src="u" /><img class="wp-image-5x size-full" src="y" />';
$ids = $m_ids->invoke( null, $html );
check2( 'content_image_ids reads class tokens only, exact id boundary', array( 5, 50 ) === $ids, json_encode( $ids ) );
$comment = '<!-- <img class="wp-image-9 size-full" src="x" /> --><p>none</p>';
check2( 'content_image_ids ignores HTML comments', array() === $m_ids->invoke( null, $comment ) );
check2( 'content_image_ids ignores data-class attribute', array() === $m_ids->invoke( null, '<img data-class="wp-image-9" src="x" />' ) );
check2( 'content_image_ids ignores class text inside alt value', array() === $m_ids->invoke( null, '<img alt="x class=&quot;wp-image-9&quot;" src="x" />' ) && array() === $m_ids->invoke( null, '<img alt=" class=\'wp-image-9\'" src="x" />' ) );
check2( 'content_image_ids ignores raw textarea/script content', array() === $m_ids->invoke( null, '<textarea><img class="wp-image-9 size-full" src="x"></textarea><script>var s=\'<img class="wp-image-8">\';</script>' ) );
check2( 'content_image_ids ignores img-widget and img text inside attributes', array() === $m_ids->invoke( null, '<img-widget class="wp-image-9 size-full" src="x"></img-widget><a title="<img class=\'wp-image-8 size-full\' src=\'y\'>">link</a><div title="<img class=wp-image-7>"></div>' ) );
check2( 'content_image_ids raw-text close tag requires boundary', array() === $m_ids->invoke( null, '<title>x</title-x><img class="wp-image-9 size-full" src="x"></title>' ) );

/* 2. canonical detection (B04) */
check2( 'canonical: generated tag true', true === $m_can->invoke( null, '<img class="wp-image-5 size-full" src="https://example.test/uploads/img-5.jpg" />' ) );
check2( 'canonical: extra alt attr false', false === $m_can->invoke( null, '<img class="wp-image-5 size-full" src="https://example.test/uploads/img-5.jpg" alt="x" />' ) );
check2( 'canonical: modified src false', false === $m_can->invoke( null, '<img class="wp-image-5 size-full" src="custom.jpg" />' ) );
check2( 'canonical: wrapper markup false', false === $m_can->invoke( null, '<div class="wrap"><img class="wp-image-5 size-full" src="https://example.test/uploads/img-5.jpg" /></div>' ) );
check2( 'canonical: empty content true', true === $m_can->invoke( null, '' ) );
check2( 'canonical: uppercase tag false (never overwritten)', false === $m_can->invoke( null, '<IMG CLASS="wp-image-5 size-full" SRC="https://example.test/uploads/img-5.jpg" />' ) );
check2( 'canonical: html comment makes content non-canonical', false === $m_can->invoke( null, '<!-- note --><img class="wp-image-5 size-full" src="https://example.test/uploads/img-5.jpg" />' ) );
check2( 'canonical: long custom attr rejected without error', false === $m_can->invoke( null, '<img class="wp-image-5 size-full" src="https://example.test/uploads/img-5.jpg" data-x="' . str_repeat( 'a', 8000 ) . '" />' ) );

/* 3. sync_content: custom markup preserved, only append (B04/B16/B18) */
function set_album_rows( $ids ) {
	$GLOBALS['album_rows'] = array();
	foreach ( $ids as $id ) {
		$GLOBALS['album_rows'][] = (object) array( 'ID' => $id, 'file' => '2026/12/img-' . $id . '.jpg' );
	}
}
set_album_rows( array( 1, 2 ) );
$GLOBALS['post_types'][10] = 'albums';
$GLOBALS['raw_content'] = '<div class="custom">keep me</div>
<img class="wp-image-1 size-full" src="https://example.test/uploads/img-1.jpg" />';
$r = W2P_Album_Importer::sync_content( 10 );
check2( 'sync: custom markup -> append only, no rebuild', is_array( $r ) && false === $r['rebuilt'] && 1 === $r['appended'] && 0 === $r['missing'] && 0 === strpos( $GLOBALS['raw_content'], '<div class="custom">keep me</div>' ) && false !== strpos( $GLOBALS['raw_content'], 'wp-image-2 size-full' ), json_encode( $r ) );
$m_album_imgs = rm( 'W2P_Album_Importer', 'album_images' );
set_album_rows( array( 1 ) );
$m_album_imgs->invoke( null, 10 );
check2( 'album_images SQL filters image mime', false !== strpos( $GLOBALS['wpdb']->last_sql, 'post_mime_type LIKE' ), $GLOBALS['wpdb']->last_sql );

/* 4. canonical subset rebuilt in menu_order */
set_album_rows( array( 1, 2 ) );
$GLOBALS['raw_content'] = '<img class="wp-image-1 size-full" src="https://example.test/uploads/img-1.jpg" />';
$r = W2P_Album_Importer::sync_content( 10 );
$lines = explode( "\n", $GLOBALS['raw_content'] );
check2( 'sync: pure canonical subset rebuilt in order', is_array( $r ) && true === $r['rebuilt'] && 2 === count( $lines ) && false !== strpos( $lines[0], 'wp-image-1 ' ) && false !== strpos( $lines[1], 'wp-image-2 ' ), json_encode( $r ) . ' ' . $GLOBALS['raw_content'] );

/* 5. modified src not overwritten */
$GLOBALS['raw_content'] = '<img class="wp-image-1 size-full" src="custom.jpg" />';
$r = W2P_Album_Importer::sync_content( 10 );
check2( 'sync: manually modified src kept, append only', is_array( $r ) && false === $r['rebuilt'] && false !== strpos( $GLOBALS['raw_content'], 'src="custom.jpg"' ) && false !== strpos( $GLOBALS['raw_content'], 'wp-image-2 size-full' ), json_encode( $r ) );

/* 6. check_complete uses same IMG class extraction (B18) */
set_album_rows( array( 1, 2 ) );
$GLOBALS['raw_content'] = '<img class="wp-image-50 size-full" src="x" /><p>wp-image-1 wp-image-2</p>';
$cc = W2P_Album_Importer::check_complete( 10, '' );
check2( 'check_complete ignores text/other ids, reports both missing', 2 === $cc['missing_content'], json_encode( $cc ) );
$GLOBALS['raw_content'] = '<!-- <img class="wp-image-1 size-full" src="a" /><img class="wp-image-2 size-full" src="b" /> -->';
$cc = W2P_Album_Importer::check_complete( 10, '' );
check2( 'check_complete ignores imgs inside HTML comments', 2 === $cc['missing_content'], json_encode( $cc ) );
$GLOBALS['raw_content'] = '<img class="wp-image-1 size-full" src="a" /><img class="wp-image-2 size-full" src="b" />';
$cc = W2P_Album_Importer::check_complete( 10, '' );
check2( 'check_complete passes canonical two images', 0 === $cc['missing_content'] && true === $cc['complete'], json_encode( $cc ) );

/* 7. import_one_image reuse metadata gate (B21) */
$m_one = rm( 'W2P_Album_Importer', 'import_one_image' );
$tmp = tempnam( sys_get_temp_dir(), 'w2p-src-' );
$GLOBALS['existing_att'] = 77;
$GLOBALS['att_meta'] = array();
$GLOBALS['att_files'][77] = $tmp;
$GLOBALS['gen_calls'] = 0;
$GLOBALS['gen_result'] = array( 'file' => '2026/12/img-77.jpg' );
$res = $m_one->invoke( null, $tmp, 10, 0 );
check2( 'reuse: missing metadata regenerated', is_array( $res ) && true === $res['reused'] && 77 === $res['attachment_id'] && 1 === $GLOBALS['gen_calls'] && array() !== $GLOBALS['att_meta'][77], json_encode( $res ) );

$GLOBALS['att_meta'] = array();
$GLOBALS['att_files'][77] = $tmp;
$GLOBALS['meta_store_fail'] = true;
$res = $m_one->invoke( null, $tmp, 10, 0 );
$GLOBALS['meta_store_fail'] = false;
check2( 'reuse: metadata store failure returns WP_Error', is_wp_error( $res ) );

$GLOBALS['att_meta'] = array();
$GLOBALS['att_files'][77] = '/no/such/local-file-xyz';
$res = $m_one->invoke( null, $tmp, 10, 0 );
check2( 'reuse: missing header/file -> WP_Error (not silent success)', is_wp_error( $res ) );

$GLOBALS['att_meta'][77] = array( 'file' => 'ok.jpg' );
$GLOBALS['att_files'][77] = $tmp;
$GLOBALS['gen_calls'] = 0;
$res = $m_one->invoke( null, $tmp, 10, 0 );
check2( 'reuse: complete metadata -> no regeneration', is_array( $res ) && true === $res['reused'] && 0 === $GLOBALS['gen_calls'] );

/* 8. import batch missing source: not reported done while incomplete (M-01/B20) */
$GLOBALS['lock_result'] = 1;
$GLOBALS['attachment_count'] = 3;
$GLOBALS['post_meta'][10][ W2P_Album_Importer::META_STATE ] = 'importing';
$res = W2P_Album_Importer::import_image_batch( 10, '/no/such/src-dir', 0, 25 );
check2( 'import: missing source while incomplete -> WP_Error', is_wp_error( $res ) && 'w2p_album_src_missing' === $res->code );

$GLOBALS['post_meta'][10][ W2P_Album_Importer::META_STATE ] = 'done';
$res = W2P_Album_Importer::import_image_batch( 10, '/no/such/src-dir', 0, 25 );
check2( 'import: missing source but state=done -> idempotent success', is_array( $res ) && true === $res['done'] && empty( $res['finalized']['incomplete'] ), json_encode( $res ) );

/* 9. lock busy (B60) */
$GLOBALS['lock_result'] = 0;
$res = W2P_Album_Importer::import_image_batch( 10, '/no/such/src-dir', 0, 25 );
check2( 'import: body lock busy -> WP_Error', is_wp_error( $res ) && 'w2p_album_content_busy' === $res->code );
$GLOBALS['lock_result'] = 1;

/* 10. create_album option lock expiry + CAS release (B20) */
$m_acq = rm( 'W2P_Album_Importer', 'acquire_option_lock' );
$m_rel = rm( 'W2P_Album_Importer', 'release_option_lock' );
$GLOBALS['wp_options'] = array();
$t1 = $m_acq->invoke( null, 'w2p_album_lock_test', 60 );
check2( 'option lock: first acquire works', is_string( $t1 ) && '' !== $t1 );
check2( 'option lock: second acquire blocked', false === $m_acq->invoke( null, 'w2p_album_lock_test', 60 ) );

$GLOBALS['wp_options']['w2p_album_lock_test'] = '1000|stale-owner';
$t2 = $m_acq->invoke( null, 'w2p_album_lock_test', 60 );
check2( 'option lock: stale lock reclaimed', is_string( $t2 ) && $t2 !== $t1 && $t2 === $GLOBALS['wp_options']['w2p_album_lock_test'] );
$m_rel->invoke( null, 'w2p_album_lock_test', 'wrong-token' );
check2( 'option lock: wrong owner cannot release', isset( $GLOBALS['wp_options']['w2p_album_lock_test'] ) );
$m_rel->invoke( null, 'w2p_album_lock_test', $t2 );
check2( 'option lock: owner release clears', ! isset( $GLOBALS['wp_options']['w2p_album_lock_test'] ) );

/* 11. preview cap (B22) */
check2( 'renamer PREVIEW_MAX raised to 500', 500 === W2P_Album_Renamer::PREVIEW_MAX );

@unlink( $tmp );
echo "\n" . ( $fail ? "FAILED: $fail check(s)\n" : "ALL CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
