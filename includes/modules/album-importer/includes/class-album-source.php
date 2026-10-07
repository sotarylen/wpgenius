<?php
/**
 * Album Importer — Source Fetcher（通用源站执行器）
 *
 * 按 JSON 定义抓取源站数据，**只取不建**：本类不碰数据库、不建文章、不写文件。
 * 输出是一份结构化数组，交给上层（W2P_Album_Grabber）决定怎么落库。
 *
 * 为什么要 JSON 驱动而不是把规则写进 PHP：
 * 加一个新源站 = 加一个 JSON 文件。这个类只认 JSON 里的四类规则 ——
 * 列表页链接、图册页 URL、字段正则、HTTP 重试。新增源站不需要碰本文件。
 *
 * ⚠️ 硬约束：源站 TLS 握手**间歇性失败**（2026-10-07 实测同一 URL 连打 8 次成功 4 次，
 * 与 UA / IPv4 / TLS 版本都无关）。所以 `http_request()` 的重试不是优化，是功能的一部分；
 * 关掉它等于让一半的抓取凭空消失。**并发固定 1**：PHP 的 curl 句柄不是线程安全的。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_Album_Source
 */
class W2P_Album_Source {

	/**
	 * 定义缓存：slug => array。
	 *
	 * @var array
	 */
	private static $defs = array();

	/**
	 * 源站定义目录。
	 *
	 * @return string
	 */
	private static function dir() {
		return plugin_dir_path( __DIR__ ) . 'data/sources/';
	}

	/**
	 * 列出所有可用的源站定义。
	 *
	 * @return array 定义数组，键为 slug。
	 */
	public static function list_definitions() {
		$out = array();

		foreach ( (array) glob( self::dir() . '*.json' ) as $file ) {
			$def = self::load( basename( $file, '.json' ) );

			if ( $def ) {
				$out[ $def['slug'] ] = array(
					'slug'  => $def['slug'],
					'label' => isset( $def['label'] ) ? $def['label'] : $def['slug'],
					'file'  => basename( $file ),
				);
			}
		}

		return $out;
	}

	/**
	 * 读一个源站定义。
	 *
	 * @param string $slug 源站 slug。
	 * @return array|null 定义数组；不存在或非法时返回 null。
	 */
	public static function load( $slug ) {
		$slug = sanitize_key( $slug );

		if ( isset( self::$defs[ $slug ] ) ) {
			return self::$defs[ $slug ];
		}

		$file = self::dir() . $slug . '.json';

		if ( ! file_exists( $file ) ) {
			return null;
		}

		$raw = file_get_contents( $file );

		if ( false === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) || empty( $decoded['slug'] ) || empty( $decoded['base_url'] ) ) {
			return null;
		}

		// base_url 规整成不带尾斜杠的形态，模板里统一用 {base}/xxx。
		$decoded['base_url'] = untrailingslashit( $decoded['base_url'] );

		self::$defs[ $slug ] = $decoded;

