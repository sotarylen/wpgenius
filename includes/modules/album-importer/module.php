<?php
/**
 * Album Importer Module
 *
 * 图集导入模组：扫描只读挂载目录下的图集子目录，按目录名解析元数据（工作室/模特/日期/编号/图片数量），
 * 生成待导入列表；导入时为每套图集创建一篇 albums，并把该目录下图片写入媒体库。
 *
 * 依赖：ACF（写字段）、ACF Post Type UI 注册的 albums 文章类型、photostudio / humans 分类法。
 * 挂载点可读性属运行期状态，刻意不放进 check_requirements（详见 class-album-importer.php 的 get_mount_status）。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-album-name-parser.php';
require_once __DIR__ . '/includes/class-album-importer.php';
require_once __DIR__ . '/includes/class-album-renamer.php';
require_once __DIR__ . '/includes/class-album-fetcher.php';

/**
 * Class W2P_AlbumImporterModule
 */
class W2P_AlbumImporterModule extends W2P_Abstract_Module {

	/**
	 * 模块唯一标识
	 */
	public static function id() {
		return 'album-importer';
	}

	/**
	 * 模块名称
	 */
	public static function name() {
		return __( 'Album Importer', 'wp-genius' );
	}

	/**
	 * 模块图标
	 */
	public static function icon() {
		return 'fa-solid fa-images';
	}

	/**
	 * 模块描述
	 */
	public static function description() {
		return __( 'Scan a local directory of photo sets, parse studio / model / date / serial from each subdirectory name, then create albums posts and import the images into the media library.', 'wp-genius' );
	}

	/**
	 * 硬依赖检查：缺失则禁止启用模块。
	 *
	 * 只放「语义依赖」——ACF、albums 文章类型、两个分类法。
	 * 挂载点可读属运行期环境状态，放进这里会导致挂载偶发不可读时模块被 loader 整块跳过、用户进不了设置页自救。
	 *
	 * @return true|WP_Error
	 */
	public function check_requirements() {
		$missing = array();

		if ( ! function_exists( 'acf' ) && ! class_exists( 'ACF' ) ) {
			$missing[] = __( 'Advanced Custom Fields (ACF) plugin is not active.', 'wp-genius' );
		}

		if ( ! post_type_exists( 'albums' ) ) {
			/* translators: %s: post type name */
			$missing[] = sprintf( __( 'Custom post type "%s" is not registered.', 'wp-genius' ), 'albums' );
		}

		foreach ( array( 'photostudio', 'humans' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				/* translators: %s: taxonomy name */
				$missing[] = sprintf( __( 'Taxonomy "%s" is not registered.', 'wp-genius' ), $taxonomy );
			}
		}

		if ( ! empty( $missing ) ) {
			return new WP_Error(
				'w2p_album_importer_requirements_failed',
				__( 'Album Importer requires:', 'wp-genius' ) . ' ' . implode( ' ', $missing )
			);
		}

		return true;
	}

	/**
	 * 环境检测页用的结构化依赖状态。
	 *
	 * @return array
	 */
	public static function get_requirements_status() {
		$acf_active = function_exists( 'acf' ) || class_exists( 'ACF' );
		$has_albums = post_type_exists( 'albums' );
		$has_studio = taxonomy_exists( 'photostudio' );
		$has_humans = taxonomy_exists( 'humans' );

		return array(
			'module_id'   => 'album-importer',
			'module_name' => __( 'Album Importer', 'wp-genius' ),
			'all_passed'  => $acf_active && $has_albums && $has_studio && $has_humans,
			'items'       => array(
				array(
					'name'        => __( 'Advanced Custom Fields (ACF)', 'wp-genius' ),
					'required'    => true,
					'status'      => $acf_active,
					'description' => __( 'Required for writing album number, release date and count.', 'wp-genius' ),
					'action_url'  => $acf_active ? '' : admin_url( 'plugin-install.php?s=Advanced+Custom+Fields&tab=search&type=term' ),
					'action_text' => $acf_active ? '' : __( 'Install ACF', 'wp-genius' ),
				),
				array(
					/* translators: %s: post type name */
					'name'        => sprintf( __( 'Custom Post Type: "%s"', 'wp-genius' ), 'albums' ),
					'required'    => true,
					'status'      => $has_albums,
					'description' => __( 'Target post type for imported albums.', 'wp-genius' ),
					'action_url'  => $has_albums ? '' : ( $acf_active ? admin_url( 'edit.php?post_type=acf-post-type' ) : '' ),
					'action_text' => $has_albums ? '' : __( 'Create Post Type', 'wp-genius' ),
				),
				array(
					/* translators: %s: taxonomy name */
					'name'        => sprintf( __( 'Taxonomy: "%s"', 'wp-genius' ), 'photostudio' ),
					'required'    => true,
					'status'      => $has_studio,
					'description' => __( 'Stores the studio parsed from the directory name.', 'wp-genius' ),
					'action_url'  => $has_studio ? '' : ( $acf_active ? admin_url( 'edit.php?post_type=acf-taxonomy' ) : '' ),
					'action_text' => $has_studio ? '' : __( 'Create Taxonomy', 'wp-genius' ),
				),
				array(
					/* translators: %s: taxonomy name */
					'name'        => sprintf( __( 'Taxonomy: "%s"', 'wp-genius' ), 'humans' ),
					'required'    => true,
					'status'      => $has_humans,
					'description' => __( 'Stores the model names matched from the directory name.', 'wp-genius' ),
					'action_url'  => $has_humans ? '' : ( $acf_active ? admin_url( 'edit.php?post_type=acf-taxonomy' ) : '' ),
					'action_text' => $has_humans ? '' : __( 'Create Taxonomy', 'wp-genius' ),
				),
			),
		);
	}

