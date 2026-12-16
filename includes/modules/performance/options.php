<?php
/**
 * Performance Module - CSF Options
 *
 * 说明：本模块的字段直接平铺在 w2p_settings 里（与 smtp-mailer 等模块一致），
 * 统一使用 perf_ 前缀，避免与其他模块撞键。
 *
 * 样式复用 assets/css/core.css 的 .w2p-info-box 及其修饰类，不写内联 style。
 *
 * @package WP_Genius
 * @subpackage Modules
 */

if ( ! defined( 'ABSPATH' ) ) {
	die;
}

$w2p_perf_all     = get_option( 'w2p_settings', array() );
$w2p_perf_all     = is_array( $w2p_perf_all ) ? $w2p_perf_all : array();
$w2p_perf_enabled = ! empty( $w2p_perf_all[ W2P_PerformanceModule::OPT_ENABLE ] );
$w2p_perf_locked  = (int) get_option( W2P_PerformanceModule::OPT_LOCKED, 0 );
$w2p_perf_gran    = isset( $w2p_perf_all[ W2P_PerformanceModule::OPT_GRANULARITY ] )
	? (string) $w2p_perf_all[ W2P_PerformanceModule::OPT_GRANULARITY ]
	: 'day';

$w2p_perf_example = '/' . wp_date( 'Y/m/d' ) . ( 'hour' === $w2p_perf_gran ? '/' . wp_date( 'H' ) : '' );

// 状态卡片：只输出 class，样式全部在 core.css。
$w2p_perf_status  = '<div class="w2p-info-box w2p-info-box--stacked">';
$w2p_perf_status .= '<p><strong>' . esc_html__( 'Current status', 'wp-genius' ) . ':</strong> ';
$w2p_perf_status .= $w2p_perf_enabled
	? '<span class="w2p-perf-state w2p-perf-state--on">' . esc_html__( 'Enabled', 'wp-genius' ) . '</span>'
	: '<span class="w2p-perf-state w2p-perf-state--off">' . esc_html__( 'Disabled', 'wp-genius' ) . '</span>';
if ( $w2p_perf_locked ) {
	$w2p_perf_status .= ' <span class="w2p-perf-state w2p-perf-state--locked">' . esc_html__( 'Locked', 'wp-genius' ) . '</span>';
}
$w2p_perf_status .= '</p>';
$w2p_perf_status .= '<p>' . esc_html__( 'Effective path', 'wp-genius' ) . ': <code>'
	. esc_html( $w2p_perf_enabled ? $w2p_perf_example : '/YYYY/MM' ) . '</code></p>';
$w2p_perf_status .= '<p class="w2p-perf-muted">'
	. esc_html__( 'Only new uploads are affected. Existing attachments keep the path stored in the database and will not break if this feature is turned off.', 'wp-genius' )
	. '</p>';
$w2p_perf_status .= '</div>';

return array(
	'module_id' => 'performance',
	'title'     => __( 'Performance', 'wp-genius' ),
	'icon'      => 'fa-solid fa-gauge-high',
	'fields'    => array(

		array(
			'type'    => 'content',
			'content' => '<h3 class="w2p-perf-heading">' . esc_html__( 'Upload directory sharding', 'wp-genius' ) . '</h3>'
				. '<p>' . esc_html__( 'WordPress stores uploads in YYYY/MM folders by default. With a large media library a single month folder can reach millions of entries, which makes delete, scan and backup operations very slow. Sharding writes new uploads to YYYY/MM/DD instead, optionally split by hour.', 'wp-genius' ) . '</p>'
				. $w2p_perf_status,
		),

		array(
			'id'         => 'perf_uploads_shard_enable',
			'type'       => 'switcher',
			'title'      => __( 'Enable upload directory sharding', 'wp-genius' ),
			'subtitle'   => $w2p_perf_locked
				? __( 'Locked. To roll back: deactivate this module, or edit w2p_settings directly.', 'wp-genius' )
				: __( 'Takes effect immediately and cannot be turned off from this page afterwards.', 'wp-genius' ),
			'default'    => false,
			'attributes' => $w2p_perf_locked ? array( 'disabled' => 'disabled' ) : array(),
		),

		array(
			'id'       => 'perf_uploads_shard_granularity',
			'type'     => 'select',
			'title'    => __( 'Shard granularity', 'wp-genius' ),
			'subtitle' => __( 'By day suits most sites. By hour suits bulk imports of hundreds of thousands of files per day.', 'wp-genius' ),
			'options'  => array(
				'day'  => __( 'By day - YYYY/MM/DD', 'wp-genius' ),
				'hour' => __( 'By hour - YYYY/MM/DD/HH', 'wp-genius' ),
			),
			'default'  => 'day',
		),

		array(
			'type'    => 'content',
			'content' => '<div class="w2p-info-box w2p-info-box--stacked w2p-info-box--warn">'
				. '<p><strong>' . esc_html__( 'Relationship with Settings > Media', 'wp-genius' ) . '</strong></p>'
				. '<p>' . esc_html__( 'The "Organize my uploads into month- and year-based folders" checkbox only decides whether to organize uploads. Unchecked keeps a flat folder and this feature stays out of the way. Checked adds DD on top of YYYY/MM. The two settings do not override each other.', 'wp-genius' ) . '</p>'
				. '<p>' . esc_html__( 'For bulk imports, use the w2p_uploads_shard_time or w2p_uploads_shard_subdir filters to spread one batch across folders.', 'wp-genius' ) . '</p>'
				. '</div>',
		),

		array(
			'type'    => 'content',
			'content' => '<div class="w2p-info-box w2p-info-box--stacked w2p-info-box--info">'
				. '<p><strong>' . esc_html__( 'Planned features', 'wp-genius' ) . '</strong></p>'
				. '<p class="w2p-perf-muted">' . esc_html__( 'Image size pruning: remove unused intermediate sizes, derived files only, originals are never touched.', 'wp-genius' ) . '<br>'
				. esc_html__( 'Upload-time compression for oversized originals, with a configurable limit and the original kept as a backup.', 'wp-genius' ) . '</p>'
				. '</div>',
		),
	),
);
