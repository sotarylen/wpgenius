<?php
/**
 * Album Importer — Bulk Rename View
 *
 * 服务端只渲染骨架（工作室下拉 + 模板输入 + 工具条 + 表格结构 + 模板节点），
 * 列表数据、预览对照、批量落库都由 JS 走 Ajax 填充——
 * 打开设置页不该先跑一次可能很慢的查询（单个工作室最多 1600+ 篇）。
 *
 * 表头比导入页多一列 **New Title**：批量改名是破坏性操作，
 * 必须让「改完长什么样」在点下按钮之前就摆在眼前。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$rename_variables  = W2P_Album_Renamer::variable_map();
$rename_has_backup = W2P_Album_Renamer::has_backup();
?>
<div id="w2p-album-renamer" class="w2p-wrapper">

	<div class="w2p-album-rename-intro w2p-env-card">
		<h4 class="w2p-env-card-title">
			<i class="fa-solid fa-file-signature"></i>
			<?php esc_html_e( 'Bulk Rename', 'wp-genius' ); ?>
		</h4>
		<p class="w2p-album-rename-hint">
			<?php esc_html_e( 'Pick a studio, load its albums, then rebuild the titles from a template — or normalize one single part of the existing titles. Nothing is written until you click Apply.', 'wp-genius' ); ?>
		</p>
	</div>

	<!-- 工作室筛选 + 命名模板 -->
	<div class="w2p-album-rename-controls">
		<div class="w2p-album-rename-field">
			<label for="w2p-album-rename-studio"><?php esc_html_e( 'Studio', 'wp-genius' ); ?></label>
			<select id="w2p-album-rename-studio" class="w2p-album-rename-studio">
				<option value="0"><?php esc_html_e( '— All studios —', 'wp-genius' ); ?></option>
			</select>
		</div>

		<div class="w2p-album-rename-field w2p-album-rename-field--grow">
			<label for="w2p-album-rename-tpl"><?php esc_html_e( 'Title Template', 'wp-genius' ); ?></label>
			<input
				type="text"
				id="w2p-album-rename-tpl"
				class="w2p-album-rename-tpl"
				value="{工作室} {发布日期} {编号} {模特} {图片数}"
				spellcheck="false"
				autocomplete="off"
			>
			<p class="w2p-album-rename-tplhint">
				<?php esc_html_e( 'Click a variable below to insert it. Keep {标题} to append something without losing the current name.', 'wp-genius' ); ?>
			</p>
		</div>
	</div>

	<!-- 变量按钮：JS 只读 P.variables 的 key 来生成，这里给出服务端兜底 -->
	<div class="w2p-album-rename-vars">
		<?php foreach ( $rename_variables as $rename_var => $rename_desc ) : ?>
			<button
				type="button"
				class="w2p-album-rename-var"
				data-var="<?php echo esc_attr( $rename_var ); ?>"
				title="<?php echo esc_attr( $rename_desc ); ?>"
			><?php echo esc_html( $rename_var ); ?></button>
		<?php endforeach; ?>
	</div>

	<!-- 局部格式化工具条 -->
	<div class="w2p-album-rename-patch">
		<label for="w2p-album-rename-patch-key"><?php esc_html_e( 'Normalize one part only', 'wp-genius' ); ?></label>
		<select id="w2p-album-rename-patch-key" class="w2p-album-rename-patchkey">
			<?php
			/*
			 * 只列「能安全局部替换」的变量。
			 *
			 * {模特} 与 {图片数} 刻意不提供局部格式化：
			 *  · 模特：一个标题里可能有多个模特，换掉任意一个都会错位；
			 *  · 图片数：站上既有写法五花八门（`87P` / `[87]` / `87 张` / `131P`），
			 *    没有任何一条规则能可靠认出「哪一段是图片数」，猜边界必然改坏。
			 * 这两项要用就走上面的模板模式——模板是整体重建，不依赖猜测旧值。
			 */
			$patchable = array( '{工作室}', '{发布日期}', '{编号}' );
			?>
			<?php foreach ( $patchable as $rename_var ) : ?>
				<option value="<?php echo esc_attr( $rename_var ); ?>">
					<?php echo esc_html( $rename_var . ' — ' . $rename_variables[ $rename_var ] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<button type="button" id="w2p-album-rename-patch-btn" class="w2p-btn w2p-btn-secondary" disabled>
			<i class="fa-solid fa-wand-magic-sparkles"></i> <?php esc_html_e( 'Preview Patch', 'wp-genius' ); ?>
		</button>
		<p class="w2p-album-rename-hint">
			<?php esc_html_e( 'Keeps the rest of each title untouched: swaps the existing studio / date / serial segment for the canonical value. Titles where that segment cannot be recognized are reported and left alone — they are never guessed at.', 'wp-genius' ); ?>
		</p>
	</div>

	<!-- 工具条 -->
	<div class="w2p-album-rename-toolbar">
		<label class="w2p-album-check-all-label">
			<input type="checkbox" id="w2p-album-rename-check-all" disabled>
			<?php esc_html_e( 'Select all loaded', 'wp-genius' ); ?>
		</label>
		<button type="button" id="w2p-album-rename-load-btn" class="w2p-btn w2p-btn-secondary">
			<i class="fa-solid fa-magnifying-glass"></i> <?php esc_html_e( 'Load Albums', 'wp-genius' ); ?>
		</button>
		<button type="button" id="w2p-album-rename-loadmore-btn" class="w2p-btn w2p-btn-secondary" hidden>
			<i class="fa-solid fa-arrow-down-long"></i> <?php esc_html_e( 'Load More', 'wp-genius' ); ?>
		</button>
		<span id="w2p-album-rename-summary" class="w2p-album-summary"></span>
		<span class="w2p-album-toolbar-spacer"></span>
		<button type="button" id="w2p-album-rename-recalc-btn" class="w2p-btn w2p-btn-warning" disabled>
			<i class="fa-solid fa-calculator"></i> <?php esc_html_e( 'Recalc Image Count', 'wp-genius' ); ?>
		</button>
		<button type="button" id="w2p-album-rename-preview-btn" class="w2p-btn w2p-btn-primary" disabled>
			<i class="fa-solid fa-eye"></i> <?php esc_html_e( 'Preview Rename', 'wp-genius' ); ?>
		</button>
		<button type="button" id="w2p-album-rename-apply-btn" class="w2p-btn w2p-btn-success" disabled>
			<i class="fa-solid fa-circle-check"></i> <?php esc_html_e( 'Apply', 'wp-genius' ); ?>
		</button>
		<button type="button" id="w2p-album-rename-undo-btn" class="w2p-btn w2p-btn-secondary" <?php disabled( ! $rename_has_backup ); ?>>
			<i class="fa-solid fa-rotate-left"></i> <?php esc_html_e( 'Undo', 'wp-genius' ); ?>
		</button>
	</div>

	<!-- 进度 -->
	<div id="w2p-album-rename-progress" class="w2p-album-progress" hidden>
		<div class="w2p-album-progress-info">
			<span id="w2p-album-rename-progress-status"></span>
			<span id="w2p-album-rename-progress-count"></span>
		</div>
		<div class="w2p-album-progress-bg">
			<div id="w2p-album-rename-progress-bar" class="w2p-album-progress-fill"></div>
		</div>
	</div>

	<!-- 列表 -->
	<div class="w2p-album-table-wrap">
		<table class="w2p-album-table w2p-album-rename-table">
			<thead>
				<tr>
					<th class="w2p-album-col-check"></th>
					<th class="w2p-album-col-narrow"><?php esc_html_e( 'ID', 'wp-genius' ); ?></th>
					<th class="w2p-album-rename-col-title"><?php esc_html_e( 'Current Title', 'wp-genius' ); ?></th>
					<th class="w2p-album-col-studio"><?php esc_html_e( 'Studio', 'wp-genius' ); ?></th>
					<th class="w2p-album-col-models"><?php esc_html_e( 'Model(s)', 'wp-genius' ); ?></th>
					<th class="w2p-album-col-date"><?php esc_html_e( 'Release', 'wp-genius' ); ?></th>
					<th class="w2p-album-col-narrow"><?php esc_html_e( 'Serial', 'wp-genius' ); ?></th>
					<th class="w2p-album-col-count"><?php esc_html_e( 'Images', 'wp-genius' ); ?></th>
					<th class="w2p-album-rename-col-new"><?php esc_html_e( 'New Title', 'wp-genius' ); ?></th>
				</tr>
			</thead>
			<tbody id="w2p-album-rename-rows"></tbody>
		</table>
	</div>

	<p id="w2p-album-rename-empty" class="w2p-album-empty">
		<?php esc_html_e( 'Pick a studio above, then click "Load Albums".', 'wp-genius' ); ?>
	</p>

	<!-- 模板：JS 只克隆节点，不拼 HTML 字符串 -->
	<template id="w2p-album-rename-row-tpl">
		<tr class="w2p-album-row">
			<td class="w2p-album-col-check"><input type="checkbox" class="w2p-album-rename-check"></td>
			<td class="w2p-album-cell-id"></td>
			<td class="w2p-album-cell-title"></td>
			<td class="w2p-album-cell-studio"></td>
			<td class="w2p-album-cell-models"></td>
			<td class="w2p-album-cell-date"></td>
			<td class="w2p-album-cell-number"></td>
			<td class="w2p-album-cell-count"></td>
			<td class="w2p-album-cell-newtitle"></td>
		</tr>
	</template>
</div>
