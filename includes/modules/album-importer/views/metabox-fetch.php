<?php
/**
 * 「套图补齐」元框（albums 编辑页侧栏）
 *
 * 由 W2P_AlbumImporterModule::render_fetch_metabox() 引入，作用域内可用：
 *
 * @var string $number 当前文章的套图编号（ACF album-numb），可能为空。
 * @var string $prefix 默认编号前缀。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div id="w2p-album-fetch" class="w2p-album-fetch">

	<p class="w2p-fetch-row">
		<label class="w2p-fetch-label" for="w2p-fetch-number"><?php esc_html_e( 'Number', 'wp-genius' ); ?></label>
		<input type="text" id="w2p-fetch-number" class="w2p-fetch-number"
			value="<?php echo esc_attr( $number ); ?>" placeholder="11319" />
	</p>

	<p class="w2p-fetch-row">
		<label class="w2p-fetch-label" for="w2p-fetch-prefix"><?php esc_html_e( 'Prefix', 'wp-genius' ); ?></label>
		<input type="text" id="w2p-fetch-prefix" class="w2p-fetch-prefix"
			value="<?php echo esc_attr( $prefix ); ?>" />
	</p>

	<p class="w2p-fetch-actions">
		<button type="button" class="button button-primary" id="w2p-fetch-go">
			<?php esc_html_e( 'Fetch images from xiuren.biz', 'wp-genius' ); ?>
		</button>
	</p>

	<div class="w2p-fetch-status" id="w2p-fetch-status" role="status" aria-live="polite"></div>

	<p class="description">
		<?php esc_html_e( 'Images are appended to the end of the content as <img> tags, and the image count field is filled in. Remember to save the post afterwards.', 'wp-genius' ); ?>
	</p>
	<p class="description">
		<?php esc_html_e( 'The release date is never auto-filled: the source site only carries its own re-upload time, not the original release date — measured to differ by up to a month.', 'wp-genius' ); ?>
	</p>

	<?php
	/*
	 * 这条提示必须随输入实时显隐：页面加载时新文章还没有编号，
	 * 若在此处一次性判定并输出，用户手填编号后它会一直挂着（实测踩过）。
	 * 所以先按初始值渲染，之后交给 album-fetcher.js 的 syncWarn() 接管。
	 */
	?>
	<p class="description w2p-fetch-warn" id="w2p-fetch-warn"<?php echo '' === $number ? '' : ' hidden'; ?>>
		<?php esc_html_e( 'The number field is empty. Fill it in before fetching.', 'wp-genius' ); ?>
	</p>

</div>