		return $decoded;
	}

	/**
	 * 带重试的 HTTP GET。
	 *
	 * 源站会间歇性丢弃 TLS 握手（curl error 35），所以这里是「失败就再来」，
	 * 而不是常见的「失败就返回 false 交给上层报错」—— 上层看到的必须是真实可用性。
	 *
	 * @param array  $def  源站定义。
	 * @param string $url  目标 URL。
	 * @param array  $args 覆盖项（timeout / headers）。
	 * @return string|WP_Error 响应正文；重试耗尽返回 WP_Error。
	 */
	public static function http_get( $def, $url, $args = array() ) {
		$http     = isset( $def['http'] ) ? $def['http'] : array();
		$retries  = isset( $http['retries'] ) ? max( 1, (int) $http['retries'] ) : 4;
		$delay_ms = isset( $http['retry_delay_ms'] ) ? max( 0, (int) $http['retry_delay_ms'] ) : 1200;
		$timeout  = isset( $http['timeout'] ) ? max( 5, (int) $http['timeout'] ) : 25;

		$args = array_merge(
			array(
				'timeout'     => $timeout,
				'redirection' => 5,
				// 源站对空 UA 不友好（实测无 UA 时更容易失败），固定带上。
				'user-agent'  => isset( $http['user_agent'] )
					? $http['user_agent']
					: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120 Safari/537.36',
				'sslverify'   => true,
			),
			$args
		);

		$last_error = null;

		for ( $i = 1; $i <= $retries; $i++ ) {
			$response = wp_remote_get( $url, $args );

			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );

				if ( 200 === $code ) {
					return (string) wp_remote_retrieve_body( $response );
				}

				// 4xx 不重试：URL 本身不对（如编号不存在），再试也一样。
				if ( 400 <= $code && 500 > $code ) {
					return new WP_Error(
						'w2p_src_http_' . $code,
						sprintf(
							/* translators: 1: HTTP status code, 2: URL */
							__( 'Source returned HTTP %1$d for %2$s', 'wp-genius' ),
							$code,
							$url
						)
					);
				}

				$last_error = new WP_Error(
					'w2p_src_http_' . $code,
					sprintf(
						/* translators: 1: HTTP status code, 2: URL */
						__( 'Source returned HTTP %1$d for %2$s', 'wp-genius' ),
						$code,
						$url
					)
				);
			} else {
				$last_error = $response;
			}

			if ( $i < $retries ) {
				usleep( $delay_ms * 1000 );
			}
		}

		return $last_error;
	}

	/**
	 * 从分类列表页取全部图册链接。
	 *
	 * ⚠️ 耗时实测（2026-10-07）：单页 1.3s、25 页约 33s，**翻页是串行的**——
	 * 源站并发扛不住（跟导入侧同结论），所以翻多页必然线性变慢。
	 * 因此 `max_pages` 要显式给，不要默认全站翻到底。
	 *
	 * @param array  $def       源站定义。
	 * @param string $category  分类 slug。
	 * @param int    $max_pages 最多翻几页；0 = 探测页数后全翻。
	 * @return array|WP_Error 链接数组。
	 */
	public static function list_album_links( $def, $category, $max_pages = 0 ) {
		$cats = isset( $def['categories'] ) ? $def['categories'] : array();

		if ( empty( $cats['url_template'] ) ) {
			return new WP_Error( 'w2p_src_no_category_rule', __( 'Source definition has no category URL template.', 'wp-genius' ) );
		}

		$first = self::expand_template(
			$cats['url_template'],
			array(
				'base' => $def['base_url'],
				'slug' => $category,
			)
		);

		$body = self::http_get( $def, $first );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$page_tpl   = isset( $cats['page_url_template'] ) ? $cats['page_url_template'] : '';
		$page_count = 1;

		/*
		 * 页数策略：max_pages > 0 就只翻这么多页（省时间）；
		 * 否则探测最后一页后全翻。探测本身要先抓第一页，已经拿到了body。
		 */
		if ( '' !== $page_tpl ) {
			$page_count = ( $max_pages > 0 ) ? $max_pages : self::detect_last_page( $body, $first, $page_tpl, $def );
		}

		$links = self::filter_links( $body, isset( $cats['item_link_pattern'] ) ? $cats['item_link_pattern'] : '', $category );

		for ( $page = 2; $page <= $page_count; $page++ ) {
			$url = self::expand_template(
				$page_tpl,
				array(
					'base' => $def['base_url'],
					'slug' => $category,
					'page' => $page,
				)
			);

			$page_body = self::http_get( $def, $url );

			if ( is_wp_error( $page_body ) ) {
				// 单页失败不该毁掉整批：记下来继续，最后如实报告。
				if ( class_exists( 'W2P_Logger' ) ) {
					W2P_Logger::warning( 'Album source: category page fetch failed — ' . $url . ' — ' . $page_body->get_error_message(), 'album-importer' );
				}
				continue;
			}

			$links = array_merge( $links, self::filter_links( $page_body, isset( $cats['item_link_pattern'] ) ? $cats['item_link_pattern'] : '', $category ) );
		}

		// 分类页里每册通常出现多次（缩略图 + 标题 + 多处引用），去重后才是真实册数。
		return array_values( array_unique( $links ) );
	}

	/**
	 * 从分类页 HTML 里探测最后一页的页码。
	 *
	 * 做法：找 `/category/<slug>/page/N/` 形式的最大 N。找不到就返回 1（只抓第一页）。
	 *
	 * @param string $body     第一页 HTML。
	 * @param string $first    第一页 URL。
	 * @param string $page_tpl  分页 URL 模板。
	 * @param array  $def      源站定义。
	 * @return int
	 */
	private static function detect_last_page( $body, $first, $page_tpl, $def ) {
		$cats = isset( $def['categories'] ) ? $def['categories'] : array();
		$slug = '';

		if ( preg_match( '#\{slug\}#', $page_tpl, $m ) ) {
			// 从模板反推 slug 占位在 URL 里的实际取值：从第一页 URL 里切。
			$parts = wp_parse_url( $first );
			if ( ! empty( $parts['path'] ) && preg_match( '#/category/([^/]+)/#', $parts['path'], $sm ) ) {
				$slug = $sm[1];
			}
		}

		if ( '' === $slug ) {
			return 1;
		}

		$pattern = '#/category/' . preg_quote( $slug, '#' ) . '/page/(\d+)/#i';

		if ( ! preg_match_all( $pattern, (string) $body, $m ) ) {
			return 1;
		}

		$pages = array_map( 'intval', $m[1] );

		return $pages ? max( $pages ) : 1;
	}

	/**
	 * 从一页 HTML 里挑出属于该分类的图册链接。
	 *
	 * @param string $body     HTML。
	 * @param string $pattern  链接正则。
	 * @param string $category 分类 slug，用来过滤不属于该分类的链接。
	 * @return array
	 */
	private static function filter_links( $body, $pattern, $category ) {
		if ( '' === $pattern ) {
			return array();
		}

		if ( ! preg_match_all( $pattern, (string) $body, $m ) ) {
			return array();
		}

		$out = array();

		foreach ( $m[0] as $link ) {
			$link = html_entity_decode( $link, ENT_QUOTES, 'UTF-8' );

			// 排除分类页自身、feed、wp-content、wp-admin、分页链接。
			if ( preg_match( '#/(category|feed|wp-content|wp-admin|wp-json|author|comments|tag)/#i', $link ) ) {
				continue;
			}
			// 分页链接。
			if ( preg_match( '#/page/\d+/$#', $link ) ) {
				continue;
			}

			/*
			 * 分类归属判定：必须看**路径**而不是整个 URL。
			 * 实测踩过：`https://xiuren.biz/youmi-vol-1186-xxx/` 整串以 `https` 开头，
			 * 用 stripos($link, $category) === 0 判前缀会把**全部**真实图册链接误杀，
			 * 表现为「分类页取链接返回 0 条」。所以先剥到 path 再比。
			 */
			if ( '' !== $category ) {
				$path = (string) wp_parse_url( $link, PHP_URL_PATH );

				if ( 0 !== stripos( ltrim( $path, '/' ), rtrim( $category, '-' ) ) ) {
					continue;
				}
			}

			$out[] = $link;
		}

		return $out;
	}

	/**
	 * 抓一册的完整数据。
	 *
	 * @param array $def     源站定义。
	 * @param string $url     图册页 URL。
	 * @return array|WP_Error {
	 *     @type string $title   标题
	 *     @type string $number  编号
	 *     @type string $model   模特名
	 *     @type array  $images  图片 URL 数组
	 *     @type int    $count   图片数
	 *     @type string $date    日期（Ymd）
	 *     @type string $url     源页URL
	 * }
	 */
	public static function fetch_album( $def, $url ) {
		$body = self::http_get( $def, $url );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$fields = isset( $def['fields'] ) ? $def['fields'] : array();
		$title  = self::extract_title( $body, isset( $fields['title'] ) ? $fields['title'] : array() );

		$images = self::extract_images( $body, isset( $fields['images'] ) ? $fields['images'] : array() );

		return array(
			'title'  => $title,
			'number' => self::extract_number( $title, isset( $fields['number'] ) ? $fields['number'] : array() ),
			'model'  => self::extract_model( $title, isset( $fields['model'] ) ? $fields['model'] : array() ),
			'images' => $images,
			'count'  => count( $images ),
			'date'   => self::extract_date( $body, $images, isset( $fields['date'] ) ? $fields['date'] : array() ),
			'url'    => $url,
		);
	}

	/**
	 * 抽标题：og:title 优先，退回 <title>。
	 *
	 * @param string $body  HTML。
	 * @param array  $conf  字段配置。
	 * @return string
	 */
	private static function extract_title( $body, $conf ) {
		if ( ! empty( $conf['og_title'] ) && preg_match( $conf['og_title'], $body, $m ) ) {
			return trim( $m[1] );
		}

		if ( ! empty( $conf['title_tag'] ) && preg_match( $conf['title_tag'], $body, $m ) ) {
			$title = trim( $m[1] );

			if ( ! empty( $conf['title_tag_suffix'] ) ) {
				$title = str_replace( (string) $conf['title_tag_suffix'], '', $title );
			}

			return trim( $title );
		}

		return '';
	}

	/**
	 * 抽编号。
	 *
	 * @param string $title 标题。
	 * @param array  $conf  字段配置。
	 * @return string
	 */
	private static function extract_number( $title, $conf ) {
		foreach ( (array) ( $conf['patterns'] ?? array() ) as $pattern ) {
			if ( preg_match( $pattern, $title, $m ) ) {
				return (string) $m[1];
			}
		}

		return '';
	}

	/**
	 * 抽模特名：标题去掉品牌前缀与编号后的残余。
	 *
	 * @param string $title 标题。
	 * @param array  $conf  字段配置。
	 * @return string
	 */
	private static function extract_model( $title, $conf ) {
		$model = $title;

		foreach ( (array) ( $conf['strip_patterns'] ?? array() ) as $pattern ) {
			$model = preg_replace( $pattern, ' ', $model );
		}

		$trim = (string) ( $conf['trim_chars'] ?? ' -_|' );

		return trim( preg_replace( '/[' . preg_quote( $trim, '/' ) . ']+/u', ' ', (string) $model ) );
	}

	/**
	 * 抽图片 URL 列表。
	 *
	 * 先用 img_pattern 挑出「像内容图」的标签（靠 wp-image-N 判定），
	 * 再从标签里取 src，最后按 exclude 规则过滤并去重。
	 *
	 * @param string $body HTML。
	 * @param array  $conf 字段配置。
	 * @return array
	 */
	private static function extract_images( $body, $conf ) {
		$img_re   = (string) ( $conf['img_pattern'] ?? '' );
		$src_re   = (string) ( $conf['src_pattern'] ?? '' );
		$excludes = (array) ( $conf['exclude_url_patterns'] ?? array() );
		$dedupe   = ! empty( $conf['dedupe'] );

		if ( '' === $img_re || '' === $src_re ) {
			return array();
		}

		if ( ! preg_match_all( $img_re, $body, $tags ) ) {
			return array();
		}

		$urls = array();

		foreach ( $tags[0] as $tag ) {
			if ( ! preg_match( $src_re, $tag, $m ) ) {
				continue;
			}

			$url = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );

			$skip = false;

			foreach ( $excludes as $pattern ) {
				if ( '' !== $pattern && false !== stripos( $url, $pattern ) ) {
					$skip = true;
					break;
				}
			}

			if ( ! $skip ) {
				$urls[] = $url;
			}
		}

		return $dedupe ? array_values( array_unique( $urls ) ) : $urls;
	}

	/**
	 * 抽日期。
	 *
	 * @param string $body   HTML。
	 * @param array  $images 已抽出的图片 URL（用它的 uploads 路径推年月）。
	 * @param array  $conf   字段配置。
	 * @return string Ymd 形式；抽不到返回空串。
	 */
	private static function extract_date( $body, $images, $conf ) {
		$path_re = (string) ( $conf['uploads_path_pattern'] ?? '' );
		$meta_re = (string) ( $conf['fallback_page_meta'] ?? '' );

		if ( '' !== $path_re && ! empty( $images ) && preg_match( $path_re, $images[0], $m ) ) {
			return $m[1] . $m[2] . '01';
		}

		if ( '' !== $meta_re && preg_match( $meta_re, $body, $m ) ) {
			$raw = strtotime( $m[1] );

			if ( $raw ) {
				return gmdate( 'Ymd', $raw );
			}
		}

		return '';
	}

	/**
	 * 展开模板里的 {placeholder}。
	 *
	 * @param string $template      模板串。
	 * @param array  $replacements  值映射。
	 * @return string
	 */
	public static function expand_template( $template, $replacements ) {
		$search  = array();
		$replace = array();

		foreach ( $replacements as $key => $value ) {
			$search[]  = '{' . $key . '}';
			$replace[] = (string) $value;
		}

		return str_replace( $search, $replace, (string) $template );
	}

	/**
	 * 按分类 + 编号区间构造图册页 URL。
	 *
	 * @param array  $def     源站定义。
	 * @param string $prefix  分类前缀（对应 album.prefixes 的键，如youmi）。
	 * @param string $number  编号。
	 * @param string $model  模特名（可空；URL 构造不必需）。
	 * @return string
	 */
	public static function album_url( $def, $prefix, $number, $model = '' ) {
		$album = isset( $def['album'] ) ? $def['album'] : array();

		$slug = isset( $album['prefixes'][ $prefix ] ) ? $album['prefixes'][ $prefix ] : $prefix;

		$base = self::expand_template(
			$album['url_template'] ?? '{base}/{prefix}-vol-{number}/',
			array(
				'base'   => $def['base_url'],
				'prefix' => $slug,
				'number' => $number,
			)
		);

		return $base;
	}
}
