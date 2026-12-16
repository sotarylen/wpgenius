<?php
/**
 * Album Importer — Scanner & Importer
 *
 * 扫描挂载目录下的图集子目录、建 albums 文章、把图片写入媒体库。
 *
 * 设计要点：
 *  - 目录粒度严格按用户原话「选中的目录的直接子目录 = 一套图集」，不做层级推断；
 *  - 图片从只读挂载点**拷进** uploads 后再入库，挂载点绝不写回；
 *  - 入库走标准 WP 流程（wp_generate_attachment_metadata）：站上 92% 附件带缩略图，
 *    且 advanced-media-offloader 的自动卸载只挂在这个 filter 上，跳过它图片永远不会被卸载；
 *  - 不自写任何 Minio/offload 逻辑——交给既有基础设施（卸载后正文 URL 会自动变成 /wp-media/ 桶地址）。
 *
 * ponytail: 未做落库式断点续传（任务状态不落 option、无恢复 UI）。
 *   幂等靠 META_SRC_KEY（整篇）+ menu_order（单张）兜底，中断后重跑安全。
 *   若将来单套体量普遍破万或需要跨会话续传，再补任务队列。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_Album_Importer
 */
class W2P_Album_Importer {

	/**
	 * 浏览起点，同时也是路径允许边界 —— 等于 php 容器里的只读挂载点。
	 *
	 * 刻意硬编码而非做成设置项：它必须与 docker-compose.yml 的挂载路径完全一致，
	 * 做成可配置就等于多出一个能配错的安全边界。换挂载点时改这一行 + compose 一行。
	 */
	const BROWSE_ROOT = '/mnt/pictures';

	const META_SRC_KEY = '_w2p_album_src_key';
	const META_STATE   = '_w2p_album_import_state';

	/** 记录源目录原始路径（用于日志与「导入后已被移动」的溯源）。 */
	const META_SRC_DIR = '_w2p_album_src_dir';

	/** 导入完成后源目录被移动到的新位置（未移动则不写）。 */
	const META_SRC_MOVED = '_w2p_album_src_dir_moved';

	/**
	 * 单批导入的进度游标（下次该从第几张开始）。
	 *
	 * **当前没有任何代码读它** —— 续跑实际靠「重扫源目录 + 源图幂等复用」实现（重跑代价极低）。
	 * 保留它纯粹是诊断面包屑：中断后想直观看某篇跑到第几张，查这个 meta 就行。
	 */
	const META_OFFSET = '_w2p_album_import_offset';

	/**
	 * 单张图的幂等键：源图**绝对路径**。
	 *
	 * 刻意用源路径而不是目标文件名。历史教训：目标名曾经过 `wp_unique_filename()`（读磁盘现状），
	 * 重跑时上一轮的文件还在 → 返回 `xxx-1.webp`，键就变了、查不中，于是重复入库。
	 * 源路径与磁盘状态无关，重跑必然命中 —— 与目标名怎么生成彻底解耦。
	 */
	const META_SRC_FILE = '_w2p_album_src_file';

	/**
	 * 单批处理的图片数（前端循环调用直到 done）。
	 *
	 * 为什么取 25 而不是更小：**单张的固有开销才是大头**（生成缩略图 + 逐张上传 MinIO），
	 * 而每个 Ajax 请求还要白付一次 WordPress 引导 + 插件加载 —— 实测 0.63~1.24s，与批次大小无关。
	 * 批次越小，这笔固定开销被摊到每张图上就越贵：
	 *
	 *   批次  5 → 每张多摊 ~0.14s（引导 0.7s ÷ 5）
	 *   批次 25 → 每张多摊 ~0.03s（引导 0.7s ÷ 25）
	 *
	 * ⚠️ 这笔账是「少白付引导」，**不等于实测更快**。2026-10-10 换序各跑一轮（25 先、5 后，
	 * 避开冷启动）：523ms/张 对 496ms/张 —— 差异落在噪声里，量不到收益。取 25 的正当理由是
	 * 「白付的引导更少、且重试幂等所以没有代价」，不是「量到了提速」；真收益要等卷变快、
	 * 单张降到几十毫秒才显出来（那时批次 5 会白扔约 30% 在引导上）。
	 *
	 * 取 25 而非更大：单批约 25s，离 FPM 的 request_terminate_timeout(600s) 还有 20 倍余量；
	 * 25→50 每张只再省 ~0.02s，换来进度条反馈变钝、单次超时要重跑的窗口更大 —— 不划算。
	 *
	 * 重试安全：客户端超时后重发同一个 offset 是幂等的 —— 幂等键是**源图路径**
	 * （find_attachment_by_source），已入库的直接复用，不会重复入库、也不会往正文追加重复 <img>。
	 *
	 * 内存不受批次影响：图片是**一张一张串行**处理的，峰值取决于单张而不是累计张数；
	 * 另有一道 min(100, ...) 的硬上限在 import_image_batch() 里。
	 *
	 * ⚠️ 并发：前端 CONCURRENCY 已于 2026-10-13 由 1 调到 2，理由是原来那条禁令的三个前提
	 * （FPM 池 6、卷 98% 满、MinIO scanner 250%）全部消失，详见 album-importer.js 同名常量。
	 * 此处曾记过「并发 2 会让几个请求撞同一个目标文件名」—— 那是因为目标名不含图集维度、
	 * 而 `wp_unique_filename()` 读磁盘现状。目标名现已带图集ID（见 import_one_image），
	 * 跨图集构造性唯一，该雷区已消除。
	 */
	const DEFAULT_BATCH = 25;

	/** 单套图片数超过此值时在列表里告警（不阻断）。 */
	const MAX_IMAGES_WARN = 8000;

	/** 一次收集图片的硬上限。触顶说明用户选错了层级（把整个图库当一个套），必须拒绝而不是慢慢跑。 */
	const MAX_COLLECT = 20000;

