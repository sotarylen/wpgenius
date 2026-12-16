<?php
/**
 * Performance Module
 *
 * 站点级性能开关集合。当前包含：
 *   1. 上传目录分片（upload_dir sharding）—— 把新上传写入 YYYY/MM/DD（可选按小时），
 *      避免单个月目录堆到百万条目后，任何目录操作（删除/扫描/备份）都被拖死。
 *
 * 设计约束（2026-10-18）：
 *   - 只影响「新上传」落哪个目录；已有附件的路径存在 _wp_attached_file 里，不会被改写。
 *     因此本功能被关闭/插件被停用时，后果是「性能静默回退」，不是「媒体结构损坏」。
 *   - 开关一旦启用即锁定，只能停用模块或改库回退；同时用 Site Health 检测兜底，
 *     防止「设置里开着、代码没跑」这种静默失效。
 *
 * @package WP_Genius
 * @subpackage Modules
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_PerformanceModule
 */
class W2P_PerformanceModule extends W2P_Abstract_Module {

	/** 设置键：是否启用分片（存于 w2p_settings） */
	const OPT_ENABLE = 'perf_uploads_shard_enable';

	/** 设置键：分片粒度 day|hour */
	const OPT_GRANULARITY = 'perf_uploads_shard_granularity';

	/** 独立 option：是否已锁定（故意不放 w2p_settings，避免被表单覆盖） */
	const OPT_LOCKED = 'w2p_perf_uploads_shard_locked';

	/** 提示用的 transient 键 */
	const NOTICE_LOCK       = 'w2p_perf_shard_lock_notice';
	const NOTICE_DEACTIVATE = 'w2p_perf_shard_deactivated_notice';

	/**
	 * 本请求内 upload_dir 过滤器是否已挂上。
	 *
	 * @var bool
	 */
	protected static $shard_active = false;

	public static function id() {
		return 'performance';
	}

	public static function name() {
		return __( 'Performance', 'wp-genius' );
	}

	public static function description() {
		return __( 'Site-wide performance switches. Currently: upload directory sharding to avoid million-entry folders.', 'wp-genius' );
	}

	public static function icon() {
		return 'fa-solid fa-gauge-high';
	}