	/**
	 * 模块初始化
	 */
	public function init() {
		add_action( 'wp_ajax_w2p_album_browse', array( $this, 'ajax_browse' ) );
		add_action( 'wp_ajax_w2p_album_scan', array( $this, 'ajax_scan' ) );
		add_action( 'wp_ajax_w2p_album_create', array( $this, 'ajax_create_album' ) );
		add_action( 'wp_ajax_w2p_album_import_batch', array( $this, 'ajax_import_batch' ) );
		add_action( 'wp_ajax_w2p_album_discard', array( $this, 'ajax_discard_album' ) );

		// 批量重命名 / 图数量重算（tab-rename）。
		add_action( 'wp_ajax_w2p_album_rename_list', array( $this, 'ajax_rename_list' ) );
		add_action( 'wp_ajax_w2p_album_rename_preview', array( $this, 'ajax_rename_preview' ) );
		add_action( 'wp_ajax_w2p_album_rename_recalc', array( $this, 'ajax_rename_recalc' ) );
		add_action( 'wp_ajax_w2p_album_rename_apply', array( $this, 'ajax_rename_apply' ) );
		add_action( 'wp_ajax_w2p_album_rename_rollback', array( $this, 'ajax_rename_rollback' ) );

		// 套图补齐：albums 编辑页的按钮 → n8n webhook。
		add_action( 'wp_ajax_w2p_album_fetch_images', array( $this, 'ajax_fetch_images' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_fetch_metabox' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
	}

	/**
	 * AJAX: 浏览一层子目录，供界面逐级下钻选目录。
	 */
	public function ajax_browse() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		// 用 sanitize_abs_path() 而不是 sanitize_text_field()：后者会把连续空白折叠成一个空格，
		// 把「2021 2022  陆萱萱」这类含双空格的真实目录名改坏，导致 is_dir() 失败。
		$path   = isset( $_POST['path'] ) ? W2P_Album_Importer::sanitize_abs_path( wp_unslash( $_POST['path'] ) ) : '';
		$result = W2P_Album_Importer::browse( $path );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		$scope                      = W2P_Album_Importer::resolve_scope( $result['path'] );
		$result['scope']            = $scope['mode'];
		$result['set_like_subdirs'] = $scope['set_like_subdirs'];

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: 扫描用户选中的目录。
	 */
	public function ajax_scan() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		// 大目录递归数图可能超过默认执行时限。
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 部分环境禁用了该函数。
		}

		// 同 ajax_browse：不能用 sanitize_text_field()，它会折叠目录名里的连续空白。
		$path = isset( $_POST['path'] ) ? W2P_Album_Importer::sanitize_abs_path( wp_unslash( $_POST['path'] ) ) : '';

		if ( ! $this->is_path_allowed( $path ) ) {
			wp_send_json_error( __( 'Directory is outside the allowed browse root.', 'wp-genius' ) );
		}

		$rows = W2P_Album_Importer::scan( $path );

		if ( is_wp_error( $rows ) ) {
			wp_send_json_error( $rows->get_error_message() );
		}

		$scope = W2P_Album_Importer::resolve_scope( $path );

		wp_send_json_success(
			array(
				'path'  => $path,
				'scope' => $scope['mode'],
				'total' => count( $rows ),
				'rows'  => $rows,
			)
		);
	}

	/**
	 * AJAX: 为单个候选目录创建 albums 文章。
	 */
	public function ajax_create_album() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		$payload = $this->read_payload();

