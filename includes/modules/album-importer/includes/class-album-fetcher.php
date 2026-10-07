<?php
/**
 * Album Fetcher
 *
 * 「套图补齐」：按编号去 xiuren.biz 取一集图的图片 URL，交给编辑页的按钮回填到文章里。
 *
 * 为什么不让浏览器直连 n8n：
 * 本站是 OrbStack 上的自用站，页面走 https://web.sotarylen.com，而 n8n 只监听 http://n8n:5678。
 * 浏览器直连会同时撞上两堵墙——HTTPS 页面发起 HTTP 请求会被「混合内容」拦掉，跨域还要额外处理 CORS。
 * 由 PHP 做同源代理最省事：浏览器 → admin-ajax.php（同源 https）→ n8n webhook（容器内网 http）。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class W2P_Album_Fetcher
 */
class W2P_Album_Fetcher {

	/**
	 * 默认的 n8n webhook 地址。
	 *
	 * 用容器名而不是 localhost：php_wp 与 n8n 同属 lnmp_default 网络，容器名可直接解析。
	 */
	const DEFAULT_WEBHOOK = 'http://n8n:5678/webhook/xiuren-album';

	/**
	 * 默认编号前缀。
	 */
	const DEFAULT_PREFIX = 'XiuRen Vol.';

	/**
	 * 等 n8n 的秒数。源站偶尔很慢，n8n 侧的超时是 30s，这里留出余量。
	 */
	const TIMEOUT = 60;

	/**
	 * 浏览器代抓回传 JSON 的体积上限（字节）。
	 *
	 * 一套图的实际响应含每篇完整正文，20 篇大约几百 KB；8MB 留了十几倍余量。
	 * 上限存在的理由是内存：php_wp 的 FPM 只有 6 个子进程、容器 1GiB，
	 * 一个无上限的 json_decode() 就能把池子打满，表现为全站后台都 502。
	 */
	const MAX_RAW_BYTES = 8388608;

	/**
	 * 取模块设置里的某一项。
	 *
	 * @param string $key     设置键。
	 * @param string $default 缺省值。
	 * @return string
	 */
	private static function setting( $key, $default ) {
		$settings = get_option( 'w2p_settings', array() );
		$value    = isset( $settings[ $key ] ) ? trim( (string) $settings[ $key ] ) : '';
		return '' === $value ? $default : $value;
	}

	/**
	 * n8n webhook 地址（设置页可改）。
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return self::setting( 'album_fetch_webhook', self::DEFAULT_WEBHOOK );
	}

	/**
	 * 默认编号前缀。
	 *
	 * @return string
	 */
	public static function default_prefix() {
		return self::setting( 'album_fetch_prefix', self::DEFAULT_PREFIX );
	}

	/**
	 * 取 ACF 字段键，供前端用 acf.getField() 定位。
	 *
	 * @param string $name 字段名，如 album-count。
	 * @return string 字段键（field_xxxxx）；取不到返回空串。
	 */
	public static function field_key( $name ) {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return '';
		}

		$field = acf_get_field( $name );

		return ( is_array( $field ) && ! empty( $field['key'] ) ) ? (string) $field['key'] : '';
	}

	/**
	 * 读取文章的套图编号。
	 *
	 * @param int $post_id 文章 ID。
	 * @return string
	 */
	public static function get_number( $post_id ) {
		if ( ! function_exists( 'get_field' ) ) {
			return '';
		}

		$value = get_field( 'album-numb', $post_id );

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 调 n8n webhook 抓一套图。
	 *
	 * n8n 侧无论成败都返回 HTTP 200 + JSON，所以这里看的是响应体里的 ok 字段，
	 * 而不是 HTTP 状态码。真正拿不到 JSON 时才当传输层故障处理。
	 *
	 * @param string     $number 套图编号。
	 * @param string     $prefix 编号前缀。
	 * @param array|null $raw    浏览器代抓回来的原始结果；给了就透传给 n8n，n8n 不再自己出网。
	 * @return array|WP_Error 成功返回 n8n 的响应数组。
	 */
	public static function fetch( $number, $prefix, $raw = null ) {
		$number = trim( (string) $number );
		$prefix = trim( (string) $prefix );

		if ( '' === $number ) {
			return new WP_Error( 'w2p_no_number', __( 'Album number is empty.', 'wp-genius' ) );
		}

		$payload = array(
			'number' => $number,
			'prefix' => $prefix,
		);

		// 浏览器代抓的结果原样带过去。它可能不小（一条 20 篇的响应含正文），
		// 但省掉了一次服务端出网，而那条路正是会被阻断的。
		if ( is_array( $raw ) ) {
			$payload['raw'] = $raw;
		}

		$response = wp_remote_post(
			self::webhook_url(),
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'w2p_fetch_unreachable',
				sprintf(
					/* translators: %s: underlying HTTP error message */
					__( 'Could not reach n8n: %s', 'wp-genius' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'w2p_fetch_badjson',
				sprintf(
					/* translators: 1: HTTP status code, 2: beginning of the response body */
					__( 'n8n returned a non-JSON response (HTTP %1$d): %2$s', 'wp-genius' ),
					$code,
					mb_substr( $raw, 0, 200 )
				)
			);
		}

		return $data;
	}
}
