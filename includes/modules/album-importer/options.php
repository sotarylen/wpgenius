<?php
/**
 * Album Importer Module CSF Configuration
 *
 * 两个工作台：导入（扫盘 → 建图集 → 入库）与批量重命名（按工作室筛 → 改标题 / 重算图数量）。
 *
 * 浏览根不作为设置项——它必须等于 php 容器里的只读挂载点
 * （见 W2P_Album_Importer::BROWSE_ROOT），做成可配置只会多出一个能配错的安全边界。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$module_dir = plugin_dir_path( __FILE__ );

return array(
	'module_id' => 'album-importer',
	'id'        => 'album_importer',
	'title'     => __( 'Album Importer', 'wp-genius' ),
	'icon'      => 'fa-solid fa-images',
	'fields'    => array(
		array(
			'id'   => 'album_importer_tabs',
			'type' => 'tabbed',
			'tabs' => array(
				// Tab 1: 导入工作台
				array(
					'title'  => __( 'Import', 'wp-genius' ),
					'icon'   => 'fa-solid fa-file-import',
					'fields' => array(
						array(
							'type'    => 'content',
							'content' => ( function () use ( $module_dir ) {
								$view_file = $module_dir . 'views/tab-import.php';
								if ( file_exists( $view_file ) ) {
									ob_start();
									include $view_file;
									return ob_get_clean();
								}
								return '<p class="w2p-error">' . esc_html__( 'View file not found: views/tab-import.php', 'wp-genius' ) . '</p>';
							} )(),
						),
					),
				),

				// Tab 2: 批量重命名工作台
				array(
					'title'  => __( 'Bulk Rename', 'wp-genius' ),
					'icon'   => 'fa-solid fa-file-signature',
					'fields' => array(
						array(
							'type'    => 'content',
							'content' => ( function () use ( $module_dir ) {
								$view_file = $module_dir . 'views/tab-rename.php';
								if ( file_exists( $view_file ) ) {
									ob_start();
									include $view_file;
									return ob_get_clean();
								}
								return '<p class="w2p-error">' . esc_html__( 'View file not found: views/tab-rename.php', 'wp-genius' ) . '</p>';
							} )(),
						),
					),
				),
			),
		),
	),
);
