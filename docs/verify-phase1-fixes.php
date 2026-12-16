<?php
/**
 * Phase-1 bug-fix self-check (standalone CLI, no WordPress loaded).
 *
 * Run from plugin root:  php docs/verify-phase1-fixes.php
 * Exits non-zero on any failed assertion. Uses stubbed WP functions / $wpdb so
 * it never touches the real site or database.
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['wp_options']    = array();
$GLOBALS['wp_transients'] = array();
$GLOBALS['wp_posts']      = array();
$GLOBALS['wp_meta']       = array();

function __( $s, $d = null ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._\-]/', '', (string) $s ); }
function wp_unslash( $s ) { return is_array( $s ) ? array_map( 'wp_unslash', $s ) : stripslashes( (string) $s ); }
function wp_slash( $s ) { return is_array( $s ) ? array_map( 'wp_slash', $s ) : addslashes( (string) $s ); }
function current_time( $type = 'mysql', $gmt = 0 ) { return 'mysql' === $type ? '2026-12-16 10:00:00' : time(); }
function get_current_user_id() { return 1; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['wp_options'] ) ? $GLOBALS['wp_options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) {
	if ( ! empty( $GLOBALS['simulate_option_fail'] ) ) {
		return false;
	}
	$GLOBALS['wp_options'][ $k ] = $v;
	return true;
}
function add_option( $k, $v = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $k, $GLOBALS['wp_options'] ) ) {
		return false;
	}
	$GLOBALS['wp_options'][ $k ] = $v;
	return true;
}
function delete_option( $k ) { unset( $GLOBALS['wp_options'][ $k ] ); return true; }
function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['wp_transients'] ) ? $GLOBALS['wp_transients'][ $k ] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['wp_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['wp_transients'][ $k ] ); return true; }

class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

function wp_stub_post( $id, $title, $type = 'albums', $status = 'publish', $content = '' ) {
	$GLOBALS['wp_posts'][ $id ] = (object) array(
		'ID'                => $id,
		'post_title'        => $title,
		'post_type'         => $type,
		'post_status'       => $status,
		'post_content'      => $content,
		'post_modified_gmt' => '2026-12-16 01:00:00',
	);
}
function get_post_status( $id ) { return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ]->post_status : false; }
function get_post( $id ) { return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ] : null; }
function get_post_type( $id ) { return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ]->post_type : false; }
function get_post_field( $field, $id ) { return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ]->$field : ''; }
function get_post_meta( $id, $key = '', $single = false ) { return isset( $GLOBALS['wp_meta'][ $id ][ $key ] ) ? $GLOBALS['wp_meta'][ $id ][ $key ] : ''; }
function wp_update_post( $arr, $wp_error = false ) {
	$id = (int) $arr['ID'];
	if ( in_array( $id, $GLOBALS['fail_update_ids'], true ) ) {
		return new WP_Error( 'update_failed', 'simulated write failure' );
	}
	if ( ! isset( $GLOBALS['wp_posts'][ $id ] ) ) {
		return 0;
	}
	if ( isset( $arr['post_title'] ) ) {
		// WordPress unslashes input in wp_insert_post/wp_update_post.
		$GLOBALS['wp_posts'][ $id ]->post_title = stripslashes( (string) $arr['post_title'] );
	}
	return $id;
}
function wp_insert_post( $arr ) {
	$GLOBALS['insert_calls'] = ( $GLOBALS['insert_calls'] ?? 0 ) + 1;
	$id = 9000 + $GLOBALS['insert_calls'];
	wp_stub_post( $id, isset( $arr['post_title'] ) ? stripslashes( (string) $arr['post_title'] ) : '', $arr['post_type'] ?? 'post', $arr['post_status'] ?? 'publish', isset( $arr['post_content'] ) ? stripslashes( (string) $arr['post_content'] ) : '' );
	return $id;
}
function update_post_meta( $id, $k, $v ) { $GLOBALS['wp_meta'][ $id ][ $k ] = $v; return true; }
function clean_post_cache( $id ) {}
function add_filter( ...$a ) { return true; }
function remove_filter( ...$a ) { return true; }
function apply_filters( $tag, $value = null ) { return $value; }
function has_action( $tag ) { return false; }
function do_action( $tag, ...$args ) { return null; }
function wp_cache_delete( ...$a ) { return true; }
function wp_cache_delete_backup_stub() {}
function clean_post_cache_deep( ...$a ) {}
function wp_trash_post( $id ) {
	$GLOBALS['trash_calls'][] = $id;
	if ( in_array( $id, $GLOBALS['trashed_ids'], true ) || in_array( $id, $GLOBALS['refuse_trash_ids'] ?? array(), true ) ) {
		return false; // Already in trash / vetoed by a hook: core returns false.
	}
	$GLOBALS['trashed_ids'][] = $id;
	return true;
}
function wp_kses_post( $s ) { return $s; }
function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir() . '/w2p-phase1-verify-uploads' ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || @mkdir( $dir, 0777, true ); }
function wp_delete_post( $id, $force = false ) {
	if ( in_array( $id, $GLOBALS['refuse_delete_ids'], true ) ) {
		return false;
	}
	if ( isset( $GLOBALS['wp_posts'][ $id ] ) ) {
		unset( $GLOBALS['wp_posts'][ $id ] );
	}
	$GLOBALS['chapter_ids'] = array_values( array_diff( $GLOBALS['chapter_ids'] ?? array(), array( $id ) ) );
	return true;
}
function get_the_title( $id ) { return get_post_field( 'post_title', $id ); }
function check_ajax_referer( ...$a ) { return 1; }
function current_user_can( ...$a ) { return true; }
class JsonExit extends Exception {
	public $payload;
	public $status;
	public function __construct( $payload, $status = null ) { $this->payload = $payload; $this->status = $status; parent::__construct( 'json-exit' ); }
}
function wp_send_json_success( $data = null ) { throw new JsonExit( array( 'success' => true, 'data' => $data ), 200 ); }
function wp_send_json_error( $data = null, $status = null ) { throw new JsonExit( array( 'success' => false, 'data' => $data ), $status ); }

require_once __DIR__ . '/../includes/class-abstract-module.php';

/** CLI $wpdb stub supporting the queries used by the checks. */
class StubWpdb {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $options = 'wp_options';
	public $last_sql = '';
	public function query( $sql ) {
		if ( preg_match( "/INSERT IGNORE INTO (?:\S+) \(option_name, option_value, autoload\) VALUES \('([^']+)', '([^']*)'/", $sql, $m ) ) {
			if ( array_key_exists( $m[1], $GLOBALS['wp_options'] ) ) {
				return 0;
			}
			$GLOBALS['wp_options'][ $m[1] ] = stripslashes( $m[2] );
			return 1;
		}
		if ( preg_match( "/DELETE FROM (?:\S+) WHERE option_name = '([^']+)' AND option_value = '([^']*)'/", $sql, $m ) ) {
			if ( isset( $GLOBALS['wp_options'][ $m[1] ] ) && stripslashes( $m[2] ) === $GLOBALS['wp_options'][ $m[1] ] ) {
				unset( $GLOBALS['wp_options'][ $m[1] ] );
				return 1;
			}
			return 0;
		}
		return 0;
	}
	public function get_var( $sql ) {
		if ( preg_match( "/SELECT option_value FROM (?:\S+) WHERE option_name = '([^']+)'/", $sql, $m ) ) {
			return isset( $GLOBALS['wp_options'][ $m[1] ] ) ? $GLOBALS['wp_options'][ $m[1] ] : null;
		}
		return null;
	}
	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
	public function prepare( $query, $args = null ) {
		$args = is_array( $args ) ? $args : array_slice( func_get_args(), 1 );
		$i = 0;
		$this->last_sql = preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i ] ?? '';
			$i++;
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
		return $this->last_sql;
	}
	public function get_col( $sql ) {
		$this->last_sql = $sql;
		if ( strpos( $sql, '_thumbnail_id' ) !== false ) {
			return $GLOBALS['featured_ids'] ?? array();
		}
		// Novel chapter cursor query.
		$after = preg_match( '/pm\.post_id\s*>\s*(\d+)/', $sql, $m ) ? (int) $m[1] : 0;
		$limit = preg_match( '/LIMIT\s+(\d+)/i', $sql, $m2 ) ? (int) $m2[1] : 9999;
		$ids   = $GLOBALS['chapter_ids'] ?? array();
		if ( strpos( $sql, "NOT IN ('trash'" ) !== false ) {
			$ids = array_values( array_diff( $ids, $GLOBALS['trashed_ids'] ?? array() ) );
		}
		$ids = array_values( array_filter( $ids, function ( $id ) use ( $after ) { return $id > $after; } ) );
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}
	public function get_results( $sql ) {
		$this->last_sql = $sql;
		$after = preg_match( '/ID\s*>\s*(\d+)/', $sql, $m ) ? (int) $m[1] : 0;
		$out   = array();
		foreach ( $GLOBALS['content_rows'] ?? array() as $row ) {
			if ( $row->ID > $after ) {
				$out[] = $row;
			}
		}
		return array_slice( $out, 0, 100 );
	}
}
$GLOBALS['wpdb'] = new StubWpdb();

