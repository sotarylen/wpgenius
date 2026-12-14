<?php
/**
 * 生成「修复过的 46 篇」可视化核对页（静态 HTML）。
 *
 * 每行给出：当前封面 vs 应为封面（首图）的缩略图 + 图片数 + 前后台链接。
 * 只读，不改任何数据。
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

global $wpdb;

$rows = $wpdb->get_results(
	"SELECT ID, post_title, post_modified
	 FROM {$wpdb->posts}
	 WHERE post_type = 'albums'
	   AND post_modified BETWEEN '2026-10-18 23:41:00' AND '2026-10-18 23:42:30'
	 ORDER BY ID"
);

$items = array();

foreach ( (array) $rows as $row ) {
	$album_id = (int) $row->ID;

	$studio = (string) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT t.name FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tx ON tx.term_taxonomy_id = tr.term_taxonomy_id AND tx.taxonomy = 'photostudio'
			 INNER JOIN {$wpdb->terms} t ON t.term_id = tx.term_id
			 WHERE tr.object_id = %d LIMIT 1",
			$album_id
		)
	);

	$imgs = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT (LENGTH(post_content) - LENGTH(REPLACE(post_content, '<img', ''))) / 4 FROM {$wpdb->posts} WHERE ID = %d",
			$album_id
		)
	);

	$atts = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment'",
			$album_id
		)
	);

	$first = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment' ORDER BY menu_order ASC, ID ASC LIMIT 1",
			$album_id
		)
	);

	$cover = (int) get_post_thumbnail_id( $album_id );

	$items[] = array(
		'id'        => $album_id,
		'title'     => (string) $row->post_title,
		'studio'    => $studio,
		'imgs'      => $imgs,
		'atts'      => $atts,
		'cover'     => $cover,
		'first'     => $first,
		'ok'        => ( $cover === $first ),
		'cover_img' => $cover ? (string) wp_get_attachment_image_url( $cover, 'thumbnail' ) : '',
		'first_img' => $first ? (string) wp_get_attachment_image_url( $first, 'thumbnail' ) : '',
		'front'     => get_permalink( $album_id ),
		'edit'      => admin_url( 'post.php?post=' . $album_id . '&action=edit' ),
	);
}

usort(
	$items,
	static function ( $a, $b ) {
		if ( $a['ok'] !== $b['ok'] ) {
			return $a['ok'] ? 1 : -1;
		}

		return strcmp( $a['studio'] . $a['id'], $b['studio'] . $b['id'] );
	}
);

$need = count(
	array_filter(
		$items,
		static function ( $item ) {
			return ! $item['ok'];
		}
	)
);

ob_start();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>修复过的图集 · 封面核对</title>
<style>
	body { font: 14px/1.6 -apple-system, "PingFang SC", sans-serif; margin: 24px; color: #1d1d1f; background: #fafafa; }
	h1 { font-size: 20px; margin: 0 0 4px; }
	.sum { color: #666; margin-bottom: 16px; }
	table { border-collapse: collapse; width: 100%; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
	th, td { padding: 8px 10px; border-bottom: 1px solid #eee; text-align: left; vertical-align: middle; }
	th { background: #f2f2f4; font-weight: 600; position: sticky; top: 0; }
	td.num { white-space: nowrap; color: #555; font-variant-numeric: tabular-nums; }
	.title { max-width: 320px; }
	.thumb { width: 64px; height: 64px; object-fit: cover; border-radius: 4px; background: #eee; display: block; }
	.id { color: #999; font-size: 12px; }
	tr.bad { background: #fff8f0; }
	.tag { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; }
	.tag.no { background: #ffe4d6; color: #a63d00; }
	.tag.ok { background: #e2f5e6; color: #1f6b32; }
	a { color: #0b63c5; text-decoration: none; }
	a:hover { text-decoration: underline; }
</style>
</head>
<body>
<h1>修复过的图集 · 封面核对</h1>
<p class="sum">
	共 <?php echo count( $items ); ?> 篇 ·
	封面需调整 <strong><?php echo (int) $need; ?></strong> 篇 ·
	已对齐 <?php echo count( $items ) - $need; ?> 篇<br>
	「当前封面」是页面上现在用的图，「首图」是正文第一张（站点约定封面取它）。
</p>
<table>
	<thead>
		<tr>
			<th>#</th><th>标题</th><th>studio</th><th>图片数</th>
			<th>当前封面</th><th>首图</th><th>状态</th><th>链接</th>
		</tr>
	</thead>
	<tbody>
	<?php foreach ( $items as $i => $item ) : ?>
		<tr class="<?php echo $item['ok'] ? '' : 'bad'; ?>">
			<td class="num"><?php echo (int) ( $i + 1 ); ?></td>
			<td class="title">
				<?php echo esc_html( $item['title'] ); ?><br>
				<span class="id">#<?php echo (int) $item['id']; ?></span>
			</td>
			<td><?php echo esc_html( $item['studio'] ); ?></td>
			<td class="num"><?php echo (int) $item['imgs']; ?> / <?php echo (int) $item['atts']; ?></td>
			<td>
				<?php if ( $item['cover_img'] ) : ?>
					<img class="thumb" src="<?php echo esc_url( $item['cover_img'] ); ?>" alt="">
				<?php endif; ?>
				<span class="id">#<?php echo (int) $item['cover']; ?></span>
			</td>
			<td>
				<?php if ( $item['first_img'] ) : ?>
					<img class="thumb" src="<?php echo esc_url( $item['first_img'] ); ?>" alt="">
				<?php endif; ?>
				<span class="id">#<?php echo (int) $item['first']; ?></span>
			</td>
			<td>
				<span class="tag <?php echo $item['ok'] ? 'ok' : 'no'; ?>"><?php echo $item['ok'] ? '已对齐' : '需调整'; ?></span>
			</td>
			<td class="num">
				<a href="<?php echo esc_url( $item['front'] ); ?>" target="_blank" rel="noopener">前台</a> ·
				<a href="<?php echo esc_url( $item['edit'] ); ?>" target="_blank" rel="noopener">编辑</a>
			</td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
</body>
</html>
<?php
$html = ob_get_clean();

$report_path = __DIR__ . '/album-repaired-2026-10-18.html';
file_put_contents( $report_path, $html );

WP_CLI::log( '共 ' . count( $items ) . " 篇，封面需调整 {$need} 篇" );
WP_CLI::log( "已写入: {$report_path}" );