		if ( is_wp_error( $payload ) ) {
			wp_send_json_error( $payload->get_error_message() );
		}

		$post_id = W2P_Album_Importer::create_album( $payload, get_current_user_id() );
		if ( is_wp_error( $post_id ) ) {
			wp_send_json_error( $post_id->get_error_message() );
		}

		$images = W2P_Album_Importer::collect_images( $payload['abs_path'] );

		wp_send_json_success(
			array(
				'album_id' => $post_id,
				'src_dir'  => $payload['abs_path'],
				'total'    => count( $images ),
			)
		);
	}

	/**
	 * AJAX: 单批图片入库（前端循环调用直到 done）。
	 */
	public function ajax_import_batch() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 部分环境禁用了该函数。
		}

		// ⚠️ 批次游标参数名必须叫 w2p_offset，绝不能改回 offset。
		// us-core（Impreza 主题）的 US_Filter_Indexer::index() 会**无条件**读 $_POST['offset']，
		// 当作它自己「全站重建过滤器索引」的续跑游标，而它就挂在 save_post 上。
		// 于是本请求只要带过 offset > 0，这一批的 wp_update_post()（写正文那次）就会顺手被它
		// 拉去做全站重建：实测每批 32.7 万条 SQL、内存从 46MB 涨到 510MB 后 512MB 爆掉，
		// 单批 60~95s。第 1 批 offset=0 幸免，所以症状是「第一批正常、之后每批都卡」。
		$album_id = isset( $_POST['album_id'] ) ? absint( $_POST['album_id'] ) : 0;
		$offset   = isset( $_POST['w2p_offset'] ) ? absint( $_POST['w2p_offset'] ) : 0;
		// src_dir 是磁盘目录，同样不能用会折叠连续空白的 sanitize_text_field()（详见 ajax_browse）。
		$src_dir = isset( $_POST['src_dir'] ) ? W2P_Album_Importer::sanitize_abs_path( wp_unslash( $_POST['src_dir'] ) ) : '';

		if ( ! $album_id ) {
			wp_send_json_error( __( 'Invalid album ID.', 'wp-genius' ) );
		}

		if ( ! $this->is_path_allowed( $src_dir ) ) {
			wp_send_json_error( __( 'Source directory is outside the allowed scan root.', 'wp-genius' ) );
		}

		$result = W2P_Album_Importer::import_image_batch(
			$album_id,
			$src_dir,
			$offset,
			W2P_Album_Importer::DEFAULT_BATCH
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		// 本请求已到尾声，FPM 进程随后回收，运行时缓存不需要手动清。
		// 原 `wp_cache_flush()` 已移除，两个理由：
		//  ① 它是 flushDB —— 清的是**整个共享 Redis**，会把其它后台请求/其它标签页的缓存一起打掉；
		//  ② 一批图要跑 30~40s，期间 Redis 连接被服务端判为闲置；这里正好是那之后的**第一次**缓存操作，
		//     于是每批都稳定踩中 `RedisException: read error on connection`（只在错误日志里刷噪音，见 wp-config 的 graceful 设置）。
		if ( function_exists( 'gc_collect_cycles' ) ) {
			gc_collect_cycles();
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: 丢弃一条导入记录（删文章 + 附件；源目录不动）。
	 *
	 * 给「中断后遗留的、状态永远停在 importing 的行」一个出口——这正是用户实测时卡住的场景。
	 */
	public function ajax_discard_album() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		$album_id = isset( $_POST['album_id'] ) ? absint( $_POST['album_id'] ) : 0;

		if ( ! $album_id ) {
			wp_send_json_error( __( 'Invalid album ID.', 'wp-genius' ) );
		}

		$result = W2P_Album_Importer::discard_album( $album_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: 按工作室取一批图集（keyset 分页）。
	 *
	 * 一次只回一页。站上单个工作室最多 1645 篇（GRAPHIS GALS），
	 * 一次性全量返回会让 JSON 与 DOM 一起爆 —— 这是 novel-manager 章节列表的现成教训。
	 */
	public function ajax_rename_list() {
		$this->guard_rename_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce 由 guard_rename_request() 校验（phpcs 看不穿跨方法调用）。
		$studio = isset( $_POST['studio'] ) ? absint( $_POST['studio'] ) : 0;
		$cursor = isset( $_POST['cursor'] ) ? absint( $_POST['cursor'] ) : 0;
		$limit  = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : W2P_Album_Renamer::MAX_PAGE;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_send_json_success( W2P_Album_Renamer::get_page( $studio, $cursor, $limit ) );
	}

	/**
	 * AJAX: 预览新标题（只算不写）。
	 *
	 * 模板模式与单变量模式共用一个动作，用 `tpl` / `patch` 区分。
	 * 服务端算完直接返回对照数据，前端填进 New Title 列。
	 */
	public function ajax_rename_preview() {
		$this->guard_rename_request();

		$ids = $this->read_id_list();

		if ( empty( $ids ) ) {
			wp_send_json_error( __( 'Nothing selected.', 'wp-genius' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce 由 guard_rename_request 校验。
		$tpl   = isset( $_POST['tpl'] ) ? sanitize_text_field( wp_unslash( $_POST['tpl'] ) ) : '';
		$patch = isset( $_POST['patch'] ) ? sanitize_text_field( wp_unslash( $_POST['patch'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_send_json_success( W2P_Album_Renamer::preview( $ids, $tpl, $patch ) );
	}

	/**
	 * AJAX: 重算并回写所选文章的图数量。
	 */
	public function ajax_rename_recalc() {
		$this->guard_rename_request();

		$ids = $this->read_id_list();

		wp_send_json_success( W2P_Album_Renamer::recalc_counts( $ids ) );
	}

	/**
	 * AJAX: 批量写入新标题（前端分批调用）。
	 *
	 * ⚠️ 备份在这里落库，不在渲染预览时。理由：渲染预览时标题还没确定，
	 * 存了也没用；而落库前存一次，才能保证「这次改的」和「能回的」严格对应。
	 */
	public function ajax_rename_apply() {
		$this->guard_rename_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce 由 guard_rename_request 校验。
		$items = array();
		if ( isset( $_POST['items'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['items'] ), true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$items[] = array(
						'id'    => isset( $row['id'] ) ? absint( $row['id'] ) : 0,
						'title' => isset( $row['title'] ) ? sanitize_text_field( wp_unslash( $row['title'] ) ) : '',
					);
				}
			}
		}
		$skip_backup = ! empty( $_POST['skip_backup'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( empty( $items ) ) {
			wp_send_json_error( __( 'Nothing to apply.', 'wp-genius' ) );
		}

		$backup = array( 'saved' => 0 );
		if ( ! $skip_backup ) {
			$backup = W2P_Album_Renamer::save_backup( $items );
		}

		$result = W2P_Album_Renamer::apply_titles( $items );

		$result['backup'] = $backup;
		wp_send_json_success( $result );
	}

	/**
	 * AJAX: 回滚到最近一次重命名前的标题快照。
	 */
	public function ajax_rename_rollback() {
		$this->guard_rename_request();

		$result = W2P_Album_Renamer::rollback();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	/**
	 * 重命名相关的公共前置校验：nonce + 权限。
	 *
	 * 四个 AJAX 动作共用，与导入侧现有的写法保持一致。
	 */
	private function guard_rename_request() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}
	}

	/**
	 * 读取前端传来的文章 ID 列表（JSON 数组）。
	 *
	 * 逐个 absint，不接受调用方传来的其它字段 —— 批量接口最怕的就是「顺手多写一个字段」。
	 *
	 * @return array
	 */
	private function read_id_list() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce 由调用方校验。
		if ( empty( $_POST['ids'] ) ) {
			return array();
		}

		$decoded = json_decode( wp_unslash( $_POST['ids'] ), true );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		// 单批最多 500 条：一次请求改太多篇，FPM 子进程会长时间占着不放。
		return array_slice( array_values( array_filter( array_map( 'absint', $decoded ) ) ), 0, 500 );
	}

	/**
	 * 读取并校验前端提交的候选数据。
	 *
	 * @return array|WP_Error
	 */
	private function read_payload() {
		// 调用方（ajax_create_album）已执行 check_ajax_referer；本方法只负责读取与净化。
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce 由调用方校验。
		// 同 ajax_browse：abs_path 是磁盘路径，不能用会折叠连续空白的 sanitize_text_field()。
		$abs_path = isset( $_POST['abs_path'] ) ? W2P_Album_Importer::sanitize_abs_path( wp_unslash( $_POST['abs_path'] ) ) : '';

		if ( ! $this->is_path_allowed( $abs_path ) ) {
			return new WP_Error( 'w2p_album_path_denied', __( 'Source directory is outside the allowed scan root.', 'wp-genius' ) );
		}

		// 模特名单以 JSON 数组提交，服务端逐个用既有词条解析，不信任前端传来的词条 ID。
		$human_names = array();
		if ( ! empty( $_POST['human_names'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['human_names'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 逐个元素 sanitize_text_field。
			if ( is_array( $decoded ) ) {
				$human_names = array_filter( array_map( 'sanitize_text_field', $decoded ) );
			}
		}

		$payload = array(
			'abs_path'    => $abs_path,
			'title'       => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			'number'      => isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '',
			'date'        => isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '',
			'studio'      => isset( $_POST['studio'] ) ? sanitize_text_field( wp_unslash( $_POST['studio'] ) ) : '',
			'human_names' => array_values( $human_names ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $payload;
	}

	/**
	 * 路径白名单：必须落在配置的扫描根之内（realpath 前缀校验，防穿越）。
	 *
	 * @param string $path 待校验路径。
	 * @return bool
	 */
	private function is_path_allowed( $path ) {
		$path = W2P_Album_Importer::sanitize_abs_path( $path );
		if ( '' === $path ) {
			return false;
		}

		return W2P_Album_Importer::is_within( $path, W2P_Album_Importer::get_browse_root() );
	}

	/**
	 * 在 albums 编辑页挂「套图补齐」元框。
	 *
	 * 站点用的是经典编辑器（us-core 用 use_block_editor_for_post_type → false 全局关掉了古腾堡），
	 * 元框会落在正文下方的正常位置，不需要额外的区块侧栏适配。
	 */
	public function register_fetch_metabox() {
		if ( ! post_type_exists( 'albums' ) ) {
			return;
		}

		add_meta_box(
			'w2p-album-fetch',
			__( 'Fetch Missing Images (xiuren.biz)', 'wp-genius' ),
			array( $this, 'render_fetch_metabox' ),
			'albums',
			'side',
			'high'
		);
	}

	/**
	 * 渲染「套图补齐」元框。
	 *
	 * @param WP_Post $post 当前文章。
	 */
	public function render_fetch_metabox( $post ) {
		$number = W2P_Album_Fetcher::get_number( $post->ID );
		$prefix = W2P_Album_Fetcher::default_prefix();

		include plugin_dir_path( __FILE__ ) . 'views/metabox-fetch.php';
	}

	/**
	 * AJAX: 按编号去 xiuren.biz 抓一套图，交回前端回填。
	 *
	 * 只做转发与鉴权，不写库：正文与 ACF 字段都由前端写进编辑器缓冲，
	 * 用户看过之后再自己保存。这样按钮不可能覆盖掉正在编辑的内容。
	 */
	public function ajax_fetch_images() {
		check_ajax_referer( 'w2p_album_importer_nonce', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

		if ( ! $post_id || 'albums' !== get_post_type( $post_id ) ) {
			wp_send_json_error( __( 'Not a valid album post.', 'wp-genius' ) );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-genius' ) );
		}

		// 编号与前缀都是短文本，不涉及路径，用 sanitize_text_field 即可。
		$number = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : '';
		$prefix = isset( $_POST['prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['prefix'] ) ) : '';

		if ( '' === trim( $prefix ) ) {
			$prefix = W2P_Album_Fetcher::default_prefix();
		}

		// 浏览器代抓回传的原始结果。前端只在 n8n 报 network 失败时才会带这个字段。
		//
		// ⚠️ 体积上限不是防御性冗余，而是必需的：一套图 20 篇的响应含完整正文，
		// 无上限就等于允许任何人往这个接口塞任意大小的 JSON，
		// 撑爆 FPM（池子只有 6 个子进程、容器 1GiB）的内存。
		// 上限按「单套图的实际大小 × 余量」定，超了直接拒，不做部分解析。
		$raw = null;

		if ( isset( $_POST['raw'] ) ) {
			$raw_json = wp_unslash( $_POST['raw'] );

			if ( ! is_string( $raw_json ) || strlen( $raw_json ) > W2P_Album_Fetcher::MAX_RAW_BYTES ) {
				wp_send_json_error(
					sprintf(
						/* translators: %s: size limit in megabytes */
						__( 'Browser fallback payload is too large (limit: %s MB).', 'wp-genius' ),
						(int) ( W2P_Album_Fetcher::MAX_RAW_BYTES / 1048576 )
					)
				);
			}

			$decoded = json_decode( $raw_json, true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 是 JSON，交给下面的 is_array 与 n8n 侧的结构校验，逐字段净化没有意义。

			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			}
		}

		$data = W2P_Album_Fetcher::fetch( $number, $prefix, $raw );

		if ( is_wp_error( $data ) ) {
			wp_send_json_error( $data->get_error_message() );
		}

		// n8n 无论成败都回 200 + JSON，所以要读 ok 字段而不是状态码。
		// 失败时把整个结构交回前端 —— 前端要靠 reason / fetch_url 决定是否改用浏览器代抓。
		if ( empty( $data['ok'] ) ) {
			if ( empty( $data['message'] ) ) {
				$data['message'] = __( 'Fetch failed — n8n gave no reason.', 'wp-genius' );
			}

			wp_send_json_error( $data );
		}

		wp_send_json_success( $data );
	}

	/**
	 * 静态资产注册与参数注入
	 *
	 * @param string $hook 当前后台页面 hook。
	 */
	public function enqueue_admin_scripts( $hook ) {
		$screen = get_current_screen();

		if ( ! $screen ) {
			return;
		}

		// albums 编辑页：只挂「套图补齐」按钮那一支，设置页那套资产不在这里加载。
		if ( 'albums' === $screen->post_type && 'post' === $screen->base ) {
			$this->enqueue_fetch_assets();
			return;
		}

		if ( false === strpos( $screen->id, 'wp-genius-settings' ) ) {
			return;
		}

		$module_url = plugin_dir_url( __FILE__ );
		$css_file   = plugin_dir_path( __FILE__ ) . 'assets/css/admin.css';
		$js_file    = plugin_dir_path( __FILE__ ) . 'assets/js/album-importer.js';

		wp_enqueue_style(
			'w2p-album-importer-css',
			$module_url . 'assets/css/admin.css',
			array(),
			file_exists( $css_file ) ? filemtime( $css_file ) : W2P_VERSION
		);

		wp_enqueue_script(
			'w2p-album-importer-js',
			$module_url . 'assets/js/album-importer.js',
			array( 'jquery', 'w2p-admin-ui' ),
			file_exists( $js_file ) ? filemtime( $js_file ) : W2P_VERSION,
			true
		);

		// 重命名工作台：独立脚本，只在 tab-rename 里被用到的 DOM 存在时才初始化。
		$rename_js = plugin_dir_path( __FILE__ ) . 'assets/js/album-renamer.js';
		wp_enqueue_script(
			'w2p-album-renamer-js',
			$module_url . 'assets/js/album-renamer.js',
			array( 'jquery', 'w2p-admin-ui' ),
			file_exists( $rename_js ) ? filemtime( $rename_js ) : W2P_VERSION,
			true
		);

		wp_localize_script(
			'w2p-album-renamer-js',
			'w2pAlbumRenameParams',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'w2p_album_importer_nonce' ),
				'variables'  => array_keys( W2P_Album_Renamer::variable_map() ),
				'applyBatch' => W2P_Album_Renamer::APPLY_BATCH,
				'hasBackup'  => W2P_Album_Renamer::has_backup(),
				'studios'    => W2P_Album_Renamer::list_studios(),
				'i18n'       => array(
					'loading'         => __( 'Loading albums...', 'wp-genius' ),
					'loadFailed'      => __( 'Failed to load albums.', 'wp-genius' ),
					'noAlbums'        => __( 'No albums for this studio.', 'wp-genius' ),
					'pickStudio'      => __( 'Pick a studio to load its albums.', 'wp-genius' ),
					'nothingSelected' => __( 'Please select at least one album.', 'wp-genius' ),
					/* translators: 1: albums already loaded, 2: total albums */
					'loadedCount'     => __( 'Loaded %1$s / %2$s albums.', 'wp-genius' ),
					'tplRequired'     => __( 'Enter a title template first.', 'wp-genius' ),
					/* translators: %s: number of albums that would change */
					'previewReady'    => __( '%s albums would be renamed. Review the New Title column, then click Apply.', 'wp-genius' ),
					'previewClean'    => __( 'Every selected album already has the target title. Nothing to do.', 'wp-genius' ),
					/* translators: %s: number of albums to be renamed */
					'confirmApply'    => __( 'These titles will be replaced on %s albums. The previous titles are saved and can be restored with Undo. Proceed?', 'wp-genius' ),
					/* translators: 1: albums renamed, 2: albums sent */
					'applying'        => __( 'Applying: %1$s / %2$s', 'wp-genius' ),
					'applied'         => __( 'Titles updated.', 'wp-genius' ),
					/* translators: 1: albums changed, 2: albums checked */
					'applyDone'       => __( 'Done. %1$s of %2$s albums renamed.', 'wp-genius' ),
					'applyFailed'     => __( 'Failed to update titles.', 'wp-genius' ),
					'confirmUndo'     => __( 'Restore the titles saved before the last bulk rename?', 'wp-genius' ),
					/* translators: %s: number of albums restored */
					'undone'          => __( 'Restored %s album titles.', 'wp-genius' ),
					'undoFailed'      => __( 'Nothing to restore.', 'wp-genius' ),
					/* translators: 1: albums updated, 2: albums checked */
					'recalcDone'      => __( 'Image counts recalculated: %1$s of %2$s changed.', 'wp-genius' ),
					'recalcFailed'    => __( 'Failed to recalculate image counts.', 'wp-genius' ),
					'patchPick'       => __( 'Pick which part of the title to normalize.', 'wp-genius' ),
					/* translators: %s: number of albums patched */
					'patchDone'       => __( '%s titles patched. Some titles may have had no recognizable part — check the preview.', 'wp-genius' ),
					/* translators: %s: number of albums that could not be patched */
					'patchMissed'     => __( '%s titles had no recognizable part and were left unchanged.', 'wp-genius' ),
					'tplPreview'      => __( 'Preview', 'wp-genius' ),
					'tplInsert'       => __( 'Click a variable to insert it into the template.', 'wp-genius' ),
				),
			)
		);

		wp_localize_script(
			'w2p-album-importer-js',
			'w2pAlbumParams',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'w2p_album_importer_nonce' ),
				'browseRoot' => W2P_Album_Importer::get_browse_root(),
				'i18n'       => array(
					'browsing'          => __( 'Opening directory...', 'wp-genius' ),
					'browseFailed'      => __( 'Failed to open the directory.', 'wp-genius' ),
					'emptyDir'          => __( 'No subdirectories here — this folder itself can be scanned.', 'wp-genius' ),
					'scopeSingle'       => __( 'This folder will be treated as ONE photo set.', 'wp-genius' ),
					/* translators: %s: number of photo sets in this folder */
					'scopeCollection'   => __( 'This folder will be expanded into %s photo sets.', 'wp-genius' ),
					'scanning'          => __( 'Scanning, please wait...', 'wp-genius' ),
					'scanFailed'        => __( 'Scan failed.', 'wp-genius' ),
					/* translators: 1: processed image count, 2: total image count */
					'importing'         => __( 'Importing images: %1$s / %2$s', 'wp-genius' ),
					'creatingAlbum'     => __( 'Creating album record...', 'wp-genius' ),
					'importDone'        => __( 'Import complete.', 'wp-genius' ),
					'importFailed'      => __( 'Import failed.', 'wp-genius' ),
					'importTimeout'     => __( 'The server did not respond in time. Sets already imported are kept — scan again to resume the rest.', 'wp-genius' ),
					'confirmImport'     => __( 'Import the selected sets now?', 'wp-genius' ),
					'nothingSelected'   => __( 'Please select at least one set.', 'wp-genius' ),
					'navFrozen'         => __( 'Please wait for the import to finish before changing directory.', 'wp-genius' ),
					'statusNew'         => __( 'New', 'wp-genius' ),
					'statusExists'      => __( 'Exists', 'wp-genius' ),
					'statusResume'      => __( 'Resume', 'wp-genius' ),
					'statusNoImage'     => __( 'No images', 'wp-genius' ),
					'statusReview'      => __( 'Needs review', 'wp-genius' ),
					'statusWarning'     => __( 'Warnings', 'wp-genius' ),
					'stop'              => __( 'Stop', 'wp-genius' ),
					'stopConfirm'       => __( 'Stop importing? Sets already finished stay imported; the one in progress can be resumed later.', 'wp-genius' ),
					'stopped'           => __( 'Stopped. Finished sets are kept — scan again to resume the rest.', 'wp-genius' ),
					'discard'           => __( 'Discard', 'wp-genius' ),
					'discardConfirm'    => __( 'Delete this album record and all images it imported? The source folder is NOT touched. This cannot be undone.', 'wp-genius' ),
					'discarded'         => __( 'Album record discarded.', 'wp-genius' ),
					'discardFailed'     => __( 'Failed to discard the album.', 'wp-genius' ),
					/* translators: 1: sets finished, 2: total sets */
					'progressSets'      => __( 'Sets: %1$s / %2$s', 'wp-genius' ),
					/* translators: 1: album title, 2: images done in it, 3: images in it */
					'progressCurrent'   => __( 'Current: %1$s — %2$s / %3$s', 'wp-genius' ),
					/* translators: %s: estimated remaining minutes */
					'etaMinutes'        => __( 'About %s min left', 'wp-genius' ),
					/* translators: %s: estimated remaining seconds */
					'etaSeconds'        => __( 'About %s s left', 'wp-genius' ),
					/* translators: %s: folder path the source was moved to */
					'sourceMoved'       => __( 'Source folder moved to %s', 'wp-genius' ),
					'sourceMoveFailed'  => __( 'Imported, but the source folder could not be moved.', 'wp-genius' ),
					'tagDesc'           => __( 'Looks like a description, not a model. Click to create it as a model anyway.', 'wp-genius' ),
					'studioNoTerm'      => __( 'No matching photostudio term; the studio will not be linked.', 'wp-genius' ),
					'studioNone'        => __( '— no studio —', 'wp-genius' ),
					/* translators: %s: studio name parsed from the directory name */
					'studioCreate'      => __( '＋ Create "%s"', 'wp-genius' ),
					'tagRemove'         => __( 'Remove', 'wp-genius' ),
					'tagLinked'         => __( 'Linked to an existing model.', 'wp-genius' ),
					'tagNotLinked'      => __( 'Not linked. Click to create it as a new model.', 'wp-genius' ),
					'tagWillCreate'     => __( 'Will be created as a new model.', 'wp-genius' ),
					'modelsNoTerm'      => __( 'Grey tokens have no matching humans term and will not be linked.', 'wp-genius' ),
					/* translators: %s: number of failed items */
					'importFailedCount' => __( '%s failed.', 'wp-genius' ),
					/* translators: %s: list of failed file names */
					'failedFiles'       => __( 'Failed files: %s', 'wp-genius' ),
				),
			)
		);
	}

	/**
	 * albums 编辑页的「套图补齐」资产。
	 *
	 * 不复用设置页那套（admin.css / album-importer.js 都是按设置页 DOM 写的），
	 * 另开一支只服务元框的 css + js，互不干扰。
	 */
	private function enqueue_fetch_assets() {
		$module_url = plugin_dir_url( __FILE__ );
		$js_file    = plugin_dir_path( __FILE__ ) . 'assets/js/album-fetcher.js';
		$css_file   = plugin_dir_path( __FILE__ ) . 'assets/css/fetcher.css';

		wp_enqueue_style(
			'w2p-album-fetcher-css',
			$module_url . 'assets/css/fetcher.css',
			array(),
			file_exists( $css_file ) ? filemtime( $css_file ) : W2P_VERSION
		);

		wp_enqueue_script(
			'w2p-album-fetcher-js',
			$module_url . 'assets/js/album-fetcher.js',
			array( 'jquery' ),
			file_exists( $js_file ) ? filemtime( $js_file ) : W2P_VERSION,
			true
		);

		// 当前编辑中的文章。新建文章时若还没生成 auto-draft，这里会是 0，
		// 前端据此提示「先保存一次再抓取」。
		$current = get_post();
		$post_id = ( $current instanceof WP_Post ) ? (int) $current->ID : 0;

		wp_localize_script(
			'w2p-album-fetcher-js',
			'w2pAlbumFetchParams',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'w2p_album_importer_nonce' ),
				'postId'   => $post_id,
				// ACF 字段键交给前端，避免在 JS 里硬编码 field_xxxxx。
				'countKey' => W2P_Album_Fetcher::field_key( 'album-count' ),
				'pubKey'   => W2P_Album_Fetcher::field_key( 'album-pub' ),
				'i18n'     => array(
					'fetching'          => __( 'Fetching, please wait...', 'wp-genius' ),
					'needNumber'        => __( 'Enter the album number first.', 'wp-genius' ),
					'needSave'          => __( 'This album has not been saved yet. Save it once before fetching.', 'wp-genius' ),
					'noEditor'          => __( 'Content editor not found — the images were not inserted.', 'wp-genius' ),
					/* translators: 1: number of images fetched, 2: album title */
					'done'              => __( 'Appended %1$s images: %2$s', 'wp-genius' ),
					/* translators: %s: list of field labels that were filled, joined by locale-aware separator */
					'appliedSuffix'     => __( '(%s)', 'wp-genius' ),
					/* translators: %s: separator between field labels */
					'listSeparator'     => __( ', ', 'wp-genius' ),
					'countSet'          => __( 'image count filled', 'wp-genius' ),
					'pubSet'            => __( 'release date filled', 'wp-genius' ),
					'failed'            => __( 'Fetch failed. Please try again later.', 'wp-genius' ),
					'browserFetch'      => __( 'Server cannot reach the source site — fetching through the browser...', 'wp-genius' ),
					/* translators: %s: underlying error message */
					'browserFailed'     => __( 'Browser fallback fetch also failed: %s', 'wp-genius' ),
					'browserBadPayload' => __( 'The source site returned an unexpected format.', 'wp-genius' ),
					/* translators: %s: HTTP status code */
					'browserHttpError'  => __( 'HTTP %s', 'wp-genius' ),
				),
			)
		);
	}
}
