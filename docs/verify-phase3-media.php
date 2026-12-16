<?php
/**
 * Phase-3 media path & sharding self-check (standalone CLI, no WordPress).
 * Run from plugin root: php docs/verify-phase3-media.php
 */

// phpcs:disable
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['home_url'] = 'https://a.test';
$GLOBALS['site_url'] = 'https://b.test';
$GLOBALS['wp_options'] = array( 'w2p_settings' => array() );
$GLOBALS['shard_time'] = null;
$GLOBALS['media_paths'] = array();
$GLOBALS['fixer_pages'] = array();

function __( $s, $d = null ) { return $s; }
function add_filter( ...$a ) { return true; }
function apply_filters( $tag, $value = null ) {
	if ( 'w2p_uploads_shard_time' === $tag ) {
		return $GLOBALS['shard_time'];
	}
	if ( 'w2p_media_allowed_hosts' === $tag ) {
		return $value;
	}
	return $value;
}
function home_url( $path = '' ) { return $GLOBALS['home_url'] . '/' . ltrim( $path, '/' ); }
function site_url( $path = '' ) { return $GLOBALS['site_url'] . '/' . ltrim( $path, '/' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_current_blog_id() { return 1; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['wp_options'] ) ? $GLOBALS['wp_options'][ $k ] : $d; }
function wp_date( $format, $ts = null ) {
	$ts = ( null === $ts ) ? strtotime( '2026-12-16 09:00:00 UTC' ) : (int) $ts;
	return gmdate( $format, $ts );
}
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function is_admin() { return false; }
function is_singular() { return false; }

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

class StubMetaDb {
	public $prefix = 'wp_';
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $last_error = '';
	public $last_query = '';
	public $last_sql = '';
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $query, $args = null ) {
		$args = is_array( $args ) ? $args : array_slice( func_get_args(), 1 );
		$i    = 0;
		$this->last_query = preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i ] ?? '';
			$i++;
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
		return $this->last_query;
	}
	public function get_col( $sql ) {
		$this->last_sql = $sql;
		if ( false !== strpos( $sql, 'postmeta' ) && preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m ) ) {
			$ids = array();
			foreach ( $m[1] as $raw ) {
				$path = stripslashes( $raw );
				if ( isset( $GLOBALS['media_paths'][ $path ] ) ) {
					foreach ( $GLOBALS['media_paths'][ $path ] as $id ) {
						$ids[ $id ] = true;
					}
				}
			}
			return array_slice( array_keys( $ids ), 0, 2 );
		}
		return array();
	}
	public function get_var( $sql ) { return null; }
	public function query( $sql ) { return 0; }
}
$GLOBALS['wpdb'] = new StubMetaDb();

require_once __DIR__ . '/../includes/functions-media.php';

require_once __DIR__ . '/../includes/class-abstract-module.php';
require_once __DIR__ . '/../includes/modules/performance/module.php';
require_once __DIR__ . '/../includes/modules/media-engine/includes/services/class-audit-service.php';
require_once __DIR__ . '/../includes/modules/media-engine/includes/services/class-url-fixer-service.php';

$fail = 0;
function check3( $name, $cond, $detail = '' ) {
	global $fail;
	if ( $cond ) { echo "PASS  $name\n"; } else { ++$fail; echo "FAIL  $name" . ( $detail ? " — $detail" : '' ) . "\n"; }
}
function rm3( $class, $method ) {
	$m = new ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) { $m->setAccessible( true ); }
	return $m;
}

