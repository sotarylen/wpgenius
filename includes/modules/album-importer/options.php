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

				// Tab 3: 套图补齐（albums 编辑页按钮要用的 n8n 配置）
				array(
					'title'  => __( 'Fetch', 'wp-genius' ),
					'icon'   => 'fa-solid fa-cloud-arrow-down',
					'fields' => array(
						array(
							'type'    => 'subheading',
							'content' => __( 'Fetch Missing Images (xiuren.biz)', 'wp-genius' ),
						),
						array(
							'type'    => 'content',
							'content' => '<p class="w2p-help">'
								. esc_html__( 'Use the "Fetch images from xiuren.biz" button on the albums edit screen. PHP forwards the request to the n8n webhook below; n8n resolves the image URLs by number, then the frontend appends them to the content and fills in the fields.', 'wp-genius' )
								. '</p>'
								. '<p class="w2p-help">'
								. esc_html__( 'The container name is used rather than localhost because the php and n8n containers share the lnmp_default network and resolve each other by name. A browser cannot call this directly — an HTTPS page may not issue plain HTTP requests — so this same-origin proxy is the only path.', 'wp-genius' )
								. '</p>',
						),
						array(
							'id'      => 'album_fetch_webhook',
							'type'    => 'text',
							'title'   => __( 'n8n Webhook URL', 'wp-genius' ),
							'default' => 'http://n8n:5678/webhook/xiuren-album',
							'desc'    => __( 'Maps to the "xiuren album fetch (webhook)" workflow in n8n. That workflow must be active — only then is the production path /webhook/ instead of /webhook-test/.', 'wp-genius' ),
						),
						array(
							'id'      => 'album_fetch_prefix',
							'type'    => 'text',
							'title'   => __( 'Number Prefix', 'wp-genius' ),
							'default' => 'XiuRen Vol.',
							'desc'    => __( 'Joined with the number to search the source site as "prefix + number". Other series need a different prefix, e.g. XiuRen Extra FW or AIG No.; it can also be overridden on the edit screen.', 'wp-genius' ),
						),
					),
				),
			),
		),
	),
);