	/** 允许入库的图片扩展名。 */
	const IMAGE_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );

	/**
	 * 已完整导入的源目录会被移动到同级这个子目录下。
	 *
	 * 浏览 / 扫描 / 层级判定一律跳过它——否则移动过的整套图会作为新候选重新冒出来。
	 * 这是一个**目录名**（数据标识），不是界面文案；界面提示用英文 + sprintf 拼它。
	 */
	const DONE_DIR_NAME = '_已导入';

	/**
	 * 浏览起点 / 允许边界。
	 *
	 * @return string
	 */
	public static function get_browse_root() {
		return self::BROWSE_ROOT;
	}

	/**
	 * 挂载点状态自检（只读，供界面与 Ajax 报错使用）。
	 *
	 * 刻意不放进 check_requirements：挂载是运行期环境状态，不是模块语义依赖。
	 * 放进 check_requirements 会导致挂载偶发不可读时整个模块被 loader 跳过、用户进不了设置页自救。
	 *
	 * @return array{readable:bool,root:string,error:string,samples:array}
	 */
	public static function get_mount_status() {
		$root = self::get_browse_root();

		if ( '' === $root || ! is_dir( $root ) ) {
			return array(
				'readable' => false,
				'root'     => $root,
				'error'    => __( 'Directory does not exist.', 'wp-genius' ),
				'samples'  => array(),
			);
		}

		if ( ! is_readable( $root ) ) {
			return array(
				'readable' => false,
				'root'     => $root,
				'error'    => __( 'Directory is not readable. Check the read-only mount in docker-compose.yml.', 'wp-genius' ),
				'samples'  => array(),
			);
		}

		$entries = self::list_subdirs( $root );
		$samples = array();
		foreach ( array_slice( $entries, 0, 5 ) as $entry ) {
			$samples[] = wp_basename( $entry );
		}

		return array(
			'readable' => true,
			'root'     => $root,
			'error'    => '',
			'samples'  => $samples,
		);
	}

	/**
	 * 挂载自检卡片（直接输出 HTML）。
	 *
	 * 渲染位置是设置页的 **Environment Check 面板**（由 class-admin-settings.php 调用），
	 * 不再属于 Album Importer 自己的 tab —— 用户要求把它收纳进环境检测面板。
	 *
	 * 由此带来两个和原来不同的地方，改之前先想清楚：
	 *  ① 卡片**不带** `#w2p-album-importer` 前缀（它已经不在那个容器里了），
	 *     样式靠 `.w2p-album-mount-*` 自身的插件级命名空间兜住，见 assets/css/admin.css；
	 *  ② 标题从 `Mount Check` 改成 `Album Importer Mount` —— 面板里并排有三四张卡，
	 *     单说 "Mount Check" 看不出是哪个模组的。
	 *
	 * 卡片外壳复用 core.css 的 `.w2p-env-card`，与同面板其它卡片视觉一致。
	 * 另外补上 5 条子目录样本：卡片一旦离开目录浏览器，光看一个路径没法判断挂载里到底有没有内容。
	 *
	 * ponytail: 不留 `$mount` 入参 —— 唯一调用方（class-admin-settings.php）从不传，
	 * 属于「为永不变化的值留配置」。哪天真有第二个调用方要复用取好的状态，再加回去不迟。
	 */
	public static function render_mount_card() {
		$mount = self::get_mount_status();
		?>
		<div class="w2p-env-card w2p-album-mount-card">
			<div class="w2p-env-card-header">
				<h4 class="w2p-env-card-title">
					<i class="fa-solid fa-plug-circle-check"></i>
					<?php esc_html_e( 'Album Importer Mount', 'wp-genius' ); ?>
				</h4>
				<span class="w2p-env-status <?php echo $mount['readable'] ? 'w2p-env-status--ok' : 'w2p-env-status--fail'; ?>">
					<i class="fa-solid <?php echo $mount['readable'] ? 'fa-check' : 'fa-xmark'; ?>"></i>
					<?php echo $mount['readable'] ? esc_html__( 'Readable', 'wp-genius' ) : esc_html__( 'Not Readable', 'wp-genius' ); ?>
				</span>
			</div>

			<p class="w2p-album-mount-path">
				<code><?php echo esc_html( $mount['root'] ); ?></code>
			</p>

			<?php if ( ! $mount['readable'] ) : ?>
				<p class="w2p-album-mount-error">
					<i class="fa-solid fa-triangle-exclamation"></i>
					<?php echo esc_html( $mount['error'] ); ?>
				</p>
				<p class="w2p-album-mount-hint">
					<?php esc_html_e( 'Declare the read-only mount on the php service in docker-compose.yml, then recreate the php container.', 'wp-genius' ); ?>
				</p>
			<?php else : ?>
				<p class="w2p-album-mount-hint">
					<?php esc_html_e( 'Everything below this path is browsable. Nothing is ever written back to the source.', 'wp-genius' ); ?>
				</p>
				<?php if ( ! empty( $mount['samples'] ) ) : ?>
					<p class="w2p-album-mount-samples">
						<?php foreach ( $mount['samples'] as $sample ) : ?>
							<span class="w2p-badge"><?php echo esc_html( $sample ); ?></span>
						<?php endforeach; ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * 扫描用户选中的目录，返回待导入候选列表。
	 *
	 * 层级自动判断（用户明确要求「选哪一层就按哪一层」）：
	 *  - 该目录的直接子目录里有 ≥2 个「看着像图集」（名字含日期或编号）→ 当作集合，每个子目录 = 一套；
	 *  - 否则 → 该目录自身就是一套。
	 *
	 * @param string $path 选中目录的绝对路径。
	 * @return array|WP_Error
	 */
	public static function scan( $path ) {
		$path = self::sanitize_abs_path( $path );

		if ( '' === $path || ! is_dir( $path ) ) {
			return new WP_Error( 'w2p_album_path_missing', __( 'The selected directory does not exist.', 'wp-genius' ) );
		}

		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'w2p_album_path_unreadable', __( 'The selected directory is not readable. Check the read-only mount in docker-compose.yml.', 'wp-genius' ) );
		}

		$scope = self::resolve_scope( $path );
		$rows  = array();

		foreach ( $scope['targets'] as $dir ) {
			$rows[] = self::build_candidate( $dir, $path );
		}

		return $rows;
	}

	/**
	 * 判断选中目录是「集合」还是「单套」。
	 *
	 * 判据：直接子目录里只要有**任意一个**名字带日期或编号，就认为这个目录在装图集（= 集合）。
	 *
	 * 为什么阈值取 1 而不是 2：真图集目录的子目录是 `webp/`、`p/`、`已分组/` 这类图片层，
	 * 名字里**不含**日期编号，所以 set_like 为 0 —— 不会误判。
	 * 而实测 `/mnt/pictures/albums`（装着 5 个单套）只有 1 个命中（`【微密圈】No.034...`），
	 * 取 2 就会把它当成「单套」，扫出一条上万图的怪物行。
	 *
	 * @param string $path 选中目录。
	 * @return array{mode:string,targets:array,set_like_subdirs:int,subdir_count:int}
	 */
	public static function resolve_scope( $path ) {
		$subdirs  = self::list_subdirs( $path );
		$set_like = 0;

		foreach ( $subdirs as $sub ) {
			$parsed = W2P_Album_Name_Parser::parse( wp_basename( $sub ) );
			if ( '' !== $parsed['date'] || '' !== $parsed['number'] ) {
				++$set_like;
			}
		}

		$is_collection = ( $set_like >= 1 );

		return array(
			'mode'             => $is_collection ? 'collection' : 'single',
			'targets'          => $is_collection ? $subdirs : array( $path ),
			'set_like_subdirs' => $set_like,
			'subdir_count'     => count( $subdirs ),
		);
	}

	/**
	 * 浏览：列出一层子目录，供界面逐级下钻。
	 *
	 * @param string $path 当前目录；空串表示回到浏览起点。
	 * @return array|WP_Error
	 */
	public static function browse( $path ) {
		$root = self::get_browse_root();

		if ( '' === trim( (string) $path ) ) {
			$path = $root;
		}

		$path = self::sanitize_abs_path( $path );

		if ( '' === $path || ! is_dir( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'w2p_album_browse_unreadable', __( 'Directory is not readable.', 'wp-genius' ) );
		}

		if ( ! self::is_within( $path, $root ) ) {
			return new WP_Error( 'w2p_album_browse_outside', __( 'Directory is outside the allowed browse root.', 'wp-genius' ) );
		}

		// 归档目录不给浏览：那里全是已导入的套图，再扫一遍只会生成一批重复专辑。
		if ( self::DONE_DIR_NAME === wp_basename( $path ) ) {
			return new WP_Error( 'w2p_album_browse_archived', __( 'This folder holds sets that were already imported.', 'wp-genius' ) );
		}

		$subdirs = array();
		foreach ( self::list_subdirs( $path ) as $sub ) {
			$subdirs[] = array(
				'name' => wp_basename( $sub ),
				'path' => $sub,
			);
		}

		// 上一级：只有仍落在边界内才给，否则留空（界面据此禁用按钮）。
		$parent    = '';
		$candidate = dirname( $path );
		if ( $candidate !== $path && self::is_within( $candidate, $root ) ) {
			$parent = $candidate;
		}

		return array(
			'path'    => $path,
			'parent'  => $parent,
			'root'    => $root,
			'at_root' => ( rtrim( $path, '/' ) === rtrim( $root, '/' ) ),
			'subdirs' => $subdirs,
		);
	}

	/**
	 * 组装单个候选图集的信息（解析名 + 数图 + 查重 + 词条匹配）。
	 *
	 * @param string $dir  候选目录绝对路径。
	 * @param string $root 扫描根。
	 * @return array
	 */
	public static function build_candidate( $dir, $root ) {
		$dirname = wp_basename( $dir );
		$parsed  = W2P_Album_Name_Parser::parse( $dirname );

		$images      = self::collect_images( $dir );
		$image_count = count( $images );

		// 触顶说明选错了层级（把整个图库当一套），直接判为不可默认导入。
		$too_large = ( $image_count >= self::MAX_COLLECT );

		// 层级自检：判断这个候选是「图集」还是「图集集合」、或层级含糊。
		// 层级已由 resolve_scope() 自动判定，这里只兜「一个目录里混着多个图片层」这种含糊情况。
		$structure = self::inspect_structure( $dir );

		// 工作室：photostudio 词条两级匹配。
		$studio_term = self::resolve_term( $parsed['studio'], 'photostudio' );

		// 模特：先拿 humans 既有词条库把 token 过一遍。
		$models_matched   = array();
		$models_unmatched = array();
		foreach ( $parsed['tokens'] as $token ) {
			$term = self::resolve_term( $token, 'humans' );
			if ( $term['id'] ) {
				$models_matched[] = $term['name'];
			} else {
				$models_unmatched[] = $token;
			}
		}
		$models_matched   = array_values( array_unique( $models_matched ) );
		$models_unmatched = array_values( array_unique( $models_unmatched ) );

		// 三种落法（实测 + 审查定的）：
		//  · 命中既有词条 → 直接关联；
		//  · **有命中**时，其余 token 判为「描述」——不建（描述碎片灌进 4332 条词条库是灾难）；
		//  · **一个都没命中**、且只剩一个 token、且它像人名 → 那是没入过库的新模特，默认新建。
		//    实测用户真实数据里 `Kely香香` / `Amrita贞贞` / `Yuky伊珍` 全属这一种，他明确要求建出来。
		$models_new  = array();
		$models_desc = array();

		if ( ! empty( $models_matched ) ) {
			$models_desc = $models_unmatched;
		} elseif ( 1 === count( $models_unmatched ) && self::looks_like_a_name( $models_unmatched[0] ) ) {
			$models_new = $models_unmatched;
		} else {
			$models_desc = $models_unmatched;
		}

		$rel_path = ltrim( substr( $dir, strlen( rtrim( $root, '/' ) ) ), '/' );
		$src_key  = md5( $dir );
		$existing = self::find_existing_album( $src_key );

		$warnings = $parsed['warnings'];
		if ( 0 === $image_count ) {
			$warnings[] = __( 'No image files found in this directory.', 'wp-genius' );
		}
		if ( $too_large ) {
			$warnings[] = sprintf(
				/* translators: %d: image cap. */
				__( 'More than %d images found; this directory is too broad to be one photo set. Select a deeper directory.', 'wp-genius' ),
				self::MAX_COLLECT
			);
		} elseif ( $image_count > self::MAX_IMAGES_WARN ) {
			$warnings[] = __( 'Unusually large set; import may take a long time.', 'wp-genius' );
		}
		if ( $structure['suspected_collection'] ) {
			$warnings[] = sprintf(
				/* translators: %d: number of subdirectories that look like photo sets. */
				__( 'Contains %d subdirectories that look like photo sets; this directory is probably one level too high.', 'wp-genius' ),
				$structure['set_like_subdirs']
			);
		}
		if ( $structure['ambiguous_layers'] ) {
			$warnings[] = sprintf(
				/* translators: %d: number of image-layer subdirectories. */
				__( 'Contains %d image-layer subdirectories; images from all of them would be merged.', 'wp-genius' ),
				$structure['layer_dirs']
			);
		}

		return array(
			'dirname'              => $dirname,
			'rel_path'             => $rel_path,
			'abs_path'             => $dir,
			'title'                => $parsed['title'],
			'studio'               => $parsed['studio'],
			'studio_term'          => $studio_term,
			'date'                 => $parsed['date'],
			'date_display'         => self::format_date_display( $parsed['date'] ),
			// 日期 / 编号缺失都只做界面提示，**不进 warnings**：warnings 会让前端把整行判成「需复核」
			// 并禁用勾选框。真正的「无排序依据」是两者**同时**缺失（2026-10-21 定）——那种才该拦。
			'date_missing'         => ! empty( $parsed['date_missing'] ),
			'number_missing'       => ! empty( $parsed['number_missing'] ),
			'no_sort_key'          => ! empty( $parsed['date_missing'] ) && ! empty( $parsed['number_missing'] ),
			'number'               => $parsed['number'],
			'serial'               => $parsed['serial'],
			'models'               => $models_matched,
			'models_new'           => $models_new,
			'models_desc'          => $models_desc,
			'remainder'            => $parsed['remainder'],
			'image_count'          => $image_count,
			'structural'           => $parsed['structural'],
			'too_large'            => $too_large,
			'suspected_collection' => $structure['suspected_collection'],
			'ambiguous_layers'     => $structure['ambiguous_layers'],
			'set_like_subdirs'     => $structure['set_like_subdirs'],
			'existing_id'          => $existing,
			'existing_state'       => $existing ? (string) get_post_meta( $existing, self::META_STATE, true ) : '',
			'existing_url'         => $existing ? get_edit_post_link( $existing, 'raw' ) : '',
			'warnings'             => $warnings,
		);
	}

	/**
	 * 结构自检：一眼判断候选目录是图集、图集集合，还是层级含糊。
	 *
	 * @param string $dir 候选目录。
	 * @return array{suspected_collection:bool,ambiguous_layers:bool,set_like_subdirs:int,layer_dirs:int}
	 */
	public static function inspect_structure( $dir ) {
		$subdirs    = self::list_subdirs( $dir );
		$set_like   = 0;
		$layer_dirs = 0;

		foreach ( $subdirs as $sub ) {
			$sub_name = wp_basename( $sub );

			// 名字里带日期或编号 → 看着像一套图集。
			$parsed = W2P_Album_Name_Parser::parse( $sub_name );
			if ( '' !== $parsed['date'] || '' !== $parsed['number'] ) {
				++$set_like;
			}

			// 名字是 webp / p / 原图 / 已分组 这类图片层。
			if ( W2P_Album_Name_Parser::is_structural_name( $sub_name ) ) {
				++$layer_dirs;
			}
		}

		return array(
			// ≥2 个像图集的子目录 → 这是集合层，扫描根指错了。
			'suspected_collection' => ( $set_like >= 2 ),
			// ≥2 个图片层目录（如 {webp, 已分组}）→ 收图时会混在一起，需人工定夺。
			'ambiguous_layers'     => ( $layer_dirs >= 2 ),
			'set_like_subdirs'     => $set_like,
			'layer_dirs'           => $layer_dirs,
		);
	}

	/**
	 * 递归收集目录下的图片，按自然序（-1, -2, … -10）返回绝对路径。
	 *
	 * 安全：跳过符号链接（防止逃出只读挂载根）、跳过隐藏文件与 .DS_Store、
	 * 每个命中文件做 realpath 前缀校验。
	 *
	 * @param string $dir 目录绝对路径。
	 * @param int    $max 收集上限（防止异常目录吃满内存）。
	 * @return array
	 */
	public static function collect_images( $dir, $max = self::MAX_COLLECT ) {
		$dir = self::sanitize_abs_path( $dir );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}

		$base = realpath( $dir );
		if ( false === $base ) {
			return array();
		}
		$base_prefix = rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;

		$found = array();
		$queue = array( $base );

		while ( ! empty( $queue ) ) {
			$current = array_shift( $queue );

			$handle = @opendir( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 权限不足时静默跳过更合适。
			if ( false === $handle ) {
				continue;
			}

			$subdirs = array();
			while ( false !== ( $entry = readdir( $handle ) ) ) {
				if ( '.' === $entry || '..' === $entry || '.DS_Store' === $entry ) {
					continue;
				}
				if ( '.' === $entry[0] ) {
					continue;
				}

				$path = $current . DIRECTORY_SEPARATOR . $entry;

				// 符号链接一律跳过——挂载点内的软链可能指向挂载之外。
				if ( is_link( $path ) ) {
					continue;
				}

				if ( is_dir( $path ) ) {
					$subdirs[] = $path;
					continue;
				}

				if ( ! is_file( $path ) ) {
					continue;
				}

				$ext = strtolower( (string) pathinfo( $entry, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, self::IMAGE_EXT, true ) ) {
					continue;
				}

				$real = realpath( $path );
				if ( false === $real || strpos( $real, $base_prefix ) !== 0 ) {
					continue;
				}

				$found[] = $real;

				if ( count( $found ) >= $max ) {
					break 2;
				}
			}
			closedir( $handle );

			// 自然序入队，保证遍历顺序稳定。
			if ( ! empty( $subdirs ) ) {
				usort( $subdirs, array( __CLASS__, 'natural_compare' ) );
				$queue = array_merge( $subdirs, $queue );
			}
		}

		usort( $found, array( __CLASS__, 'natural_compare' ) );

		return $found;
	}

	/**
	 * 把 cover 文件顶到图片列表最前（没有则原样返回）。
	 *
	 * 只认文件名恰为 `cover` 的（忽略大小写与扩展名），不认 `cover_xxx` / `xxx_cover` 之类 ——
	 * 那类名字在套图里通常只是普通图片的变体，误当封面会把真正的第一张挤掉。
	 *
	 * 多个 cover 时保持原有相对顺序（`usort` 之后已是自然序），不额外排。
	 *
	 * @param array $images collect_images() 的返回（绝对路径数组）。
	 * @return array
	 */
	private static function prioritize_cover( $images ) {
		if ( ! is_array( $images ) || count( $images ) < 2 ) {
			return $images;
		}

		$covers = array();
		$rest   = array();

		foreach ( $images as $path ) {
			$filename = (string) pathinfo( (string) $path, PATHINFO_FILENAME );

			if ( 'cover' === strtolower( $filename ) ) {
				$covers[] = $path;
			} else {
				$rest[] = $path;
			}
		}

		return empty( $covers ) ? $images : array_merge( $covers, $rest );
	}

	/**
	 * 自然序比较：让 "-2" 排在 "-10" 前面。
	 *
	 * @param string $a 路径 A。
	 * @param string $b 路径 B。
	 * @return int
	 */
	public static function natural_compare( $a, $b ) {
		return strnatcasecmp( (string) $a, (string) $b );
	}

	/**
	 * 词条匹配（三级，严禁自动建）。
	 *
	 * ① 精确 name；
	 * ② sanitize_title() 后的 slug（WP 内置归一化，不自写归一化器）；
	 * ③ 归一化后双向前缀匹配，且**必须唯一命中**才采纳。
	 *
	 * 第③级是刚需而非镀金：实测目录名里的 `XIUREN秀人网` 对不上既有词条 `XiuRen 秀人`，
	 * 只做前两级会导致「工作室」字段 100% 落空。唯一性校验是它的安全阀——
	 * 命中 0 个或多个一律留空，交人工确认，绝不猜。
	 *
	 * 都不中即返回空 id，由上层标「待人工确认」。
	 *
	 * @param string $name     名称。
	 * @param string $taxonomy 分类法。
	 * @return array{id:int,name:string,taxonomy:string}
	 */
	public static function resolve_term( $name, $taxonomy ) {
		$name = trim( (string) $name );
		$miss = array(
			'id'       => 0,
			'name'     => $name,
			'taxonomy' => $taxonomy,
		);

		if ( '' === $name ) {
			return $miss;
		}

		$term = get_term_by( 'name', $name, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			// 仅对纯 ASCII 名做 slug 回退：sanitize_title() 会把中文整个削掉，
			// 留下退化 slug（"100套" → "100"）从而撞上不相干的词条。
			// 中文名靠精确匹配即可（实测"陆萱萱"就是精确命中的）。
			if ( ! preg_match( '/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $name ) ) {
				$slug = sanitize_title( $name );
				if ( '' !== $slug ) {
					$term = get_term_by( 'slug', $slug, $taxonomy );
				}
			}
		}

		if ( $term && ! is_wp_error( $term ) ) {
			return array(
				'id'       => (int) $term->term_id,
				'name'     => (string) $term->name,
				'taxonomy' => $taxonomy,
			);
		}

		return self::fuzzy_resolve_term( $name, $taxonomy, $miss );
	}

	/**
	 * 第三级匹配：归一化后双向前缀，唯一命中才采纳。
	 *
	 * @param string $name     原始名称。
	 * @param string $taxonomy 分类法。
	 * @param array  $miss     未命中时的返回值。
	 * @return array
	 */
	private static function fuzzy_resolve_term( $name, $taxonomy, $miss ) {
		$needle = self::normalize_for_match( $name );

		// 太短的串（如 "p"、"webp"）做前缀匹配必然误伤，直接放弃。
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $needle ) < 4 : strlen( $needle ) < 4 ) {
			return $miss;
		}

		$hits = array();
		foreach ( self::get_term_index( $taxonomy ) as $item ) {
			$key = $item['norm'];
			if ( '' === $key ) {
				continue;
			}

			// 词条侧也要有最小长度。否则很长的 token 会和 2~3 字符的短词条相撞
			// （实测词条库里存在 AI / MM / EVE / SSE / Nao 这类短名，如 aiko 会被判成 AI）。
			if ( function_exists( 'mb_strlen' ) ? mb_strlen( $key ) < 4 : strlen( $key ) < 4 ) {
				continue;
			}

			if ( 0 === strpos( $key, $needle ) || 0 === strpos( $needle, $key ) ) {
				$hits[ $item['id'] ] = $item;
			}
		}

		// 唯一命中才算数；0 个或多个都交人工。
		if ( 1 !== count( $hits ) ) {
			return $miss;
		}

		$hit = reset( $hits );

		return array(
			'id'       => (int) $hit['id'],
			'name'     => (string) $hit['name'],
			'taxonomy' => $taxonomy,
		);
	}

	/**
	 * 按分类法构建「归一化名 → 词条」索引（请求内缓存，避免每个候选都全表扫）。
	 *
	 * @param string $taxonomy 分类法。
	 * @return array 形如 array( array( 'norm' => string, 'id' => int, 'name' => string ) )
	 */
	private static function get_term_index( $taxonomy ) {
		static $cache = array();

		if ( isset( $cache[ $taxonomy ] ) ) {
			return $cache[ $taxonomy ];
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'all',
			)
		);

		$index = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$index[] = array(
					'norm' => self::normalize_for_match( $term->name ),
					'id'   => (int) $term->term_id,
					'name' => (string) $term->name,
				);
			}
		}

		$cache[ $taxonomy ] = $index;

		return $index;
	}

	/**
	 * 匹配用归一化：转小写、去掉一切非字母数字与中日韩字符（空格、标点、下划线、& 等全清）。
	 *
	 * 例：`XIUREN秀人网` → `xiuren秀人网`；`XiuRen 秀人` → `xiuren秀人`（前者以前者为前缀）。
	 *
	 * @param string $s 输入。
	 * @return string
	 */
	private static function normalize_for_match( $s ) {
		$s = strtolower( trim( (string) $s ) );
		$s = preg_replace( '/[^a-z0-9\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]+/u', '', $s );

		return (string) $s;
	}

	/**
	 * 按名称取词条；不存在则新建。
	 *
	 * 只用于**用户在界面上明确确认过**的值（工作室下拉选中、或点＋确认要新建的模特标签）——
	 * 「能命中就使用，不能命中就新建」是用户明确要求的规则，但前提是「人点过」。
	 * 未经确认的自动候选一律不要走这里，否则会批量污染 55 / 4332 条词条库。
	 *
	 * @param string $name     名称。
	 * @param string $taxonomy 分类法。
	 * @return int 词条 ID；空名或失败返回 0。
	 */
	public static function resolve_or_create_term( $name, $taxonomy ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return 0;
		}

		// 先幂等匹配，命中就不再新建。
		$term = self::resolve_term( $name, $taxonomy );
		if ( $term['id'] ) {
			return (int) $term['id'];
		}

		// 长度守卫：太长的多半是误切的描述碎片；单字符的也不是正经名字
		// （实测 humans 词条库已被 `1` 这类脏名污染过，别再往里加）。
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
		if ( $length < 2 || $length > 60 ) {
			return 0;
		}

		// 不传 slug，交给 WP 自己由 name 生成（中文名手造 slug 反而容易撞车）。
		$created = wp_insert_term( $name, $taxonomy );

		if ( is_wp_error( $created ) ) {
			// 同名（term_exists）或 slug 冲突：再按 name/slug 捞一次，捞到就复用。
			$existing = get_term_by( 'name', $name, $taxonomy );
			if ( ! $existing || is_wp_error( $existing ) ) {
				$existing = get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
			}
			return ( $existing && ! is_wp_error( $existing ) ) ? (int) $existing->term_id : 0;
		}

		return isset( $created['term_id'] ) ? (int) $created['term_id'] : 0;
	}

	/**
	 * 归一化日期输入为 `Ymd`（ACF date_picker 的底库格式）。
	 *
	 * 实测：带点的 `2019.12.20` 直接交给 update_field() 会让 ACF 解析失败、回读变成**当天日期**；
	 * 底库必须是无点 `Ymd`（站上既有 8473 篇也都是这个形态）。
	 * 界面上显示/输入用 `yyyy.mm.dd`，提交后由这里统一收敛——归一化只放在服务端，前端只做美化显示。
	 *
	 * @param string $raw 原始输入（`2019.12.20` / `2019-12-20` / `20191220` 都接受）。
	 * @return string 合法返回 8 位 Ymd；非法返回空串（调用方据此跳过写入，绝不落脏值）。
	 */
	public static function normalize_date( $raw ) {
		$digits = preg_replace( '/[^0-9]/', '', (string) $raw );

		if ( 8 !== strlen( $digits ) ) {
			return '';
		}

		$year  = (int) substr( $digits, 0, 4 );
		$month = (int) substr( $digits, 4, 2 );
		$day   = (int) substr( $digits, 6, 2 );

		// checkdate 会挡掉 2019.13.45 / 2020.02.30 / 0000.00.00 这类非法组合。
		if ( ! checkdate( $month, $day, $year ) ) {
			return '';
		}

		return $digits;
	}

	/**
	 * `Ymd` → `Y.m.d`（界面显示格式，与 ACF 字段的 display_format 一致）。
	 *
	 * @param string $ymd 8 位日期串。
	 * @return string
	 */
	public static function format_date_display( $ymd ) {
		$digits = preg_replace( '/[^0-9]/', '', (string) $ymd );

		if ( 8 !== strlen( $digits ) ) {
			return '';
		}

		return substr( $digits, 0, 4 ) . '.' . substr( $digits, 4, 2 ) . '.' . substr( $digits, 6, 2 );
	}

	/**
	 * 粗略判断一个 token 像不像模特名。
	 *
	 * 只用于「是否**默认**勾选新建」。判错了用户点一下标签就能撤销，所以刻意用最朴素的规则：
	 * 长度合理 + 不含明显的描述类词。命中率不求高，只挡最扎眼的那些。
	 *
	 * @param string $token 候选词。
	 * @return bool
	 */
	private static function looks_like_a_name( $token ) {
		$token = trim( (string) $token );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $token ) : strlen( $token );

		if ( $len < 2 || $len > 20 ) {
			return false;
		}

		$desc_words = array( '写真', '全集', '合集', '套图', '美图', '图片', '定妆', '美照', '预览', '无圣光', '模特', '泳装', '制服', '私拍' );
		foreach ( $desc_words as $word ) {
			if ( false !== mb_strpos( $token, $word ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 按源目录指纹查已导入的图集。
	 *
	 * @param string $src_key md5 指纹。
	 * @return int 已存在的 post ID，无则 0。
	 */
	public static function find_existing_album( $src_key ) {
		if ( '' === $src_key ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'        => 'albums',
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::META_SRC_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $src_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'suppress_filters' => false,
			)
		);

		return ! empty( $ids ) ? (int) $ids[0] : 0;
	}

	/**
	 * 建 albums 文章并写入元数据、词条、分类。
	 *
	 * @param array $payload 前端确认后的候选数据。
	 * @param int   $author_id 作者 ID。
	 * @return int|WP_Error post ID
	 */
	public static function create_album( $payload, $author_id = 0 ) {
		$src_dir = self::sanitize_abs_path( isset( $payload['abs_path'] ) ? $payload['abs_path'] : '' );

		if ( '' === $src_dir ) {
			return new WP_Error( 'w2p_album_src_invalid', __( 'Source directory is not valid.', 'wp-genius' ) );
		}

		$src_key = md5( $src_dir );

		// 原子互斥：直接 INSERT IGNORE 到 options 唯一键，带 60s 过期回收，进程被杀也能自愈。
		$lock       = 'w2p_album_lock_' . substr( $src_key, 0, 24 );
		$lock_token = self::acquire_option_lock( $lock, 60 );
		if ( false === $lock_token ) {
			return new WP_Error( 'w2p_album_locked', __( 'Another import of this directory is starting. Please retry in a moment.', 'wp-genius' ) );
		}

		try {
			return self::create_album_persist( $src_dir, $src_key, $payload, $author_id );
		} finally {
			self::release_option_lock( $lock, $lock_token );
		}
	}

	/**
	 * Atomic option lock (INSERT IGNORE + timestamp expiry + CAS delete).
	 *
	 * @param string $name  Option name.
	 * @param int    $ttl   Seconds before a stale lock may be reclaimed.
	 * @return string|false Lock token on success, false when held elsewhere.
	 */
	private static function acquire_option_lock( $name, $ttl ) {
		global $wpdb;

		$now      = time();
		$token    = $now . '|' . uniqid( '', true );
		$existing = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin lock row in core options table.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
		);
		if ( is_string( $existing ) ) {
			$parts = explode( '|', $existing, 2 );
			if ( (int) $parts[0] >= $now - $ttl ) {
				return false;
			}
			// Reclaim only if the exact stale value is still there.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See above.
			$deleted = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $existing )
			);
			if ( 1 !== (int) $deleted ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See above.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				$token
			)
		);
		if ( 1 !== (int) $inserted ) {
			return false;
		}
		wp_cache_delete( $name, 'options' );
		return $token;
	}

	/**
	 * Release an option lock only when the stored value is still our token.
	 *
	 * @param string $name  Option name.
	 * @param string $token Token returned by acquire_option_lock().
	 * @return void
	 */
	private static function release_option_lock( $name, $token ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin lock row in core options table.
		$deleted = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token )
		);
		if ( 1 === (int) $deleted ) {
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * create_album() 的临界区：查重、建文章、写元数据。
	 *
	 * @param string $src_dir   源目录绝对路径（已校验）。
	 * @param string $src_key   源目录指纹。
	 * @param array  $payload   前端确认后的候选数据。
	 * @param int    $author_id 作者 ID。
	 * @return int|WP_Error post ID
	 */
	private static function create_album_persist( $src_dir, $src_key, $payload, $author_id ) {
		$exist = self::find_existing_album( $src_key );
		if ( $exist ) {
			// 只有「已完成」才算重复；状态不是 done 说明上一次导入中断了，
			// 复用同一篇文章续跑剩余图片（import_image_batch 按 menu_order 跳过已入库的）。
			$state = (string) get_post_meta( $exist, self::META_STATE, true );

			if ( 'done' === $state ) {
				return new WP_Error(
					'w2p_album_duplicate',
					sprintf(
						/* translators: %d: existing album post ID. */
						__( 'This directory was already imported (album #%d).', 'wp-genius' ),
						$exist
					)
				);
			}

			// Resume needs the source folder to still exist; otherwise "resume" would silently
			// update metadata and report success while no remaining images can be imported.
			if ( ! is_dir( $src_dir ) ) {
				return new WP_Error(
					'w2p_album_src_missing',
					__( 'The source folder no longer exists; the interrupted import cannot be resumed.', 'wp-genius' )
				);
			}

			// 续跑：把界面上可能改过的标题/编号/日期/工作室/模特一并写回去。
			// 不写的话这条分支会「早退」，用户在列表里改的东西被静默丢弃。
			$title = isset( $payload['title'] ) ? sanitize_text_field( (string) $payload['title'] ) : '';
			if ( '' !== $title && $title !== get_the_title( $exist ) ) {
				$updated = wp_update_post(
					array(
						'ID'         => $exist,
						'post_title' => wp_slash( $title ),
					),
					true
				);
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				if ( ! $updated ) {
					return new WP_Error( 'w2p_album_update_failed', __( 'Failed to update the album title.', 'wp-genius' ) );
				}
			}

			self::apply_album_acf_fields( $exist, $payload );
			self::apply_album_terms( $exist, $payload );

			return $exist;
		}

		// 目录存在性校验放在查重**之后**：导入成功后源图会被移进 `_已导入/`，
		// 原路径自然不存在 —— 那种情况该回「已经导入过了」，而不是含糊的「目录无效」。
		if ( ! is_dir( $src_dir ) ) {
			return new WP_Error( 'w2p_album_src_invalid', __( 'Source directory is not valid.', 'wp-genius' ) );
		}

		$images = self::collect_images( $src_dir );
		if ( empty( $images ) ) {
			return new WP_Error( 'w2p_album_no_images', __( 'No image files found in this directory.', 'wp-genius' ) );
		}

		// 触顶说明选错层级，拒绝建文章，避免生成一篇几万图的怪物。
		if ( count( $images ) >= self::MAX_COLLECT ) {
			return new WP_Error(
				'w2p_album_too_large',
				sprintf(
					/* translators: %d: image cap. */
					__( 'More than %d images found; this directory is too broad to be one photo set. Select a deeper directory.', 'wp-genius' ),
					self::MAX_COLLECT
				)
			);
		}

		$title = isset( $payload['title'] ) ? sanitize_text_field( (string) $payload['title'] ) : '';
		if ( '' === $title ) {
			$title = sanitize_text_field( wp_basename( $src_dir ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'albums',
				'post_status' => 'publish',
				'post_title'  => wp_slash( $title ),
				'post_author' => $author_id ? (int) $author_id : get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$post_id = (int) $post_id;

		update_post_meta( $post_id, self::META_SRC_KEY, $src_key );
		update_post_meta( $post_id, self::META_STATE, 'importing' );
		// 记下原始源目录：收尾移动源图时用它兜底，也是「这条是从哪导进来的」的唯一线索。
		update_post_meta( $post_id, self::META_SRC_DIR, $src_dir );

		// ACF 字段 + 分类法关联（沿用站点既有的 ACF 存储形态：值 + _field_key）。
		self::apply_album_acf_fields( $post_id, $payload, count( $images ) );
		self::apply_album_terms( $post_id, $payload );

		return $post_id;
	}

	/**
	 * 写入图集的 ACF 字段（编号 / 发行日期 / 系列 / 数量）。
	 *
	 * 抽出来供「新建」与「中断续跑」两条路径共用。日期归一化只在服务端做：
	 * 界面给的是 `yyyy.mm.dd`，底库必须是无点 `Ymd`（带点写进去 ACF 会解析失败、回读变成当天）；
	 * 非法日期直接跳过，绝不落脏值。系列是文本字段，空值同样跳过。
	 *
	 * @param int      $post_id     图集 post ID。
	 * @param array    $payload     界面确认后的数据。
	 * @param int|null $image_count 图片数；传 null 表示不覆盖已有的 album-count。
	 */
	private static function apply_album_acf_fields( $post_id, $payload, $image_count = null ) {
		$number = isset( $payload['number'] ) ? preg_replace( '/[^0-9]/', '', (string) $payload['number'] ) : '';
		$date   = self::normalize_date( isset( $payload['date'] ) ? $payload['date'] : '' );
		$serial = isset( $payload['serial'] ) ? trim( (string) $payload['serial'] ) : '';

		if ( '' !== $number ) {
			update_field( 'album-numb', (int) $number, $post_id );
		}
		if ( '' !== $date ) {
			update_field( 'album-pub', $date, $post_id );
		}
		if ( '' !== $serial ) {
			update_field( 'album-serial', $serial, $post_id );
		}
		if ( null !== $image_count ) {
			update_field( 'album-count', (int) $image_count, $post_id );
		}
	}

	/**
	 * 写入图集的分类法关联（工作室 / 模特 / 默认分类）。
	 *
	 * 单独抽出来是为了让「中断续跑」那条分支也能把界面上改过的值写回去——
	 * 否则续跑会在写完文章前早退，用户在列表里改的工作室与模特被静默丢弃。
	 *
	 * @param int   $post_id 图集 post ID。
	 * @param array $payload 界面确认后的数据。
	 */
	private static function apply_album_terms( $post_id, $payload ) {
		// 工作室（photostudio）——用户在界面上确认过的值：命中即用，不中即新建。
		$studio_name = isset( $payload['studio'] ) ? (string) $payload['studio'] : '';
		if ( '' !== trim( $studio_name ) ) {
			$studio_id = self::resolve_or_create_term( $studio_name, 'photostudio' );
			if ( $studio_id ) {
				wp_set_object_terms( $post_id, array( $studio_id ), 'photostudio', false );
			}
		}

		// 模特（humans）——只处理界面上「留用」的标签：
		// 命中既有词条就关联；未命中的**只有用户点标签确认过才会新建**（前端只把这些名字放进 human_names）。
		// 未确认的自动候选根本不会出现在这里，所以不会批量污染 4332 条 humans 词条库。
		$human_ids = array();
		if ( ! empty( $payload['human_names'] ) && is_array( $payload['human_names'] ) ) {
			foreach ( $payload['human_names'] as $human_name ) {
				$human_id = self::resolve_or_create_term( $human_name, 'humans' );
				if ( $human_id ) {
					$human_ids[] = $human_id;
				}
			}
			$human_ids = array_values( array_unique( array_filter( $human_ids ) ) );
		}

		// 默认分类（用户决策：默认挂 Adult Albums）。
		$default_cat = get_term_by( 'slug', 'adult-albums', 'category' );
		if ( ! $default_cat || is_wp_error( $default_cat ) ) {
			$default_cat = get_term_by( 'name', 'Adult Albums', 'category' );
		}
		$cat_ids = ( $default_cat && ! is_wp_error( $default_cat ) ) ? array( (int) $default_cat->term_id ) : array();

		wp_set_object_terms( $post_id, $cat_ids, 'category', false );
		if ( ! empty( $human_ids ) ) {
			wp_set_object_terms( $post_id, $human_ids, 'humans', false );
		}
	}

	/**
	 * 单批图片入库 —— 走 WP 标准入库路径（每张：拷进 uploads → wp_insert_attachment → 生成元数据）。
	 *
	 * 三条设计约束：
	 *  ① 走标准路径而非 smart-aui：后者在 `add_to_media_library()` 里**刻意跳过**
	 *     `wp_generate_attachment_metadata()`，而 advmo 的自动卸载只挂在这个 filter 上 ——
	 *     跳过它就永远没有缩略图、也永远不会卸载到 MinIO，与站上 8473 篇既有图集的形态不符。
	 *  ② 幂等键 = `META_SRC_FILE`（源图绝对路径），**不是**目标文件名。历史上的目标名要过
	 *     `wp_unique_filename()`（读磁盘现状），重跑会返回 `xxx-1.webp`，按目标名查必然落空 → 重复入库。
	 *  ③ 正文用 `<img>` 去重兜底：客户端 retry / FPM 超时重发同一 offset 时，不再往正文追加重复标签。
	 *
	 * 有了 ②③，「重发同一批」最坏只是白跑一遍，绝不会产生重复 —— 这是前端敢于无脑重试的前提。
	 *
	 * @param int    $album_id 图集 post ID。
	 * @param string $src_dir  源目录。
	 * @param int    $offset   起始下标。
	 * @param int    $limit    本批张数。
	 * @return array|WP_Error
	 */
	public static function import_image_batch( $album_id, $src_dir, $offset, $limit ) {
		$album_id = (int) $album_id;
		if ( ! $album_id || 'albums' !== get_post_type( $album_id ) ) {
			return new WP_Error( 'w2p_album_invalid', __( 'Invalid album ID.', 'wp-genius' ) );
		}

		// One connection-scoped lock per album covers collect → import → sync → finalize.
		// Concurrent retries of the same batch serialize: the second request reuses the
		// attachments created by the first via META_SRC_FILE instead of inserting duplicates.
		$locked = self::acquire_album_body_lock( $album_id );
		if ( 1 !== $locked ) {
			return new WP_Error( 'w2p_album_content_busy', __( 'Another import operation for this album is running. Retry in a moment.', 'wp-genius' ) );
		}

		try {
			return self::import_image_batch_locked( $album_id, $src_dir, $offset, $limit );
		} finally {
			self::release_album_body_lock( $album_id );
		}
	}

	/**
	 * Locked batch implementation (caller holds the per-album lock).
	 *
	 * @param int    $album_id Album ID.
	 * @param string $src_dir  Source directory.
	 * @param int    $offset   Offset.
	 * @param int    $limit    Batch size.
	 * @return array|WP_Error
	 */
	private static function import_image_batch_locked( $album_id, $src_dir, $offset, $limit ) {
		$batch_started = microtime( true );
		$src_dir       = self::sanitize_abs_path( $src_dir );

		// 源目录没了（导完被移进 _已导入/、或用户手工删了）：没法再收图。
		if ( '' === $src_dir || ! is_dir( $src_dir ) ) {
			$existing = self::count_attachments( $album_id );
			$state    = (string) get_post_meta( $album_id, self::META_STATE, true );

			// Only an already-finished album may report success without the source folder.
			if ( $existing > 0 && 'done' === $state ) {
				return array(
					'album_id'    => $album_id,
					'total'       => $existing,
					'processed'   => 0,
					'next_offset' => $existing,
					'done'        => true,
					'failed'      => array(),
					'finalized'   => array(
						'incomplete'  => false,
						'attachments' => $existing,
						'cover_id'    => (int) get_post_thumbnail_id( $album_id ),
						'move'        => array(
							'moved'   => false,
							'path'    => '',
							'message' => '',
						),
					),
				);
			}

			return new WP_Error(
				'w2p_album_src_missing',
				__( 'The source folder is missing; the remaining images cannot be imported or verified. The album was left incomplete.', 'wp-genius' )
			);
		}

		$images = self::collect_images( $src_dir );
		$total  = count( $images );

		/*
		 * 封面优先：目录里有 cover.* 就把它排到最前。
		 *
		 * 为什么改排序而不是另写「设为封面」：封面在三处都取自「列表第一张」——
		 * finalize_album() 的正则取正文第一张、兜底取 menu_order 最小那张、
		 * 而 menu_order 就是列表下标。所以把 cover 顶到 [0] 一处即满足全部，
		 * 不需要新增 set_post_thumbnail 调用，也就不会与 SMART AUI 的
		 * auto_set_featured_image（挂在 save_post 上）抢着设封面。
		 *
		 * ⚠️ 必须**每一批都重排**，不能只在 offset === 0 时排。
		 * 曾经写成只在首批排，实测当场翻车：首批拿到 [cover,01,...]，
		 * 第二批起不重排、退回自然序 [01,02,...]，两种排序在同一批导入里交替，
		 * offset 语义错位 —— 02.jpg 被整张跳过，cover 反而被导两次
		 * （靠源路径幂等才没重复入库，但图片已经缺了）。
		 * prioritize_cover() 是确定函数（同输入同输出），每批重排结果一致，
		 * offset 因此保持稳定；这比「只在某一批排」安全得多。
		 */
		$images = self::prioritize_cover( $images );

		$offset = max( 0, (int) $offset );
		$limit  = max( 1, min( 100, (int) $limit ) );

		$slice  = array_slice( $images, $offset, $limit );
		$failed = array();

		// 每张图独立处理：拷源图到 uploads/YYYY/MM/ → wp_insert_attachment → wp_generate_attachment_metadata。
		// 后者会触发 wp_generate_attachment_metadata filter → advmo 自动卸载到 MinIO。
		// $i 是**篇内绝对序号**（array_slice 会重排键，所以用 $offset + $i），写进 menu_order —— 站点约定 0 起递增。
		foreach ( $slice as $i => $source_path ) {
			$result = self::import_one_image( $source_path, $album_id, $offset + (int) $i );

			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'file'    => wp_basename( $source_path ),
					'message' => $result->get_error_message(),
				);
			}
		}

		// Whole-album metadata gate: a previous batch may have created attachments whose
		// metadata generation failed; never let this batch move the source while any remain.
		$meta_missing = self::count_missing_metadata( $album_id );
		if ( is_wp_error( $meta_missing ) ) {
			return $meta_missing;
		}
		if ( $meta_missing > 0 ) {
			$failed[] = array(
				'file'    => '*',
				/* translators: %d: number of attachments lacking metadata. */
				'message' => sprintf( __( '%d attachment(s) are missing generated metadata; retry to regenerate them.', 'wp-genius' ), $meta_missing ),
			);
		}

		// 正文统一由附件反推（见 sync_content 注释）：幂等、去重、丢批自愈，都在这一个方法里。
		$sync = self::sync_content_locked( $album_id );
		if ( is_wp_error( $sync ) ) {
			return $sync;
		}

		$next   = $offset + count( $slice );
		$is_end = ( $next >= $total );

		update_post_meta( $album_id, self::META_OFFSET, $next );

		$finalized = null;

		if ( $is_end ) {
			/*
			 * ⚠️ 本批有失败项时**必须**传 `false` 跳过移动源目录。
			 *
			 * 曾经写成 `self::finalize_album( $album_id, $src_dir )` 无条件移动，
			 * 后果是：一套 100 张里失败 30 张 → 照样收尾、照样把源目录移进 `_已导入/`，
			 * 剩下 30 张永远补不回来（用户报「导入失败的文件夹也被移走，没法继续导入」）。
			 *
			 * 失败项不重试而是跳过：`import_one_image()` 以源路径为幂等键，
			 * 重试同一批会把已入库的图重新走一遍全部流程（拷盘+生成缩略图+上传 MinIO），
			 * 对确定性失败（源文件损坏、磁盘满）纯属浪费，而且前端 `nextBatch()`
			 * 只要 done=false 就无限续跑——不跳过就是死循环。
			 * 已入库的图靠幂等键本来就该在的都在，缺的那几张由用户手工补。
			 */
			$fin = self::finalize_album_locked( $album_id, empty( $failed ) ? $src_dir : false );
			if ( is_wp_error( $fin ) ) {
				// Finalization errors must NOT be presented as success by the UI.
				update_post_meta( $album_id, self::META_STATE, 'incomplete' );
				$finalized = array(
					'incomplete'      => true,
					'error'           => $fin->get_error_message(),
					'missing_content' => 0,
					'missing_files'   => 0,
					'attachments'     => 0,
					'cover_id'        => 0,
					'move'            => array(
						'moved'   => false,
						'path'    => '',
						'message' => $fin->get_error_message(),
					),
				);
			} else {
				$finalized = $fin;
			}
		}

		$elapsed_ms  = (int) round( ( microtime( true ) - $batch_started ) * 1000 );
		$batch_count = count( $slice );

		return array(
			'album_id'        => $album_id,
			'total'           => $total,
			'processed'       => count( $slice ) - count( $failed ),
			'next_offset'     => $next,
			'done'            => $is_end,
			'failed'          => $failed,
			'content_missing' => $sync['missing'],
			'finalized'       => is_array( $finalized ) ? $finalized : null,
			'timing'          => array(
				'elapsed_ms'   => $elapsed_ms,
				'per_image_ms' => $batch_count > 0 ? (int) round( $elapsed_ms / $batch_count ) : 0,
			),
		);
	}

	/**
	 * 按「父图集 + 源图绝对路径」查附件是否已入库 —— 单张图的幂等键。
	 *
	 * 为什么不用目标文件名：目标名历史上要过 `wp_unique_filename()`（读磁盘现状），
	 * 重跑时算出的名字可能变（会返回 `xxx-1.webp`），键变了、查不中 → 重复入库 + 正文重复 `<img>`。
	 * 源路径与磁盘状态无关，重跑必然命中。
	 *
	 * @param int    $album_id    图集 post ID。
	 * @param string $source_path 源图绝对路径。
	 * @return int 已存在则返回 attachment ID，否则 0。
	 */
	private static function find_attachment_by_source( $album_id, $source_path ) {
		global $wpdb;

		$album_id = (int) $album_id;
		if ( ! $album_id || '' === $source_path ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				 WHERE p.post_type = 'attachment'
				   AND p.post_parent = %d
				   AND pm.meta_key = %s
				   AND pm.meta_value = %s
				 LIMIT 1",
				$album_id,
				self::META_SRC_FILE,
				$source_path
			)
		);
	}

	/**
	 * 把一张源图拷进 uploads 并标准入库。
	 *
	 * 走 WP 标准入库路径（wp_insert_attachment + wp_generate_attachment_metadata）——
	 * advmo 的自动卸载**只**挂在这里，不走这条路径图片永远不会被卸载到 MinIO。
	 *
	 * ponytail: 目标名 = 源 stem + 图集ID + 日期，图集ID 即跨图集判别位 → 构造性唯一，
	 * 不再走 `wp_unique_filename()`（它读磁盘现状，慢且非原子）。
	 * ponytail: 重跑幂等靠 `find_attachment_by_source()` —— 键是**源路径**，与磁盘状态无关。
	 *
	 * @param string $source_path 源图绝对路径。
	 * @param int    $album_id    目标图集 post ID（attachment 的 post_parent）。
	 * @param int    $order       篇内序号，写进 menu_order（站点约定 0 起递增）。
	 * @return array{attachment_id:int,url:string,reused:bool}|WP_Error
	 */
	private static function import_one_image( $source_path, $album_id, $order = 0 ) {
		if ( ! is_readable( $source_path ) ) {
			return new WP_Error( 'w2p_album_unreadable', __( 'Source file not readable.', 'wp-genius' ) );
		}

		$album_id = (int) $album_id;

		// 幂等第 1 步，早于任何磁盘/DB 写入：同一篇图集下源路径唯一 → 已导入就直接复用。
		// 这是「客户端重发同一批」安全的根据 —— 最坏白跑一遍，不会重复入库。
		$existing_id = self::find_attachment_by_source( $album_id, $source_path );
		if ( $existing_id ) {
			// A reused attachment must already have complete metadata; otherwise retry
			// would keep "reusing" a record that can never get thumbnails/offload.
			$meta = wp_get_attachment_metadata( $existing_id );
			if ( empty( $meta ) || ! is_array( $meta ) || empty( $meta['file'] ) ) {
				$attached_file = get_attached_file( $existing_id );
				if ( ! $attached_file || ! file_exists( $attached_file ) ) {
					return new WP_Error(
						'w2p_album_reuse_no_file',
						__( 'Existing attachment has no generated metadata and its local file is missing; cannot reuse safely.', 'wp-genius' )
					);
				}
				$generated = wp_generate_attachment_metadata( $existing_id, $attached_file );
				if ( is_wp_error( $generated ) || ! is_array( $generated ) || empty( $generated['file'] ) ) {
					return new WP_Error(
						'w2p_album_reuse_meta_failed',
						__( 'Failed to regenerate metadata for an existing attachment.', 'wp-genius' )
					);
				}
				wp_update_attachment_metadata( $existing_id, $generated );
				$verified = wp_get_attachment_metadata( $existing_id );
				if ( empty( $verified ) || ! is_array( $verified ) || empty( $verified['file'] ) ) {
					return new WP_Error(
						'w2p_album_reuse_meta_failed',
						__( 'Generated metadata could not be stored for an existing attachment.', 'wp-genius' )
					);
				}
			}

			return array(
				'attachment_id' => $existing_id,
				'url'           => (string) wp_get_attachment_url( $existing_id ),
				'reused'        => true,
			);
		}

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'w2p_album_upload_dir', $upload['error'] );
		}

		$pathinfo = pathinfo( $source_path );
		$ext      = strtolower( $pathinfo['extension'] ?? '' );
		if ( ! in_array( $ext, self::IMAGE_EXT, true ) ) {
			return new WP_Error( 'w2p_album_ext', __( 'Unsupported image extension.', 'wp-genius' ) );
		}

		// 文件命名：源 stem + 图集ID + -YYYY-MM-DD。图集ID 是跨图集判别位（post ID 全局唯一），
		// 同图集内源 stem 天然不同 → 构造性唯一，不再依赖磁盘/云端查重。
		//
		// ponytail: 天花板 —— 若同图集内出现同名 stem（collect_images 是递归收集，理论上可能把
		//           webp/0052.webp 与 0052.webp 一起收进来），仍会互相覆盖。实测扫出的 97 组重复
		//           _wp_attached_file 中 0 组属此类；真遇到用 media-engine 的 audit-service 扫出来、
		//           把那本单独跑即可。要根治就把 $order（篇内序号，同集唯一）编进名字 —— **不要**
		//           加「查库判重」的兜底，那是先查后写，并发下与本类 bug 同型。
		$filename = sprintf(
			'%s-%d-%s.%s',
			sanitize_file_name( $pathinfo['filename'] ),
			$album_id,
			date( 'Y-m-d' ),
			$ext
		);

		// 落盘目录直接取 wp_upload_dir() 算好的 path —— 它已经包含了 core 的 YYYY/MM
		// 和「上传目录分片」追加的 DD。此前这里自己拼 date( 'Y/m' )，会绕过 upload_dir 过滤器，
		// 导致图册导入的图不落日期目录（2026-10-19 修复）。
		$target_dir = trailingslashit( $upload['path'] );
		if ( ! is_dir( $target_dir ) ) {
			wp_mkdir_p( $target_dir );
		}

		// 名称已由「图集ID + 篇内唯一的源 stem」构造性保证唯一，不再过 wp_unique_filename()
		// —— 后者读磁盘（advmo 全量云迁移后会删掉本地文件）且 advmo 在其上挂了 MinIO headObject，
		// 既慢（实测 132ms/张）又非原子（会跨图集漏判覆盖）。
		$target_full = trailingslashit( $target_dir ) . $filename;

		if ( ! @copy( $source_path, $target_full ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 拷贝失败时返回 false，下面构造 WP_Error。
			return new WP_Error( 'w2p_album_copy_failed', __( 'Failed to copy source file.', 'wp-genius' ) );
		}

		$filetype   = wp_check_filetype( $target_full );
		$attachment = array(
			'guid'           => trailingslashit( $upload['url'] ) . $filename,
			'post_mime_type' => $filetype['type'] ?? 'image/' . $ext,
			'post_title'     => sanitize_file_name( $pathinfo['filename'] ),
			'post_content'   => '',
			'post_status'    => 'inherit',
			// 站点既有 8473 篇图集的约定：attachment 的 menu_order 就是篇内序号（0 起递增）。
			// 不写会让 orderby=menu_order 退化成 MySQL 隐式顺序 —— 封面与正文顺序都变得不确定。
			'menu_order'     => (int) $order,
		);

		$attachment_id = wp_insert_attachment( $attachment, $target_full, $album_id );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $target_full );
			return $attachment_id;
		}

		// 幂等键**在生成缩略图之前**落库：即便下一步元数据生成失败/超时，
		// 重跑也会复用这张附件，不会留下第二个孤儿副本。
		update_post_meta( $attachment_id, self::META_SRC_FILE, $source_path );

		// 触发 wp_generate_attachment_metadata filter → advmo 在这里把图丢到 MinIO。
		$metadata = wp_generate_attachment_metadata( $attachment_id, $target_full );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return array(
			'attachment_id' => (int) $attachment_id,
			'url'           => (string) wp_get_attachment_url( $attachment_id ),
			'reused'        => false,
		);
	}

	/**
	 * 统计某篇图集下的附件数（一条 SQL，不加载对象）。
	 *
	 * @param int $album_id 图集 post ID。
	 * @return int
	 */
	private static function count_attachments( $album_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'",
				(int) $album_id
			)
		);
	}

	/**
	 * Count image attachments of an album whose generated metadata is missing.
	 *
	 * Reads the real metadata in batches (top-level `file` must be non-empty), so
	 * nested keys or serialization lookalikes cannot hide a missing file entry.
	 *
	 * @param int $album_id Album ID.
	 * @return int
	 */
	private static function count_missing_metadata( $album_id ) {
		global $wpdb;

		$missing = 0;
		$offset  = 0;

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_parent = %d
					 AND post_type = 'attachment'
					 AND post_mime_type LIKE %s
					 ORDER BY ID ASC
					 LIMIT 500 OFFSET %d",
					(int) $album_id,
					'image/%',
					$offset
				)
			);
			if ( false === $ids || null === $ids || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'w2p_album_meta_unverified', __( 'Could not verify attachment metadata; album left incomplete.', 'wp-genius' ) );
			}
			foreach ( (array) $ids as $att_id ) {
				$meta = wp_get_attachment_metadata( (int) $att_id );
				if ( empty( $meta ) || ! is_array( $meta ) || empty( $meta['file'] ) ) {
					++$missing;
				}
			}
			$page_count = count( (array) $ids );
			$offset    += 500;
		} while ( 500 === $page_count );

		return $missing;
	}

	/**
	 * 直接读正文（绕过对象缓存）。
	 *
	 * 为什么不用 `get_post_field()`：它走 `get_post()` 的对象缓存。
	 * mu-plugin `suspend-cache-on-album-import.php` 只挂起「新增」（`wp_cache_add`），
	 * 不拦 `set` / `get` —— 导入期间只要有别的钩子把旧对象 set 回去，读到的就是旧正文。
	 * 而正文是「读-改-写」的基线，基线读脏了，整批 25 行就会凭空消失。
	 *
	 * @param int $album_id 图集 post ID。
	 * @return string
	 */
	private static function raw_content( $album_id ) {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $album_id )
		);
	}

	/**
	 * 本篇的图片列表：按 `menu_order` 排序、按「落盘文件」去重。
	 *
	 * 为什么要去重：同名 stem 分处两层目录（`webp/001.webp` 与 `001.webp`）会落到同一个目标文件名，
	 * 于是**同一张图有两条附件记录**。按附件行数去对正文，会把「重复附件」误判成「正文缺图」，
	 * 重建后还会让同一张图在页面上出现两次（实测 2586489 一篇就有 24 条重复）。
	 *
	 * @param int $album_id 图集 post ID。
	 * @return array<int,array{id:int,file:string}> 键是图片 id，按 menu_order 升序。
	 */
	private static function album_images( $album_id ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm.meta_value AS file
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				 WHERE p.post_parent = %d AND p.post_type = 'attachment'
				 AND p.post_mime_type LIKE %s
				 ORDER BY p.menu_order ASC, p.ID ASC",
				(int) $album_id,
				'image/%'
			)
		);

		$images = array();
		$seen   = array();

		foreach ( (array) $rows as $row ) {
			$id   = (int) $row->ID;
			$file = (string) $row->file;

			// 没有 `_wp_attached_file` 的附件属异常数据，按 id 各自算一张，不参与去重。
			$key = '' !== $file ? $file : '#' . $id;

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ]  = true;
			$images[ $id ] = array(
				'id'   => $id,
				'file' => $file,
			);
		}

		return $images;
	}

	/**
	 * 把正文与附件对齐（幂等，可反复调用）。
	 *
	 * 这是「正文为什么会缺图」的根治点，不是补丁：
	 *
	 *  ① 读-改-写必须串行。客户端超时重发同一 offset 时会有两个请求同时在飞
	 *     （`BATCH_RETRY`），后到者拿旧基线整段覆盖 → 先到者那 25 行直接消失。
	 *     实测 16 篇图集「附件 50 / 正文 25」，少的永远是**第一批**。
	 *     `GET_LOCK` 随连接释放，不会像 `add_option` 锁那样在进程被杀后永久残留。
	 *  ② 以「附件」为准反推正文，而不是以「本批的 $img_lines」为准。
	 *     旧写法只能补本批的行，上一批丢了就永远补不回来；这里每次都对全量，
	 *     所以任何一批写入丢失都会在下一批自动修好。
	 *
	 * 重建 vs 追加：
	 *  - 正文去掉 `<img>` 后是空白（纯机器生成）且不含本篇以外的 id → **按 menu_order 重建**。
	 *    必须重建：缺的若是前几张，纯追加会把它们排到末尾，顺序就反了。
	 *  - 否则只往末尾补缺 —— 人工改过的正文一个字都不动、不删任何已有内容。
	 *
	 * @param int $album_id 图集 post ID。
	 * @return array{appended:int,missing:int,rebuilt:bool} missing = 写完复核仍缺的张数。
	 */
	public static function sync_content( $album_id ) {
		$album_id = (int) $album_id;
		if ( ! $album_id || 'albums' !== get_post_type( $album_id ) ) {
			return new WP_Error( 'w2p_album_invalid', __( 'Invalid album ID.', 'wp-genius' ) );
		}
		$locked = self::acquire_album_body_lock( $album_id );
		if ( 1 !== $locked ) {
			return new WP_Error( 'w2p_album_content_busy', __( 'Another import operation for this album is running. Retry in a moment.', 'wp-genius' ) );
		}
		try {
			return self::sync_content_locked( $album_id );
		} finally {
			self::release_album_body_lock( $album_id );
		}
	}

	/**
	 * Per-album body/import lock (connection-scoped, auto-released on disconnect).
	 *
	 * @param int $album_id Album post ID.
	 * @return int GET_LOCK result (1 = acquired).
	 */
	private static function acquire_album_body_lock( $album_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'w2p_album_content_' . (int) $album_id ) );
	}

	/**
	 * Release the per-album lock.
	 *
	 * @param int $album_id Album post ID.
	 * @return void
	 */
	private static function release_album_body_lock( $album_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'w2p_album_content_' . (int) $album_id ) );
	}

	/**
	 * Extract image attachment IDs from `<img class="... wp-image-N ...">` tags only.
	 *
	 * @param string $content Post content.
	 * @return int[] Unique IDs in first-seen order.
	 */
	private static function content_image_ids( $content ) {
		$ids     = array();
		$content = (string) preg_replace( '/<!--.*?-->/s', '', (string) $content );
		// Raw-text elements render markup literally: ignore their contents.
		$content = (string) preg_replace( '/<(script|style|textarea)\b[^>]*>.*?<\/\1>/is', '', $content );

		foreach ( self::extract_img_tags( $content ) as $tag ) {
			$classes = self::html_attr_value( $tag, 'class' );
			if ( '' === $classes ) {
				continue;
			}
			if ( preg_match_all( '/(?:^|\s)wp-image-(\d+)(?=\s|$)/i', $classes, $m ) ) {
				foreach ( $m[1] as $id ) {
					$ids[ (int) $id ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Linear, quote-aware scan for `<img ...>` tags (no backtracking regex).
	 *
	 * @param string $content HTML content.
	 * @return string[] Raw tag strings.
	 */
	private static function extract_img_tags( $content ) {
		$tags    = array();
		$content = (string) $content;
		$len     = strlen( $content );
		$i       = 0;

		while ( $i < $len ) {
			$lt = strpos( $content, '<', $i );
			if ( false === $lt ) {
				break;
			}

			// Skip HTML comments wholesale.
			if ( 0 === substr_compare( $content, '<!--', $lt, 4 ) ) {
				$end = strpos( $content, '-->', $lt + 4 );
				$i   = ( false === $end ) ? $len : $end + 3;
				continue;
			}

			// Parse the tag name as a full token (so `<img-widget>` is not `<img>`).
			$j = $lt + 1;
			while ( $j < $len && ctype_space( $content[ $j ] ) ) {
				++$j;
			}
			$name_start = $j;
			while ( $j < $len && ( ctype_alnum( $content[ $j ] ) || '-' === $content[ $j ] || ':' === $content[ $j ] ) ) {
				++$j;
			}
			$name = strtolower( substr( $content, $name_start, $j - $name_start ) );
			if ( '' === $name ) {
				$i = $lt + 1;
				continue;
			}

			// Scan to the matching `>` with quote awareness.
			$quote = '';
			$k     = $j;
			$end   = -1;
			while ( $k < $len ) {
				$ch = $content[ $k ];
				if ( '' !== $quote ) {
					if ( $ch === $quote ) {
						$quote = '';
					}
				} elseif ( '"' === $ch || "'" === $ch ) {
					$quote = $ch;
				} elseif ( '>' === $ch ) {
					$end = $k;
					break;
				}
				++$k;
			}
			if ( $end < 0 ) {
				break; // Unterminated tag: stop scanning.
			}

			if ( in_array( $name, array( 'script', 'style', 'textarea', 'title' ), true ) ) {
				// Raw-text element: ignore everything up to its real closing tag.
				// The closing tag name must end at a boundary (`</title-x>` is NOT `</title>`).
				$search = $end + 1;
				$close  = false;
				while ( false !== ( $candidate = stripos( $content, '</' . $name, $search ) ) ) {
					$after = $candidate + 2 + strlen( $name );
					$next  = ( $after < $len ) ? $content[ $after ] : '';
					if ( '' === $next || ! ( ctype_alnum( $next ) || '-' === $next || ':' === $next ) ) {
						$close = $candidate;
						break;
					}
					$search = $after;
				}
				if ( false === $close ) {
					break;
				}
				$gt = strpos( $content, '>', $close );
				$i  = ( false === $gt ) ? $len : $gt + 1;
				continue;
			}

			if ( 'img' === $name ) {
				$tags[] = substr( $content, $lt, $end - $lt + 1 );
			}
			$i = $end + 1;
		}

		return $tags;
	}

	/**
	 * Parse an attribute value from an HTML tag, respecting quoted values so
	 * `alt=" class=\"...\""` cannot masquerade as a real class attribute.
	 *
	 * @param string $tag  Full tag (e.g. `<img ...>`).
	 * @param string $name Lowercase attribute name.
	 * @return string Attribute value or ''.
	 */
	private static function html_attr_value( $tag, $name ) {
		$s   = (string) preg_replace( '/^<\w+/', '', trim( (string) $tag ) );
		$len = strlen( $s );
		$i   = 0;

		while ( $i < $len ) {
			while ( $i < $len && ( ctype_space( $s[ $i ] ) || '/' === $s[ $i ] || '>' === $s[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len ) {
				break;
			}
			$start = $i;
			while ( $i < $len && ! ctype_space( $s[ $i ] ) && '=' !== $s[ $i ] && '>' !== $s[ $i ] && '/' !== $s[ $i ] ) {
				++$i;
			}
			$attr = strtolower( substr( $s, $start, $i - $start ) );
			while ( $i < $len && ctype_space( $s[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len || '=' !== $s[ $i ] ) {
				continue;
			}
			++$i; // Skip '='.
			while ( $i < $len && ctype_space( $s[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len ) {
				break;
			}
			$value = '';
			if ( '"' === $s[ $i ] || "'" === $s[ $i ] ) {
				$quote = $s[ $i ];
				++$i;
				$start = $i;
				while ( $i < $len && $s[ $i ] !== $quote ) {
					++$i;
				}
				$value = substr( $s, $start, $i - $start );
				if ( $i < $len ) {
					++$i;
				}
			} else {
				$start = $i;
				while ( $i < $len && ! ctype_space( $s[ $i ] ) && '>' !== $s[ $i ] ) {
					++$i;
				}
				$value = substr( $s, $start, $i - $start );
			}
			if ( $attr === strtolower( $name ) ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * True when the content consists ONLY of canonical generated `<img>` tags
	 * whose src still equals the attachment URL (no custom markup/attributes).
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	private static function content_is_canonical( $content ) {
		// Any HTML comment or other markup means the body is hand-touched: never rebuild it.
		if ( false !== strpos( (string) $content, '<!--' ) ) {
			return false;
		}
		$content = (string) $content;
		$tags    = self::extract_img_tags( $content );

		// Remove exactly the scanned tags; any other byte (attributes remain inside tags) means
		// hand-touched content. If a tag cannot be located again, refuse to rebuild.
		$remaining = $content;
		foreach ( $tags as $tag ) {
			$at = strpos( $remaining, $tag );
			if ( false === $at ) {
				return false;
			}
			$remaining = substr_replace( $remaining, '', $at, strlen( $tag ) );
		}
		if ( '' !== trim( $remaining ) ) {
			return false;
		}
		if ( empty( $tags ) ) {
			return true; // Empty content is safe to rebuild.
		}
		foreach ( $tags as $tag ) {
			// Exact lowercase generated shape only: manual uppercase/extra formatting must not be overwritten.
			if ( ! preg_match( '/^<img class="wp-image-(\d+) size-full" src="([^"]*)" \/>$/', trim( $tag ), $m ) ) {
				return false;
			}
			$url = wp_get_attachment_url( (int) $m[1] );
			if ( ! $url || esc_url( $url ) !== $m[2] ) {
				return false; // Manual src edit: never rebuild over it.
			}
		}
		return true;
	}

	/**
	 * Locked implementation of sync_content() (caller must hold the album lock).
	 *
	 * @param int $album_id Album ID.
	 * @return array{appended:int,missing:int,rebuilt:bool}
	 */
	private static function sync_content_locked( $album_id ) {
		$album_id = (int) $album_id;
		$ids      = array_keys( self::album_images( $album_id ) );

		if ( empty( $ids ) ) {
			return array(
				'appended' => 0,
				'missing'  => 0,
				'rebuilt'  => false,
			);
		}

		$content     = self::raw_content( $album_id );
		$present     = self::content_image_ids( $content );
		$missing_ids = array_values( array_diff( $ids, $present ) );

		if ( empty( $missing_ids ) ) {
			return array(
				'appended' => 0,
				'missing'  => 0,
				'rebuilt'  => false,
			);
		}

		$foreign = array_diff( $present, $ids );
		// 只有纯 canonical 正文（无自定义标记/属性、src 未手改）才允许重建；否则一律只追加。
		$rebuilt = empty( $foreign ) && self::content_is_canonical( $content );
		if ( $rebuilt ) {
			foreach ( $ids as $id ) {
				if ( ! wp_get_attachment_url( $id ) ) {
					$rebuilt = false;
					break;
				}
			}
		}

		$wanted = $rebuilt ? array_flip( $ids ) : array_flip( $missing_ids );
		$lines  = array();

		foreach ( $ids as $id ) {
			if ( ! isset( $wanted[ $id ] ) ) {
				continue;
			}

			$url = wp_get_attachment_url( $id );

			if ( ! $url ) {
				continue;
			}

			$lines[] = sprintf( '<img class="wp-image-%d size-full" src="%s" />', $id, esc_url( $url ) );
		}

		if ( empty( $lines ) ) {
			return array(
				'appended' => 0,
				'missing'  => count( $missing_ids ),
				'rebuilt'  => false,
			);
		}

		if ( $rebuilt ) {
			$new = implode( "\n", $lines );
		} else {
			// Preserve the original content bytes; only append the missing lines.
			$sep = ( '' === $content || "\n" === substr( $content, -1 ) ) ? '' : "\n";
			$new = $content . $sep . implode( "\n", $lines );
		}

		wp_update_post(
			array(
				'ID'           => $album_id,
				'post_content' => wp_slash( $new ),
			)
		);

		// 写后复核：`wp_insert_post()` 不检查 `$wpdb->update()` 的返回值，
		// 写入失败是静默的。这里如实回读，缺就报缺 —— 收尾的校验会据此拦住移动。
		$after_set = array_flip( self::content_image_ids( self::raw_content( $album_id ) ) );
		$still     = 0;

		foreach ( $ids as $id ) {
			if ( ! isset( $after_set[ $id ] ) ) {
				++$still;
			}
		}

		return array(
			'appended' => count( $lines ),
			'missing'  => $still,
			'rebuilt'  => $rebuilt,
		);
	}

	/**
	 * 校验一篇图集是否真的导完了 —— 移动源目录前的最后一道闸。
	 *
	 * 两个维度，缺一不可：
	 *  - 源图 → 附件：源目录里每一张都要有对应附件（集合比对，不是数数）。
	 *    源目录已不存在时跳过（无从校对），此时只能靠下面那条。
	 *  - 图片 → 正文：每一张图都要在正文里有 `<img>`，否则前台就是少图。
	 *    图片按「落盘文件」去重（见 `album_images()`），重复附件不算缺。
	 *
	 * @param int    $album_id 图集 post ID。
	 * @param string $src_dir  源目录绝对路径；空或不存在则跳过文件比对。
	 * @return array{complete:bool,imported:int,missing_content:int,missing_files:array}
	 */
	public static function check_complete( $album_id, $src_dir = '' ) {
		global $wpdb;

		$album_id = (int) $album_id;
		$ids      = array_keys( self::album_images( $album_id ) );
		$content  = self::raw_content( $album_id );
		$present  = array_flip( self::content_image_ids( $content ) );

		$missing_content = 0;

		foreach ( $ids as $id ) {
			if ( ! isset( $present[ $id ] ) ) {
				++$missing_content;
			}
		}

		$missing_files = array();
		$src_dir       = self::sanitize_abs_path( (string) $src_dir );

		if ( '' !== $src_dir && is_dir( $src_dir ) ) {
			$recorded = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.meta_value FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE p.post_parent = %d AND p.post_type = 'attachment'
					 AND p.post_mime_type LIKE %s
					 AND pm.meta_key = %s",
					$album_id,
					'image/%',
					self::META_SRC_FILE
				)
			);

			// collect_images() 返回 realpath，与 META_SRC_FILE 同源，可以直接做差集。
			$sources = self::collect_images( $src_dir );

			/*
			 * 源目录若已经被移进 `_已导入/`，collect_images() 拿到的是**新前缀**，
			 * 而 META_SRC_FILE 记的是**移动前**的旧路径 —— 直接做差集会全量误判成「一张都没入库」。
			 * 按 META_SRC_MOVED → META_SRC_DIR 的前缀映射换回去，再比。
			 */
			$moved = untrailingslashit( (string) get_post_meta( $album_id, self::META_SRC_MOVED, true ) );
			$orig  = untrailingslashit( (string) get_post_meta( $album_id, self::META_SRC_DIR, true ) );

			if ( '' !== $moved && '' !== $orig && 0 === strpos( untrailingslashit( $src_dir ), $moved ) ) {
				$sources = array_map(
					static function ( $path ) use ( $moved, $orig ) {
						return $orig . substr( $path, strlen( $moved ) );
					},
					$sources
				);
			}

			$missing_files = array_values( array_diff( $sources, (array) $recorded ) );
		}

		return array(
			'complete'        => ( 0 === $missing_content ) && empty( $missing_files ),
			'imported'        => count( (array) $ids ),
			'missing_content' => $missing_content,
			'missing_files'   => $missing_files,
		);
	}

	/**
	 * 收尾：对齐正文 / 设封面 / 校验完整性 / 标记完成 / 移动源目录。
	 *
	 * 封面取**正文里第一张图**对应的附件 —— 正文由 `sync_content()` 生成，
	 * 主动写了 `<img class="wp-image-<id> size-full">`，正则直接命中，与站点既有形态一致；
	 * 兜底再按 `menu_order ASC` 取第一张。
	 *
	 * **校验不通过一律不移动源目录**，state 记 `incomplete`（不是 `done`，
	 * 所以重新扫描时该行显示 Resume，可以续跑补齐）。
	 *
	 * @param int        $album_id 图集 post ID。
	 * @param string|bool $src_dir  源目录；传 `false` 表示**只收尾、不移动源目录**。
	 * @return array|WP_Error
	 *
	 * $src_dir 的三态语义（别混）：
	 *  - 非空字符串：收尾后移动这个目录。
	 *  - 空字符串：收尾后移动 meta 里记录的目录（老调用方语义，保持不变）。
	 *  - `false`：**只收尾，不移动**。给「本批有失败项」的路径用——
	 *                源目录必须留在原地，否则失败的那几张再也补不回来。
	 */
	public static function finalize_album( $album_id, $src_dir = '' ) {
		$album_id = (int) $album_id;
		if ( ! $album_id || 'albums' !== get_post_type( $album_id ) ) {
			return new WP_Error( 'w2p_album_invalid', __( 'Invalid album ID.', 'wp-genius' ) );
		}

		$locked = self::acquire_album_body_lock( $album_id );
		if ( 1 !== $locked ) {
			return new WP_Error( 'w2p_album_content_busy', __( 'Another import operation for this album is running. Retry in a moment.', 'wp-genius' ) );
		}

		try {
			return self::finalize_album_locked( $album_id, $src_dir );
		} finally {
			self::release_album_body_lock( $album_id );
		}
	}

	/**
	 * Locked finalize implementation (caller holds the per-album lock).
	 *
	 * @param int         $album_id Album ID.
	 * @param string|bool $src_dir  Source dir, '' for meta fallback, false = do not move.
	 * @return array|WP_Error
	 */
	private static function finalize_album_locked( $album_id, $src_dir = '' ) {
		$album_id = (int) $album_id;

		// 收尾前先把正文对齐到附件：分批追加可能整批丢失（见 sync_content 的注释）。
		// 放在取封面**之前**，这样缺的是前几张时重建后的顺序也正确，封面仍是第 1 张。
		$sync = self::sync_content_locked( $album_id );

		// 封面只从本册「图片」附件里取第一张（非图片附件不参与封面/拼图）。
		$image_ids = array_keys( self::album_images( $album_id ) );
		$cover_id  = ! empty( $image_ids ) ? (int) $image_ids[0] : 0;

		if ( ! $cover_id ) {
			update_post_meta( $album_id, self::META_STATE, 'failed' );

			return new WP_Error( 'w2p_album_no_attachment', __( 'No images were imported.', 'wp-genius' ) );
		}

		// `false` = 调用方明确要求留在原地（本次导入有失败项，见 import_image_batch 的注释）。
		// 这里**不能**回退去读 meta 里的 META_SRC_DIR —— 那会把「不要动」的意图吃掉。
		$move_src = '';

		if ( false !== $src_dir ) {
			$move_src = ( '' !== $src_dir ) ? $src_dir : (string) get_post_meta( $album_id, self::META_SRC_DIR, true );
		}

		/*
		 * ⚠️ 移动源目录**之前**必须校验 —— 这是本方法存在的意义。
		 *
		 * 曾经无条件 `state=done` + 移动，后果：一套 50 张里正文只写进 25 张、
		 * 或 30 张根本没入库，照样把源目录移进 `_已导入/` —— 源图一走就再也没法补，
		 * 用户实测 16 篇「附件全在、正文少 25 张」，另有 74 篇「附件数 < 源图数」。
		 *
		 * 校验用**解析后的** `$move_src`，不能直接传 `$src_dir`：空串的语义是「去 meta 里取」，
		 * `is_dir('')` 为假会跳过文件比对、恒判通过 —— 那就等于没校验。
		 */
		$check        = self::check_complete( $album_id, false === $src_dir ? '' : $move_src );
		$missing_meta = self::count_missing_metadata( $album_id );
		if ( is_wp_error( $missing_meta ) ) {
			update_post_meta( $album_id, self::META_STATE, 'incomplete' );
			return $missing_meta;
		}
		$meta_error = $missing_meta > 0
			/* translators: %d: number of attachments missing metadata. */
			? sprintf( __( '%d image attachment(s) are missing generated metadata.', 'wp-genius' ), $missing_meta )
			: '';

		if ( $missing_meta > 0 || false === $src_dir || ! $check['complete'] ) {
			update_post_meta( $album_id, self::META_STATE, 'incomplete' );

			if ( class_exists( 'W2P_Logger' ) ) {
				W2P_Logger::warning(
					sprintf(
						'Album importer: album #%1$d left incomplete (content missing %2$d, source files not imported %3$d) — source folder kept.',
						$album_id,
						$check['missing_content'],
						count( $check['missing_files'] )
					),
					'album-importer'
				);
			}

			$incomplete_payload = array(
				'album_id'        => $album_id,
				'attachments'     => $check['imported'],
				'cover_id'        => $cover_id,
				'edit_link'       => get_edit_post_link( $album_id, 'raw' ),
				'permalink'       => get_permalink( $album_id ),
				'incomplete'      => true,
				'missing_content' => $check['missing_content'],
				'missing_files'   => count( $check['missing_files'] ),
				'content_fixed'   => $sync['appended'],
				'move'            => array(
					'moved'   => false,
					'path'    => '',
					'message' => '' !== $meta_error ? $meta_error : __( 'Source folder kept: the import is incomplete.', 'wp-genius' ),
				),
			);
			if ( '' !== $meta_error ) {
				$incomplete_payload['error'] = $meta_error;
			}

			return $incomplete_payload;
		}

		set_post_thumbnail( $album_id, $cover_id );
		update_post_meta( $album_id, self::META_STATE, 'done' );

		// 收尾成功**之后**才移动源图 —— 顺序是关键：移动失败绝不能把「已导入」这个事实回滚掉。
		// 移动是 fail-soft 的，失败只记一行日志 + 把 message 带回去，文章状态不受影响。
		$move = array(
			'moved'   => false,
			'path'    => '',
			'message' => '',
		);

		if ( '' !== $move_src ) {
			$move = self::move_set_to_done( $move_src );

			if ( $move['moved'] ) {
				update_post_meta( $album_id, self::META_SRC_MOVED, $move['path'] );
			} elseif ( class_exists( 'W2P_Logger' ) ) {
				W2P_Logger::warning( 'Album importer: could not move source folder ' . $move_src . ' — ' . $move['message'], 'album-importer' );
			}
		}

		return array(
			'album_id'    => $album_id,
			'attachments' => self::count_attachments( $album_id ),
			'cover_id'    => $cover_id,
			'edit_link'   => get_edit_post_link( $album_id, 'raw' ),
			'permalink'   => get_permalink( $album_id ),
			'move'        => $move,
		);
	}

	/**
	 * 列出目录下的一层子目录（跳过隐藏项与符号链接），自然序。
	 *
	 * @param string $dir 目录绝对路径。
	 * @return array 绝对路径数组。
	 */
	public static function list_subdirs( $dir ) {
		$dir = self::sanitize_abs_path( $dir );
		if ( '' === $dir ) {
			return array();
		}

		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 权限不足时返回空列表。
		if ( false === $handle ) {
			return array();
		}

		$dirs = array();
		while ( false !== ( $entry = readdir( $handle ) ) ) {
			if ( '.' === $entry || '..' === $entry || '.' === $entry[0] || '.DS_Store' === $entry ) {
				continue;
			}

			// 已导入的套图会被移进这个目录——在这里统一过滤，
			// 浏览 / 扫描 / 层级判定三条路都走本方法，漏一处就会把整套已导图当新候选重扫一遍。
			if ( self::DONE_DIR_NAME === $entry ) {
				continue;
			}

			$path = trailingslashit( $dir ) . $entry;

			if ( is_link( $path ) || ! is_dir( $path ) ) {
				continue;
			}

			if ( ! is_readable( $path ) ) {
				continue;
			}

			$dirs[] = $path;
		}
		closedir( $handle );

		usort( $dirs, array( __CLASS__, 'natural_compare' ) );

		return $dirs;
	}

	/**
	 * 丢弃一篇导入的图集：删掉文章 + 它的全部附件（连同 MinIO 对象一并清掉）+ 本模组写入的元数据。
	 *
	 * 源目录**一律不动** —— 用户之后可以重新扫描导入。
	 * 只允许丢弃本模组导入的（必须带 src_key），不会误删手工建的图集。
	 *
	 * @param int $album_id 图集 post ID。
	 * @return array|WP_Error {deleted_attachments:int}
	 */
	public static function discard_album( $album_id ) {
		$album_id = (int) $album_id;

		if ( ! $album_id || 'albums' !== get_post_type( $album_id ) ) {
			return new WP_Error( 'w2p_album_invalid', __( 'Invalid album ID.', 'wp-genius' ) );
		}

		if ( '' === (string) get_post_meta( $album_id, self::META_SRC_KEY, true ) ) {
			return new WP_Error( 'w2p_album_not_imported', __( 'This album was not created by the importer, so it will not be discarded here.', 'wp-genius' ) );
		}

		$attachments = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_parent' => $album_id,
				'post_status' => 'inherit',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		$deleted = 0;
		foreach ( $attachments as $attachment_id ) {
			// force=true：同时清掉云上对象（advmo 的删除观察者会跟着走）。
			if ( wp_delete_attachment( (int) $attachment_id, true ) ) {
				++$deleted;
			}
		}

		wp_delete_post( $album_id, true );

		// L2 不再使用 staging 中转目录 —— 图直接拷进 uploads/YYYY/MM/，删附件时 wp_delete_attachment(..., true)
		// 已经把磁盘上的副本一并清掉，没有别的暂存残留要处理。

		return array( 'deleted_attachments' => $deleted );
	}

	/**
	 * 把已完整导入的源目录移到同级的 `_已导入/` 下。
	 *
	 * 三条硬约束（都来自实测 + 审查）：
	 *  ① 只在整套导入成功后调用，且必须在写入 state=done **之后** —— 移动失败绝不回滚导入状态；
	 *  ② 只做「移动」，从不删除；任何失败路径都让源目录原样留在原地；
	 *  ③ 移动是 fail-soft 的：失败只带一句 message 回去，不影响文章状态。
	 *
	 * 同一挂载内 rename 是原子操作；跨文件系统时 rename 会整体失败而不会留下半个目录。
	 *
	 * @param string $src_dir 源目录绝对路径。
	 * @return array{moved:bool,path:string,message:string}
	 */
	public static function move_set_to_done( $src_dir ) {
		$src_dir = self::sanitize_abs_path( $src_dir );

		if ( '' === $src_dir || ! is_dir( $src_dir ) ) {
			return array(
				'moved'   => false,
				'path'    => '',
				'message' => __( 'Source folder no longer exists; nothing to move.', 'wp-genius' ),
			);
		}

		$parent = dirname( $src_dir );

		// 已经在 _已导入 里了，别再套一层。
		if ( self::DONE_DIR_NAME === wp_basename( $parent ) ) {
			return array(
				'moved'   => true,
				'path'    => $src_dir,
				'message' => '',
			);
		}

		$done_dir = $parent . '/' . self::DONE_DIR_NAME;

		if ( ! is_dir( $done_dir ) && ! @mkdir( $done_dir, 0755, true ) && ! is_dir( $done_dir ) ) {
			return array(
				'moved'   => false,
				'path'    => '',
				'message' => __( 'Could not create the archive folder (permission denied?).', 'wp-genius' ),
			);
		}

		$name   = wp_basename( $src_dir );
		$target = $done_dir . '/' . $name;
		$suffix = 1;

		while ( file_exists( $target ) ) {
			if ( $suffix > 500 ) {
				return array(
					'moved'   => false,
					'path'    => '',
					'message' => __( 'Too many name conflicts in the archive folder.', 'wp-genius' ),
				);
			}
			$target = $done_dir . '/' . $name . ' (' . $suffix . ')';
			++$suffix;
		}

		if ( ! @rename( $src_dir, $target ) ) {
			return array(
				'moved'   => false,
				'path'    => '',
				'message' => __( 'Could not move the source folder (permission denied?).', 'wp-genius' ),
			);
		}

		return array(
			'moved'   => true,
			'path'    => $target,
			'message' => '',
		);
	}

	/**
	 * 规范化绝对路径：去 NUL/控制字符、去「根号之前」的空白、去末尾斜杠。
	 * **不做** realpath（目录可能尚不存在）。
	 *
	 * ⚠️ 两条铁律，改这个函数前先读完：
	 *
	 * ① **绝不用 `sanitize_text_field()` 净化路径。** 它会把连续空白折叠成一个空格
	 *    （`_sanitize_text_fields()` 里的 `preg_replace( '/[\r\n\t ]+/', ' ', … )`），
	 *    而磁盘上的目录名真的可能含连续空格 —— 实测
	 *    `[XIUREN秀人网] 2021 2022  陆萱萱 7800P 100套`（"2021" 与 "2022" 之间是**两个**空格）
	 *    被折叠后路径就对不上磁盘，`is_dir()` 直接为假，前端只看到「Directory is not readable.」。
	 *
	 * ② **绝不 trim() 整串路径。** 目录名可以以空格结尾，那个空格是名字的一部分 ——
	 *    实测 `/mnt/pictures/Processing/1000~1046/[YOUMI尤蜜荟] 2023.12.08 Vol.1012 王雨纯 [100P-773MB]␠`
	 *    （该批 46 个目录里 35 个如此，凡是带数量体积后缀的都中招）。trim 掉尾随空格后
	 *    `is_dir()` 立刻为假 → `collect_images()` 返回空数组 → 界面显示「0 图片」，
	 *    而目录本身完全正常。所以这里只 `ltrim()`（根号 "/" 之前不可能有目录名，去掉无害），
	 *    尾部**一个字节都不动**。
	 *
	 * 路径的安全由「必须是绝对路径 + 禁 `..`」加上下游 `is_within()` 的 realpath 前缀校验负责，
	 * **不靠改写路径内容**。
	 *
	 * @param string $path 输入路径。
	 * @return string
	 */
	public static function sanitize_abs_path( $path ) {
		// NUL 会让 PHP 8 的 is_dir() / realpath() 抛 ValueError；其余控制字符出现在路径里也无意义。
		$path = preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $path );

		// 只去根号之前的空白（绝对路径必以 "/" 开头，其前不可能有目录名）；尾部一律保留。
		$path = ltrim( $path );
		if ( '' === $path ) {
			return '';
		}

		// 禁止相对路径与 ".." 穿越。
		if ( '/' !== substr( $path, 0, 1 ) ) {
			return '';
		}
		if ( false !== strpos( $path, '..' ) ) {
			return '';
		}

		// 只去末尾斜杠——那是分隔符，永远不属于目录名。
		return rtrim( $path, '/' );
	}

	/**
	 * 校验给定目录是否位于只读挂载根之内（防路径穿越逃逸）。
	 *
	 * @param string $dir      待校验目录。
	 * @param string $base_dir 允许的根目录。
	 * @return bool
	 */
	public static function is_within( $dir, $base_dir ) {
		$real_dir  = realpath( $dir );
		$real_base = realpath( $base_dir );

		if ( false === $real_dir || false === $real_base ) {
			return false;
		}

		$prefix = rtrim( $real_base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;

		return 0 === strpos( $real_dir . DIRECTORY_SEPARATOR, $prefix );
	}
}