	/**
	 * 模块初始化。
	 */
	public function init() {
		if ( $this->is_sharding_enabled() ) {
			add_filter( 'upload_dir', array( $this, 'filter_upload_dir' ), 10 );
			self::$shard_active = true;
		}

		add_filter( 'site_status_tests', array( $this, 'register_site_health_tests' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
		add_filter( 'pre_update_option_w2p_settings', array( $this, 'enforce_lock' ), 20, 2 );

		if ( defined( 'WP_GENIUS_FILE' ) ) {
			register_deactivation_hook( WP_GENIUS_FILE, array( __CLASS__, 'on_plugin_deactivate' ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * 设置读取
	 * ------------------------------------------------------------------ */

	/**
	 * 读取 w2p_settings。
	 *
	 * @return array
	 */
	protected function all_settings() {
		$all = get_option( 'w2p_settings', array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * 分片是否开启（设置层）。
	 *
	 * @return bool
	 */
	public function is_sharding_enabled() {
		$all = $this->all_settings();
		return ! empty( $all[ self::OPT_ENABLE ] );
	}

	/**
	 * 分片粒度。
	 *
	 * @return string day|hour
	 */
	public function granularity() {
		$all = $this->all_settings();
		$g   = isset( $all[ self::OPT_GRANULARITY ] ) ? (string) $all[ self::OPT_GRANULARITY ] : 'day';
		return in_array( $g, array( 'day', 'hour' ), true ) ? $g : 'day';
	}

	/**
	 * 粒度的人类可读标签。
	 *
	 * @return string
	 */
	public function granularity_label() {
		return 'hour' === $this->granularity()
			? __( 'By hour', 'wp-genius' )
			: __( 'By day', 'wp-genius' );
	}

	/**
	 * 当前生效的分片目录（示例，用于后台展示）。
	 *
	 * @return string
	 */
	public function current_subdir_preview() {
		return $this->build_subdir( null );
	}

	/**
	 * 按粒度拼出子目录。
	 *
	 * @param int|null $ts UTC 时间戳；null 表示现在。
	 * @return string
	 */
	protected function build_subdir( $ts ) {
		$sub = '/' . wp_date( 'Y/m/d', $ts );
		if ( 'hour' === $this->granularity() ) {
			$sub .= '/' . wp_date( 'H', $ts );
		}
		return $sub;
	}

	/* ---------------------------------------------------------------------
	 * 核心：upload_dir 过滤器
	 * ------------------------------------------------------------------ */

	/**
	 * 改写新上传的落盘目录。
	 *
	 * 与 WordPress「设置 → 媒体 → 按年月归档」的关系（定死，避免两个开关打架）：
	 *   - 该勾选框关闭 → core 传进来的 subdir 为空 → 本过滤器不干预，保持扁平目录。
	 *   - 该勾选框开启 → 在 core 的 YYYY/MM 基础上再追加 DD（可选 HH）。
	 *
	 * @param array $uploads wp_upload_dir() 的返回结构。
	 * @return array
	 */
	public function filter_upload_dir( $uploads ) {
		if ( empty( $uploads['subdir'] ) ) {
			return $uploads;
		}

		/**
		 * 批量导入时按批次注入时间戳，让同一批图片散到不同目录。
		 *
		 * 注意时区语义：这里传的是「绝对时间点」，目录名由 wp_date() 按**站点时区**渲染。
		 * 想按本地时间分片，请显式带偏移，例如 strtotime( '2026-10-18 09:00:00 +08:00' )；
		 * 直接写 strtotime( '2026-10-18 09:00:00' ) 会按 PHP 默认时区解释，容易差出 8 小时。
		 *
		 * @param int|null $timestamp 绝对时间戳；null 表示「现在」。
		 */
		$ts = apply_filters( 'w2p_uploads_shard_time', null );

		if ( null === $ts ) {
			// Preserve the year/month (or any custom prefix) core already computed,
			// e.g. wp_upload_dir( '2020/02' ) must stay under /2020/02 — not today's date.
			$base = (string) $uploads['subdir'];
			if ( ! preg_match( '#^/\d{4}/\d{2}$#', $base ) ) {
				return $uploads; // Custom/non-date prefix: do not touch it.
			}
			$sub = $base . '/' . wp_date( 'd' );
			if ( 'hour' === $this->granularity() ) {
				$sub .= '/' . wp_date( 'H' );
			}
		} else {
			// Explicit shard timestamp: caller asked for a specific point in time.
			$sub = $this->build_subdir( $ts );
		}

		/**
		 * 最终覆盖点：允许导入脚本直接给出完整子目录（如 '/2026/10/18-09'）。
		 * 返回空字符串表示放弃改写。
		 *
		 * @param string   $sub     计算出的子目录。
		 * @param int|null $ts      时间戳。
		 * @param array    $uploads 原始结构。
		 */
		$sub = (string) apply_filters( 'w2p_uploads_shard_subdir', $sub, $ts, $uploads );

		if ( '' === $sub ) {
			return $uploads;
		}

		$uploads['subdir'] = $sub;
		$uploads['path']   = $uploads['basedir'] . $sub;
		$uploads['url']    = $uploads['baseurl'] . $sub;

		return $uploads;
	}

	/* ---------------------------------------------------------------------
	 * 锁定：启用后不允许通过设置页关闭
	 * ------------------------------------------------------------------ */

	/**
	 * 首次开启即上锁；已上锁时拒绝关闭。
	 *
	 * @param mixed $new 新值。
	 * @param mixed $old 旧值。
	 * @return mixed
	 */
	public function enforce_lock( $new, $old ) {
		if ( ! is_array( $new ) ) {
			return $new;
		}

		$was_on = is_array( $old ) && ! empty( $old[ self::OPT_ENABLE ] );
		$now_on = ! empty( $new[ self::OPT_ENABLE ] );
		$locked = (int) get_option( self::OPT_LOCKED, 0 );

		if ( $now_on && ! $was_on ) {
			update_option( self::OPT_LOCKED, 1, false );
			return $new;
		}

		if ( $locked && $was_on && ! $now_on ) {
			$new[ self::OPT_ENABLE ] = 1;
			set_transient( self::NOTICE_LOCK, 1, 5 * MINUTE_IN_SECONDS );
		}

		return $new;
	}

	/**
	 * 插件停用时提醒：分片还开着，但代码不再运行。
	 */
	public static function on_plugin_deactivate() {
		$all = get_option( 'w2p_settings', array() );
		if ( is_array( $all ) && ! empty( $all[ self::OPT_ENABLE ] ) ) {
			set_transient( self::NOTICE_DEACTIVATE, 1, WEEK_IN_SECONDS );
			if ( class_exists( 'W2P_Logger' ) ) {
				W2P_Logger::warning(
					'WP Genius was deactivated while upload directory sharding is still enabled; new uploads will fall back to year/month folders.',
					'performance'
				);
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * 可见性：Site Health + 后台提示
	 * ------------------------------------------------------------------ */

	/**
	 * 注册 Site Health 检测项。
	 *
	 * @param array $tests 现有检测项。
	 * @return array
	 */
	public function register_site_health_tests( $tests ) {
		$tests['direct']['w2p_uploads_sharding'] = array(
			'label' => __( 'Upload directory sharding (WP Genius)', 'wp-genius' ),
			'test'  => array( $this, 'site_health_test' ),
		);
		return $tests;
	}

	/**
	 * Site Health 检测回调。
	 *
	 * 关键点：捕获「设置里开着、过滤器没挂上」这种静默失效
	 *（典型原因：Performance 模块被关掉、或插件被停用后重新启用但模块未加载）。
	 *
	 * @return array
	 */
	public function site_health_test() {
		$enabled = $this->is_sharding_enabled();
		$active  = self::$shard_active;
		$badge   = array(
			'label' => __( 'Performance', 'wp-genius' ),
			'color' => 'blue',
		);

		if ( $enabled && $active ) {
			return array(
				'label'       => __( 'Upload directory sharding is active', 'wp-genius' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: granularity label, 2: example subdirectory. */
							__( 'New uploads go to a sharded folder (%1$s), for example %2$s.', 'wp-genius' ),
							$this->granularity_label(),
							$this->current_subdir_preview()
						)
					)
				),
				'test'        => 'w2p_uploads_sharding',
			);
		}

		if ( $enabled && ! $active ) {
			return array(
				'label'       => __( 'Upload directory sharding is enabled but inactive', 'wp-genius' ),
				'status'      => 'critical',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'The setting is on, but the upload_dir filter is not registered. This usually means the Performance module is turned off or the plugin was deactivated. New uploads will fall back to year/month folders.', 'wp-genius' )
				),
				'actions'     => sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'tools.php?page=wp-genius-settings' ) ),
					esc_html__( 'Check module switches', 'wp-genius' )
				),
				'test'        => 'w2p_uploads_sharding',
			);
		}

		return array(
			'label'       => __( 'Consider enabling upload directory sharding', 'wp-genius' ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => sprintf(
				'<p>%s</p>',
				esc_html__( 'All new uploads currently go to a YYYY/MM folder. With a large media library a single month folder can reach millions of entries, which makes delete, scan and backup operations very slow. Sharding splits them by day (or hour).', 'wp-genius' )
			),
			'actions'     => sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'tools.php?page=wp-genius-settings' ) ),
				esc_html__( 'Go to the Performance module', 'wp-genius' )
			),
			'test'        => 'w2p_uploads_sharding',
		);
	}

	/**
	 * 后台提示：媒体设置页只读说明 + 锁定/停用提醒。
	 */
	public function render_admin_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// 1) 设置 → 媒体：显示真实生效的规则
		if ( $screen && 'options-media' === $screen->id ) {
			$rule = $this->is_sharding_enabled()
				? sprintf(
					/* translators: 1: granularity label, 2: example subdirectory. */
					__( 'Enabled, %1$s, for example %2$s', 'wp-genius' ),
					$this->granularity_label(),
					$this->current_subdir_preview()
				)
				: __( 'Not enabled (WordPress default year/month folders are used)', 'wp-genius' );

			printf(
				'<div class="notice notice-info"><p><strong>%s</strong>: %s</p><p>%s</p></div>',
				esc_html__( 'Upload directory sharding (WP Genius)', 'wp-genius' ),
				esc_html( $rule ),
				esc_html__( 'The "Organize my uploads into month- and year-based folders" checkbox above only decides whether to organize uploads. The granularity is controlled by the WP Genius Performance module, and the two settings do not override each other.', 'wp-genius' )
			);
		}

		// 2) 锁定提示
		if ( get_transient( self::NOTICE_LOCK ) ) {
			delete_transient( self::NOTICE_LOCK );
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'Upload directory sharding is locked and cannot be disabled from the settings page. To roll back: deactivate the Performance module, or edit w2p_settings directly.', 'wp-genius' )
			);
		}

		// 3) 插件曾停用提醒
		if ( get_transient( self::NOTICE_DEACTIVATE ) ) {
			delete_transient( self::NOTICE_DEACTIVATE );
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'WP Genius was deactivated while upload directory sharding was still enabled. Please make sure the Performance module is enabled again, otherwise new uploads will fall back to year/month folders.', 'wp-genius' )
			);
		}
	}
}