$GLOBALS['fail_update_ids']   = array();
$GLOBALS['refuse_delete_ids'] = array();
$GLOBALS['trashed_ids']       = array();
$GLOBALS['chapter_ids']       = array();
$GLOBALS['insert_calls']      = 0;

require_once __DIR__ . '/../includes/modules/album-importer/includes/class-album-renamer.php';
require_once __DIR__ . '/../includes/modules/novel-manager/includes/class-novel-importer.php';
require_once __DIR__ . '/../includes/modules/novel-manager/module.php';
require_once __DIR__ . '/../includes/modules/accelerate/includes/class-image-cleanup.php';
require_once __DIR__ . '/../includes/modules/auto-publish/includes/class-ajax.php';

$failures = 0;
function check( $name, $cond, $detail = '' ) {
	global $failures;
	if ( $cond ) {
		echo "PASS  $name\n";
	} else {
		++$failures;
		echo "FAIL  $name" . ( '' !== $detail ? " — $detail" : '' ) . "\n";
	}
}

/* ---------------------------------------------------------------- 1. Renamer snapshot / rollback */
for ( $i = 1; $i <= 25; $i++ ) {
	wp_stub_post( $i, 'Old ' . $i );
}
$GLOBALS['wp_posts'][23]->post_title = '';
$GLOBALS['wp_posts'][24]->post_title = "  spaced \\ slash  ";

