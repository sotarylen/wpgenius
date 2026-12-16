<?php
/**
 * Media URL helpers.
 *
 * Resolves bucket media URLs to attachment IDs without routing every lookup
 * through `attachment_url_to_postid()`.
 *
 * Why this exists: Advanced Media Offloader 4.7.0 hooks
 * `attachment_url_to_postid()` and, on a miss, runs a `LIKE '%/<basename>'`
 * query against `_wp_attached_file`. The leading wildcard defeats the index, so
 * it scans the whole postmeta table (22M rows on the reference site, 20-27s per
 * call). Deriving the relative path from the URL and matching the same column
 * with equality uses the `meta_value` index instead (~3ms).
 *
 * @package WP_Genius
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hosts allowed to resolve `/wp-media/` URLs to local attachments.
 *
 * Site/home hosts plus any CDN/storage aliases added through the
 * `w2p_media_allowed_hosts` filter. Unknown hosts must fall back to the
 * regular resolution chain instead of short-circuiting to a local ID.
 *
 * @return string[] Lowercase hostnames.
 */
function w2p_media_allowed_hosts() {
	$hosts = array();

	foreach ( array( home_url(), site_url() ) as $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = strtolower( $host );
		}
	}

	$hosts = apply_filters( 'w2p_media_allowed_hosts', $hosts );
	if ( ! is_array( $hosts ) ) {
		return array();
	}

	$out = array();
	foreach ( $hosts as $host ) {
		if ( is_string( $host ) && '' !== $host ) {
			$out[] = strtolower( $host );
		}
	}

	return array_values( array_unique( $out ) );
}

/**
 * Resolve a `/wp-media/` bucket URL to its attachment ID.
 *
 * Return contract:
 * - `int > 0`  attachment found.
 * - `0`        the URL points into the bucket but is not a resolvable attachment.
 * - `null`     not a bucket URL (or an unrelated host); the caller should fall
 *              back to `attachment_url_to_postid()` and keep its existing behaviour.
 *
 * Ambiguous matches return 0 rather than a guess: a stored path can belong to
 * more than one attachment, and picking one would delete the wrong file.
 *
 * @param string $url Media URL (absolute, protocol-relative or with a path only).
 * @return int|null Attachment ID, 0 when unresolvable, null when not a local bucket URL.
 */
function w2p_media_url_to_attachment_id( $url ) {
	static $cache = array();

	if ( ! is_string( $url ) || '' === $url ) {
		return null;
	}

	$cache_key = get_current_blog_id() . '|' . $url;
	if ( array_key_exists( $cache_key, $cache ) ) {
		return $cache[ $cache_key ];
	}

	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	$host   = wp_parse_url( $url, PHP_URL_HOST );
	if ( is_string( $scheme ) && '' !== $scheme ) {
		if ( ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			$cache[ $cache_key ] = null;
			return null; // file:, ftp:, data: etc. never denote local bucket attachments.
		}
		if ( ! is_string( $host ) || '' === $host ) {
			$cache[ $cache_key ] = null;
			return null; // http(s) with no host (malformed/file-like) must not pass.
		}
	}
	if ( is_string( $host ) && '' !== $host ) {
		$host = strtolower( $host );
		if ( ! in_array( $host, w2p_media_allowed_hosts(), true ) ) {
			$cache[ $cache_key ] = null;
			return null; // Unrelated domain: leave to core/offloader chain.
		}
	}

	$path = wp_parse_url( $url, PHP_URL_PATH );
	if ( empty( $path ) || ! preg_match( '#/wp-media/(.+)$#i', $path, $matches ) ) {
		// Not a bucket URL: leave it entirely to core and other plugins.
		return null;
	}

	$relative = ltrim( $matches[1], '/' );
	if ( '' === $relative ) {
		return null;
	}

	// Validate percent-encoding upfront: an encoded separator / NUL / backslash
	// must never resolve (even if a literal '%2F' row exists in the database).
	$decoded_segments = array();
	foreach ( explode( '/', $relative ) as $segment ) {
		$decoded = rawurldecode( $segment );
		if ( false !== strpos( $decoded, '/' ) || false !== strpos( $decoded, '\\' ) || false !== strpos( $decoded, "\0" ) ) {
			$cache[ $cache_key ] = 0;
			return 0;
		}
		$decoded_segments[] = $decoded;
	}

	global $wpdb;

	$lookup = static function ( $rel ) use ( $wpdb ) {
		// Match the full relative path with equality so the meta_value index is used.
		// No `advmo_path` condition: the stored path already identifies the file, and
		// requiring that row would skip attachments that are missing it.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta}
				WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s)
				LIMIT 2",
				$rel,
				'/' . $rel
			)
		);
	};

	// 1. Exact match first.
	$ids = $lookup( $relative );
	if ( is_array( $ids ) && 1 === count( $ids ) ) {
		$attachment_id       = (int) $ids[0];
		$cache[ $cache_key ] = $attachment_id;
		return $attachment_id;
	}
	if ( is_array( $ids ) && count( $ids ) > 1 ) {
		$cache[ $cache_key ] = 0; // Ambiguous exact match: never guess.
		return 0;
	}

	// 2. Normalize percent-encoding per path segment (e.g. %E6%B5%B7.jpg ≡ 海.jpg).
	$decoded_relative = implode( '/', $decoded_segments );
	if ( $decoded_relative !== '' && $decoded_relative !== $relative ) {
		$ids = $lookup( $decoded_relative );
		if ( is_array( $ids ) && 1 === count( $ids ) ) {
			$attachment_id       = (int) $ids[0];
			$cache[ $cache_key ] = $attachment_id;
			return $attachment_id;
		}
		if ( is_array( $ids ) && count( $ids ) > 1 ) {
			$cache[ $cache_key ] = 0;
			return 0;
		}
	}

	$cache[ $cache_key ] = 0;

	return 0;
}

/**
 * Short-circuit `attachment_url_to_postid()` for bucket URLs.
 *
 * Returning 0 (rather than null) for a URL that is in the bucket but does not
 * resolve is deliberate: core and the offloader both end up at 0 for those URLs
 * anyway, and returning null would let the offloader run its whole-table
 * `LIKE '%/<basename>'` scan. Returning null is therefore reserved for URLs that
 * are not ours, so core keeps handling them exactly as before.
 *
 * Hooked at priority 5 to run before the offloader's own filter.
 *
 * @param int|null $post_id Short-circuit value from earlier filters; null means "keep looking".
 * @param string   $url     The URL being looked up.
 * @return int|null Attachment ID / 0 for a definitively-unresolvable bucket URL, null to continue.
 */
function w2p_filter_pre_attachment_url_to_postid( $post_id, $url ) {
	if ( null !== $post_id ) {
		return $post_id;
	}

	$attachment_id = w2p_media_url_to_attachment_id( $url );

	return ( null === $attachment_id ) ? null : $attachment_id;
}
add_filter( 'pre_attachment_url_to_postid', 'w2p_filter_pre_attachment_url_to_postid', 5, 2 );