/* 1. B47/B48 media URL resolution */
$GLOBALS['media_paths'] = array(
	'2026/12/海.jpg' => array( 51 ),
	'2026/12/plain.jpg' => array( 52 ),
	'2026/12/amb.jpg' => array( 61, 62 ),
	'2026/12/a%2Fb.jpg' => array( 91 ),
	'2026/12/a%00b.jpg' => array( 92 ),
);
check3( 'media raw zh URL resolves', 51 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/海.jpg' ) );
check3( 'media percent-encoded zh URL resolves same id', 51 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/%E6%B5%B7.jpg' ) );
check3( 'media percent-encoded digits resolve', 52 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/%70lain.jpg' ) );
check3( 'media site_url alias host allowed', 51 === w2p_media_url_to_attachment_id( 'https://b.test/wp-media/2026/12/海.jpg' ) );
check3( 'media relative URL allowed', 51 === w2p_media_url_to_attachment_id( '/wp-media/2026/12/海.jpg' ) );
check3( 'media unrelated host returns null (fallback)', null === w2p_media_url_to_attachment_id( 'https://evil.test/wp-media/2026/12/海.jpg' ) );
check3( 'media ambiguous match returns 0', 0 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/amb.jpg' ) );
check3( 'media encoded path separator rejected', 0 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026%2F12/海.jpg' ) );
check3( 'media encoded separator/NUL rejected even on literal stored row', 0 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/a%2Fb.jpg' ) && 0 === w2p_media_url_to_attachment_id( 'https://a.test/wp-media/2026/12/a%00b.jpg' ) );
check3( 'media file:// hostless URL returns null', null === w2p_media_url_to_attachment_id( 'file:///wp-media/2026/12/plain.jpg' ) );
check3( 'media non-bucket URL returns null', null === w2p_media_url_to_attachment_id( 'https://a.test/wp-content/uploads/a.jpg' ) );

/* 2. B45 performance historical upload dir preservation */
$perf = ( new ReflectionClass( 'W2P_PerformanceModule' ) )->newInstanceWithoutConstructor();
$GLOBALS['wp_options']['w2p_settings'] = array( 'perf_uploads_shard_enable' => 1, 'perf_uploads_shard_granularity' => 'day' );
$up = array( 'subdir' => '/2020/02', 'basedir' => '/b', 'baseurl' => 'http://x/u', 'path' => '/b/2020/02', 'url' => 'http://x/u/2020/02' );
$out = $perf->filter_upload_dir( $up );
check3( 'perf preserves historical YYYY/MM prefix', '/2020/02/16' === $out['subdir'] && '/b/2020/02/16' === $out['path'], $out['subdir'] );

$custom = array( 'subdir' => '/custom-prefix', 'basedir' => '/b', 'baseurl' => 'http://x/u', 'path' => '/b/custom-prefix', 'url' => 'http://x/u/custom-prefix' );
$out    = $perf->filter_upload_dir( $custom );
check3( 'perf leaves custom prefix untouched', '/custom-prefix' === $out['subdir'] );

$empty = array( 'subdir' => '', 'basedir' => '/b', 'baseurl' => 'http://x/u', 'path' => '/b', 'url' => 'http://x/u' );
$out   = $perf->filter_upload_dir( $empty );
check3( 'perf leaves empty subdir untouched', '' === $out['subdir'] );

$GLOBALS['wp_options']['w2p_settings']['perf_uploads_shard_granularity'] = 'hour';
$out = $perf->filter_upload_dir( array( 'subdir' => '/2026/12', 'basedir' => '/b', 'baseurl' => 'http://x/u' ) );
check3( 'perf hourly appends day/hour to existing YYYY/MM', '/2026/12/16/09' === $out['subdir'], $out['subdir'] );

$GLOBALS['shard_time'] = strtotime( '2020-02-03 04:05:06 UTC' );
$GLOBALS['wp_options']['w2p_settings']['perf_uploads_shard_granularity'] = 'day';
$out = $perf->filter_upload_dir( array( 'subdir' => '/2026/12', 'basedir' => '/b', 'baseurl' => 'http://x/u' ) );
check3( 'perf explicit shard timestamp builds that date', '/2020/02/03' === $out['subdir'], $out['subdir'] );
$GLOBALS['shard_time'] = null;

/* 3. B44 bounded dated directory scanning */
$root = sys_get_temp_dir() . '/w2p-phase3-' . getmypid();
@mkdir( $root . '/2026/12/15/09/10', 0777, true );
file_put_contents( $root . '/root.jpg', 'x' );
file_put_contents( $root . '/2026/12/month.jpg', 'x' );
file_put_contents( $root . '/2026/12/15/day.jpg', 'x' );
file_put_contents( $root . '/2026/12/15/09/hour.jpg', 'x' );
file_put_contents( $root . '/2026/12/15/09/10/deep.jpg', 'x' );
file_put_contents( $root . '/2026/12/other.txt', 'x' );

$audit = ( new ReflectionClass( 'W2P_Media_Audit_Service' ) )->newInstanceWithoutConstructor();
$m_all = rm3( 'W2P_Media_Audit_Service', 'get_all_image_files' );
$files = $m_all->invoke( $audit, $root );
$keys  = array_keys( $files );
sort( $keys );
check3(
	'audit scans root + month + day + hour (bounded), no deeper dirs',
	array( '2026/12/15/09/hour.jpg', '2026/12/15/day.jpg', '2026/12/month.jpg', 'root.jpg' ) === $keys,
	json_encode( $keys )
);

// Specific subdir scan also includes day/hour.
$m_scan = rm3( 'W2P_Media_Audit_Service', 'get_image_files_bounded' );
$sub    = $m_scan->invoke( $audit, $root . '/2026/12', '2026/12', 2 );
$subk   = array_keys( $sub );
sort( $subk );
check3( 'audit specific month scan includes day/hour files', array( '2026/12/15/09/hour.jpg', '2026/12/15/day.jpg', '2026/12/month.jpg' ) === $subk, json_encode( $subk ) );

$fixer = ( new ReflectionClass( 'W2P_Media_Url_Fixer_Service' ) )->newInstanceWithoutConstructor();
$m_pre = rm3( 'W2P_Media_Url_Fixer_Service', 'scan_local_media_files' );
$pre   = $m_pre->invoke( $fixer, $root );
check3( 'url-fixer prerequisite scan counts bounded dated files', 4 === $pre['count'] && count( $pre['samples'] ) === 4, json_encode( $pre ) );

/* 4. B42 scan_posts zero-fixable page keeps raw cursor + has_more */
class TestUrlFixer extends W2P_Media_Url_Fixer_Service {
	public function __construct() {}
	public function get_pending_post_ids( $limit = 20, $last_id = 0, $include_revisions = false ) {
		if ( 0 === (int) $last_id ) {
			return array( 99, 98 );
		}
		return array( 50 );
	}
	public function inspect_post( $post_id ) {
		return array(
			'replacements'  => array(),
			'local_urls'    => array(),
			'external_urls' => array(),
			'has_ext_fix'   => false,
			'has_path_fix'  => false,
		);
	}
}
function get_post( $id ) { return (object) array( 'ID' => $id, 'post_title' => 'P' . $id, 'post_type' => 'post', 'post_date' => '2026-12-16' ); }
function get_edit_post_link( $id, $ctx = '' ) { return '/edit/' . $id; }
function admin_url( $p = '' ) { return 'https://a.test/wp-admin/' . ltrim( $p, '/' ); }

$tf = new TestUrlFixer();
$r1 = $tf->scan_posts( 2, 0 );
check3(
	'zero-fixable full page returns scanned=2, has_more=true, last_id=98, posts=[]',
	array() === $r1['posts'] && 0 === $r1['count'] && 2 === $r1['scanned'] && true === $r1['has_more'] && 98 === $r1['last_id'],
	json_encode( $r1 )
);
$r2 = $tf->scan_posts( 2, 98 );
check3(
	'last partial page returns has_more=false, last_id=50',
	0 === $r2['count'] && 1 === $r2['scanned'] && false === $r2['has_more'] && 50 === $r2['last_id'],
	json_encode( $r2 )
);

// Cleanup temp tree.
$rm = function ( $dir ) use ( &$rm ) {
	if ( ! is_dir( $dir ) ) { return; }
	foreach ( (array) scandir( $dir ) as $e ) {
		if ( '.' === $e || '..' === $e ) { continue; }
		$p = $dir . '/' . $e;
		if ( is_dir( $p ) && ! is_link( $p ) ) { $rm( $p ); } else { @unlink( $p ); }
	}
	@rmdir( $dir );
};
$rm( $root );

echo "\n" . ( $fail ? "FAILED: $fail check(s)\n" : "ALL CHECKS PASSED\n" );
exit( $fail ? 1 : 0 );