$first = W2P_Album_Renamer::save_backup( array_combine( range( 1, 20 ), array_fill( 0, 20, 'x' ) ), 'opA', true );
check( 'renamer first batch snapshot', is_array( $first ) && 20 === $first['saved'] && 'opA' === get_option( W2P_Album_Renamer::BACKUP_OPTION )['op_id'] );

$second = W2P_Album_Renamer::save_backup( array( 21 => 'x' ), 'opA', false );
$merged = get_option( W2P_Album_Renamer::BACKUP_OPTION );
check( 'renamer second batch appends (21 total)', is_array( $second ) && 21 === $second['saved'] && 21 === count( $merged['titles'] ) && isset( $merged['titles'][21] ) );

$third = W2P_Album_Renamer::save_backup( array( 1 => 'x', 22 => 'x' ), 'opA', false );
$merged = get_option( W2P_Album_Renamer::BACKUP_OPTION );
check( 'renamer keeps first-seen title across batches', is_array( $third ) && 'Old 1' === $merged['titles'][1] && 'Old 22' === $merged['titles'][22] && 22 === count( $merged['titles'] ) );

$mismatch = W2P_Album_Renamer::save_backup( array( 5 => 'x' ), 'opB', false );
check( 'renamer rejects foreign op mid-operation', is_wp_error( $mismatch ) );

$replay = W2P_Album_Renamer::save_backup( array( 1 => 'x' ), 'opA', true );
$after_replay = get_option( W2P_Album_Renamer::BACKUP_OPTION );
check( 'renamer replaying op_start for same op keeps first snapshot', is_array( $replay ) && 'opA' === $after_replay['op_id'] && 'Old 21' === $after_replay['titles'][21] && 'Old 1' === $after_replay['titles'][1], json_encode( $after_replay ) );

$reset = W2P_Album_Renamer::save_backup( array( 23 => 'x', 24 => 'x' ), 'opB', true );
$state = get_option( W2P_Album_Renamer::BACKUP_OPTION );
check( 'renamer new op_start resets; empty/raw titles kept', is_array( $reset ) && 'opB' === $state['op_id'] && array_key_exists( 23, $state['titles'] ) && '' === $state['titles'][23] && "  spaced \\ slash  " === $state['titles'][24] );

