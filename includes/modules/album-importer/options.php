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
							'content' => __( '套图补齐（xiuren.biz）', 'wp-genius' ),
						),
						array(
							'type'    => 'content',
							'content' => '<p class="w2p-help">'
								. esc_html__( '在 albums 编辑页点「从 xiuren.biz 抓取图片」，由 PHP 转发到下面的 n8n webhook；n8n 按编号取回图片地址后，前端把 <img> 追加到正文末尾并回填「数量」「发行」字段。', 'wp-genius' )
								. '</p>'
								. '<p class="w2p-help">'
								. esc_html__( '用容器名而不是 localhost：php 容器与 n8n 同属 lnmp_default 网络，容器名可直接解析；浏览器则因为 HTTPS 页面不能发 HTTP 请求，只能走这一层同源代理。', 'wp-genius' )
								. '</p>',
						),
						array(
							'id'      => 'album_fetch_webhook',
							'type'    => 'text',
							'title'   => __( 'n8n Webhook URL', 'wp-genius' ),
							'default' => 'http://n8n:5678/webhook/xiuren-album',
							'desc'    => __( '对应 n8n 里的「xiuren album fetch (webhook)」工作流；该工作流必须是激活状态，生产地址才是 /webhook/ 而不是 /webhook-test/。', 'wp-genius' ),
						),
						array(
							'id'      => 'album_fetch_prefix',
							'type'    => 'text',
							'title'   => __( '编号前缀', 'wp-genius' ),
							'default' => 'XiuRen Vol.',
							'desc'    => __( '抓取时拼成「前缀 + 编号」去源站搜索。其他系列可改，例如 XiuRen Extra FW 或 AIG No.；编辑页上也能临时改。', 'wp-genius' ),
						),
					),
				),
			),
		),
	),
);