// apply_titles must preserve a backslash through wp_update_post's unslash.
$res = W2P_Album_Renamer::apply_titles( array( 1 => "New \\ title" ) );
check( 'renamer apply preserves backslash', 1 === $res['updated'] && "New \\ title" === $GLOBALS['wp_posts'][1]->post_title );

// Rollback: partial failure keeps only retryable rows and reports real restored count.
wp_stub_post( 31, 'O31' );
wp_stub_post( 32, 'O32' );
wp_stub_post( 33, 'O33' );
W2P_Album_Renamer::save_backup( array( 31 => 'N', 32 => 'N', 33 => 'N' ), 'rb', true );
W2P_Album_Renamer::apply_titles( array( 31 => 'N31', 32 => 'N32', 33 => 'N33' ) );
$GLOBALS['fail_update_ids'] = array( 32 );
$rb = W2P_Album_Renamer::rollback();
$st = get_option( W2P_Album_Renamer::BACKUP_OPTION );
check( 'renamer rollback reports actual restored + keeps failed snapshot', 2 === $rb['restored'] && 1 === $rb['failed'] && array( 32 ) === array_keys( $st['titles'] ) && 'O31' === $GLOBALS['wp_posts'][31]->post_title && 'O33' === $GLOBALS['wp_posts'][33]->post_title, json_encode( $rb ) );
$GLOBALS['fail_update_ids'] = array();
$rb2 = W2P_Album_Renamer::rollback();
check( 'renamer rollback retry restores failed row and clears snapshot', 1 === $rb2['restored'] && 0 === $rb2['failed'] && false === get_option( W2P_Album_Renamer::BACKUP_OPTION ) && 'O32' === $GLOBALS['wp_posts'][32]->post_title );

// Lock.
check( 'renamer lock blocks other owner', true === W2P_Album_Renamer::acquire_lock( 'a' ) && false === W2P_Album_Renamer::acquire_lock( 'b' ) );
check( 'renamer lock blocks same-owner reentry', false === W2P_Album_Renamer::acquire_lock( 'a' ) );
W2P_Album_Renamer::release_lock( 'a' );
check( 'renamer lock released for next owner', true === W2P_Album_Renamer::acquire_lock( 'b' ) );
W2P_Album_Renamer::release_lock( 'b' );

// Backup write failure rejects before apply (module aborts on WP_Error).
$GLOBALS['simulate_option_fail'] = true;
$failed_backup = W2P_Album_Renamer::save_backup( array( 1 => 'x' ), 'failop', true );
$GLOBALS['simulate_option_fail'] = false;
check( 'renamer rejects when snapshot cannot persist', is_wp_error( $failed_backup ) );

/* ---------------------------------------------------------------- 2. Novel cascade cursor */
wp_stub_post( 50, 'Novel', 'novel' );
$mod = ( new ReflectionClass( 'W2P_NovelManagerModule' ) )->newInstanceWithoutConstructor();
$GLOBALS['chapter_ids'] = array( 7, 8, 9 );
$GLOBALS['trashed_ids'] = array( 7 );
$GLOBALS['trash_calls'] = array();
$mod->cascade_trash_chapters( 50 );
check( 'novel trash excludes already-trashed chapters', array( 8, 9 ) === $GLOBALS['trash_calls'] && in_array( 8, $GLOBALS['trashed_ids'], true ) && in_array( 9, $GLOBALS['trashed_ids'], true ), json_encode( $GLOBALS['trash_calls'] ) );

// Zero progress on refused trash still terminates (cursor advances past them).
$GLOBALS['chapter_ids']     = array( 7, 8 );
$GLOBALS['trashed_ids']     = array();
$GLOBALS['refuse_trash_ids'] = array( 7, 8 );
$GLOBALS['trash_calls']     = array();
$mod->cascade_trash_chapters( 50 );
check( 'novel trash terminates on zero-progress batch', array( 7, 8 ) === $GLOBALS['trash_calls'] );

// Delete cascade removes all chapter rows including trashed ones.
$GLOBALS['chapter_ids']     = array( 11, 12, 13 );
$GLOBALS['trashed_ids']     = array( 12 );
$GLOBALS['refuse_delete_ids'] = array();
$mod->cascade_delete_chapters( 50 );
check( 'novel delete cascade empties chapter set', array() === $GLOBALS['chapter_ids'] );

/* ---------------------------------------------------------------- 3. Novel import batch */
wp_stub_post( 100, 'Book', 'novel' );
$GLOBALS['insert_calls'] = 0;
$GLOBALS['wp_options']['w2p_novel_active_import_task'] = array(
	'task_id'        => 'NEW',
	'novel_id'       => 100,
	'novel_title'    => 'Book',
	'total_chapters' => 3,
	'imported_count' => 0,
);
$importer = ( new ReflectionClass( 'W2P_Novel_Importer' ) )->newInstanceWithoutConstructor();
$chapters = array(
	array( 'title' => 'A', 'content' => 'a' ),
	array( 'title' => '', 'content' => 'b' ),
	array( 'title' => 'C', 'content' => 'c' ),
);

$old = $importer->import_chapters_batch( 100, $chapters, 1, 'OLD', 0 );
check( 'import rejects stale task before writing', false === $old['success'] && 0 === ( $GLOBALS['insert_calls'] ?? 0 ) && 0 === ( (int) get_option( 'w2p_novel_active_import_task' )['imported_count'] ) );

$nopos = $importer->import_chapters_batch( 100, $chapters, 1, 'NEW' );
check( 'import rejects missing position for a named task', false === $nopos['success'] && 0 === ( $GLOBALS['insert_calls'] ?? 0 ) );

$badpos = $importer->import_chapters_batch( 100, $chapters, 1, 'NEW', 1 );
check( 'import rejects wrong position before writing', false === $badpos['success'] && 0 === ( $GLOBALS['insert_calls'] ?? 0 ) );

$partial = $importer->import_chapters_batch( 100, $chapters, 1, 'NEW', 0 );
$task    = get_option( 'w2p_novel_active_import_task' );
check( 'import stops at failure and advances only written prefix', false === $partial['success'] && 1 === $partial['created'] && 1 === $partial['failed'] && 1 === ( $GLOBALS['insert_calls'] ?? 0 ) && 1 === $task['imported_count'] && ! empty( $partial['message'] ), json_encode( $partial ) );

$rest = $importer->import_chapters_batch( 100, array( array( 'title' => 'B2', 'content' => 'b' ), array( 'title' => 'C', 'content' => 'c' ) ), 1, 'NEW', 1 );
check( 'import resume finishes and discards completed task', true === $rest['success'] && 2 === $rest['created'] && 0 === $rest['failed'] && false === get_option( 'w2p_novel_active_import_task' ) && 3 === ( $GLOBALS['insert_calls'] ?? 0 ), json_encode( $rest ) );

/* ---------------------------------------------------------------- 4. Accelerate shared references */
$GLOBALS['featured_ids'] = array( 5 );
unset( $GLOBALS['wp_posts'][5], $GLOBALS['wp_posts'][6], $GLOBALS['wp_posts'][7], $GLOBALS['wp_posts'][25] );
$GLOBALS['wp_meta'] = array(
	25 => array( '_wp_attached_file' => '2026/12/file25.jpg' ),
);
$GLOBALS['content_rows'] = array(
	(object) array( 'ID' => 11, 'post_content' => '<img class="wp-image-6" src="x">' ),
	(object) array( 'ID' => 25, 'post_content' => '<p>see file25.jpg here</p>' ),
);
$cleanup = ( new ReflectionClass( 'W2P_Accelerate_ImageCleanup' ) )->newInstanceWithoutConstructor();
$m = new ReflectionMethod( 'W2P_Accelerate_ImageCleanup', 'cleanup_images_find_shared_attachments' );
$shared = $m->invoke( $cleanup, array( 5, 6, 7, 25 ) );
check( 'shared detection: featured + content + basename, not unused', isset( $shared[5], $shared[6], $shared[25] ) && ! isset( $shared[7] ), json_encode( array_keys( $shared ) ) );

// 25 candidate IDs: the 25th referenced only via content must still be detected.
$many = range( 100, 124 );
$GLOBALS['featured_ids'] = array();
$GLOBALS['content_rows'] = array( (object) array( 'ID' => 500, 'post_content' => '...wp-image-124...' ) );
$shared_many = $m->invoke( $cleanup, $many );
check( 'shared detection has no silent result cap (25th still found)', isset( $shared_many[124] ) && 1 === count( $shared_many ) );

/* ---------------------------------------------------------------- 5. Auto Publish binding/version */
class SpyPublisher {
	public $calls = array();
	public function publish_post( $id, $source = 'manual', $content = null ) { $this->calls[] = array( $id, $source, $content ); return true; }
}
wp_stub_post( 10, 'Draft A', 'post', 'draft', 'body' );
$spy = new SpyPublisher();
$ajax = new W2P_AutoPublish_Ajax( null, $spy );
$_POST = array( 'post_id' => 10, 'version' => 'wrong', 'post_content' => 'body' );
$got = null;
try { $ajax->ajax_process_publish(); } catch ( JsonExit $e ) { $got = $e; }
check( 'auto-publish rejects stale version with 409 and no publish', $got && 409 === $got->status && array() === $spy->calls );

$_POST = array( 'post_id' => 10, 'version' => W2P_AutoPublish_Ajax::draft_version( $GLOBALS['wp_posts'][10] ), 'post_content' => 'new body' );
$got = null;
try { $ajax->ajax_process_publish(); } catch ( JsonExit $e ) { $got = $e; }
check( 'auto-publish publishes the bound draft when version matches', $got && true === $got->payload['success'] && 1 === count( $spy->calls ) && 10 === $spy->calls[0][0] && 'new body' === $spy->calls[0][2] );

// Already published (status changed) -> conflict even if caller sends old version.
$GLOBALS['wp_posts'][10]->post_status = 'publish';
$_POST = array( 'post_id' => 10, 'version' => W2P_AutoPublish_Ajax::draft_version( $GLOBALS['wp_posts'][10] ), 'post_content' => 'x' );
$got = null;
try { $ajax->ajax_process_publish(); } catch ( JsonExit $e ) { $got = $e; }
check( 'auto-publish refuses non-draft bound post', $got && 409 === $got->status && 1 === count( $spy->calls ) );

/* ---------------------------------------------------------------- 6. Phase-4 write fidelity / persistence */
$slash_title   = 'Slash \\ "Q" title';
$slash_content = "Line \\ path\nsecond <strong>line</strong>";
$before_calls  = (int) ( $GLOBALS['insert_calls'] ?? 0 );
$slash_res     = $importer->import_chapters_batch( 100, array( array( 'title' => $slash_title, 'content' => $slash_content ) ), 1, '', 0 );
$new_id        = 9000 + (int) ( $GLOBALS['insert_calls'] ?? 0 );
check(
	'phase4 chapter insert preserves backslash/quotes through wp_slash',
	! empty( $slash_res['success'] ) && 1 === $slash_res['created'] && isset( $GLOBALS['wp_posts'][ $new_id ] )
		&& $GLOBALS['wp_posts'][ $new_id ]->post_title === $slash_title
		&& $GLOBALS['wp_posts'][ $new_id ]->post_content === $slash_content,
	json_encode( $slash_res ) . ' title=' . ( $GLOBALS['wp_posts'][ $new_id ]->post_title ?? 'n/a' )
);

wp_stub_post( 41, 'O41' );
wp_stub_post( 42, 'O42' );
W2P_Album_Renamer::save_backup( array( 41 => 'x', 42 => 'x' ), 'bkerr', true );
W2P_Album_Renamer::apply_titles( array( 41 => 'N41', 42 => 'N42' ) );
$GLOBALS['fail_update_ids']    = array( 42 );
$GLOBALS['simulate_option_fail'] = true;
$rb_err = W2P_Album_Renamer::rollback();
$GLOBALS['simulate_option_fail'] = false;
$GLOBALS['fail_update_ids']      = array();
check(
	'phase4 rollback reports backup_error when remaining snapshot cannot persist',
	1 === (int) $rb_err['restored'] && 1 === (int) $rb_err['failed'] && ! empty( $rb_err['backup_error'] ),
	json_encode( $rb_err )
);
$rb_retry = W2P_Album_Renamer::rollback();
check(
	'phase4 rollback retry restores remaining row and clears backup_error',
	1 === (int) $rb_retry['restored'] && empty( $rb_retry['backup_error'] ) && 'O41' === get_post_field( 'post_title', 41 ) && 'O42' === get_post_field( 'post_title', 42 ) && false === get_option( W2P_Album_Renamer::BACKUP_OPTION ),
	json_encode( $rb_retry )
);

echo "\n" . ( $failures ? "FAILED: $failures check(s)\n" : "ALL CHECKS PASSED\n" );
exit( $failures ? 1 : 0 );
