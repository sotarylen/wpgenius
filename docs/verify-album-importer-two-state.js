/**
 * album-importer「两态视图 + 进度 ETA」真实浏览器验证
 *
 * 为什么需要它：静态检查（php -l / node --check / phpcs）只能证明「标记在、函数名对」，
 * 证明不了「点 Scan 真的换屏、点 Change folder 真的回得来、导入中真的冻结、ETA 跑完真的消失」。
 * 这两态是 JS 维护的状态机，且有一个致命失败模式——**没有出口就再也换不了目录**，
 * 所以必须真跑一遍。
 *
 * 做法：用真实渲染出来的 views/tab-import.php 片段 + 真实 core.css / admin.css /
 * album-importer.js，只把 `$.ajax` 打桩（file:// 下真发请求必挂），其余全走真实代码。
 *
 * 跑法（必须带 NODE_PATH；本机没有 timeout 命令，硬超时得自己 sleep + kill -9）：
 *
 *   cd /Users/sotary/Sites/web/wp-content/plugins/wpgenius
 *   NODE_PATH=/Users/sotary/.workbuddy/binaries/node/workspace/node_modules \
 *     /Users/sotary/.workbuddy/binaries/node/versions/22.22.2-6/bin/node \
 *     docs/verify-album-importer-two-state.js
 *
 * 前置：php_wp 容器在跑（脚本自己会去容器里 dump 一份渲染结果）。
 *
 * ⚠️ 本脚本刻意用 workspace 里的 jQuery **4.0.0** 跑，而站点上跑的是 3.7.1。
 * 这是**故意更严**：jQuery 4 删掉了 `$.trim` 等一堆弃用 API，
 * 「在 4.0 上过」⇒「在 3.7.1 上必然过」。反过来不成立。
 * 踩过的坑：本脚本第一次跑就逮到 `$.trim is not a function`（当时 album-importer.js 里还有一处）。
 */

const puppeteer = require('puppeteer-core');
const { execSync } = require('child_process');
const os = require('os');
const path = require('path');
const fs = require('fs');

const PLUGIN = path.resolve(__dirname, '..');
const CONTAINER = 'php_wp';
const SCAN_PATH = '/mnt/pictures/XIUREN秀人网7001-7500';

function findChrome() {
	const root = path.join(os.homedir(), '.cache/puppeteer/chrome');
	if (fs.existsSync(root)) {
		for (const d of fs.readdirSync(root).sort().reverse()) {
			for (const rel of [
				'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
				'chrome-mac-x64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
			]) {
				const p = path.join(root, d, rel);
				if (fs.existsSync(p)) return p;
			}
		}
	}
	return '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
}

const read = (p) => fs.readFileSync(p, 'utf8');

/** 去容器里现渲染一份 tab-import.php，保证测的是真实 PHP 输出而不是手抄的标记。 */
function dumpMarkup() {
	const php = [
		'<?php',
		"ob_start();",
		"include plugin_dir_path( WP_GENIUS_FILE ) . 'includes/modules/album-importer/views/tab-import.php';",
		"file_put_contents( '/tmp/w2p-tab.html', ob_get_clean() );",
		"echo 'ok';",
	].join('\n');

	execSync(`docker exec -i ${CONTAINER} sh -c 'cat > /tmp/w2p-dump-tab.php'`, { input: php });
	execSync(`docker exec ${CONTAINER} sh -c 'cd web && wp eval-file /tmp/w2p-dump-tab.php'`, {
		stdio: 'ignore',
	});
	return execSync(`docker exec ${CONTAINER} cat /tmp/w2p-tab.html`, { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
}

const jquery = read('/Users/sotary/.workbuddy/binaries/node/workspace/node_modules/jquery/dist/jquery.js');
const coreCss = read(path.join(PLUGIN, 'assets/css/core.css'));
const adminCss = read(path.join(PLUGIN, 'includes/modules/album-importer/assets/css/admin.css'));
const appJs = read(path.join(PLUGIN, 'includes/modules/album-importer/assets/js/album-importer.js'));
const markup = dumpMarkup();

/** 桩：所有接口都是假的，但 action 逐次记下来，方便断言「确实打到了这条接口」。 */
const stub = `
window.__actions = [];
window.w2p = { toast: function () {}, confirm: function (msg, cb) { window.__confirmed = msg; cb(); } };
window.w2pAlbumParams = { ajaxUrl: '/fake', nonce: 'x', browseRoot: '/mnt/pictures', i18n: {} };
(function ($) {
	var totals = {};
	var nextId = 900;
	function row(dirname, count) {
		return {
			dirname: dirname, title: dirname, number: '101', date_display: '2026.10.01',
			image_count: count, models: [], models_new: [], models_desc: [],
			studio: 'Studio', studio_term: null, warnings: [],
			existing_id: 0, existing_state: '',
			abs_path: '/mnt/pictures/' + dirname,
			structural: false, suspected_collection: false, ambiguous_layers: false, too_large: false
		};
	}
	$.ajax = function (opts) {
		var d = $.Deferred();
		var data = (opts && opts.data) || {};
		var action = data.action;
		window.__actions.push(action);
		setTimeout(function () {
			if (action === 'w2p_album_browse') {
				var p = data.path || '';
				var inSub = p !== '';
				d.resolve({ success: true, data: {
					path: inSub ? p : '/mnt/pictures',
					parent: inSub ? '/mnt/pictures' : '',
					root: '/mnt/pictures',
					scope: 'collection',
					subdirs: inSub ? [] : [{ path: '${SCAN_PATH}', name: 'XIUREN秀人网7001-7500' }]
				} });
				return;
			}
			if (action === 'w2p_album_scan') {
				d.resolve({ success: true, data: {
					path: data.path, scope: 'collection', total: 2,
					rows: [ row('set-a', 10), row('set-b', 25) ]
				} });
				return;
			}
			if (action === 'w2p_album_create') {
				var id = ++nextId;
				totals[id] = data.abs_path.indexOf('set-b') >= 0 ? 25 : 10;
				d.resolve({ success: true, data: { album_id: id, src_dir: data.abs_path, total: totals[id] } });
				return;
			}
			if (action === 'w2p_album_import_batch') {
				var id = data.album_id;
				var total = totals[id] || 10;
				var off = Math.min(total, (parseInt(data.w2p_offset, 10) || 0) + 5);
				var done = off >= total;
				d.resolve({ success: true, data: {
					album_id: id, total: total, processed: 5, next_offset: off, done: done, failed: [],
					finalized: done ? { move: { moved: true, path: '/mnt/pictures/_已导入/x' } } : null,
					timing: { elapsed_ms: 5000, per_image_ms: 1000 }
				} });
				return;
			}
			d.resolve({ success: true, data: {} });
		}, 25);
		return d.promise();
	};
})(jQuery);
`;

const pageHtml = `<!DOCTYPE html><html><head><meta charset="utf-8">
<style>${coreCss}\n${adminCss}</style>
<style>body{font-family:sans-serif;margin:20px;} .w2p-wrapper{max-width:1400px;}</style>
</head><body>
${markup}
<script>${jquery}</script>
<script>${stub}</script>
<script>${appJs}</script>
</body></html>`;

const results = [];
const chk = (label, ok, extra) =>
	results.push({ label, ok: !!ok, extra: extra === undefined ? '' : String(extra) });

(async () => {
	const browser = await puppeteer.launch({
		executablePath: findChrome(),
		headless: true,
		protocolTimeout: 20000,
		args: ['--no-sandbox', '--disable-gpu'],
	});
	const page = await browser.newPage();
	await page.setViewport({ width: 1500, height: 1000 });
	page.on('pageerror', (e) => chk('PAGE ERROR: ' + e.message, false));

	await page.setContent(pageHtml, { waitUntil: 'load' });
	const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
	const snap = () =>
		page.evaluate(() => {
			const vis = (id) => {
				const el = document.getElementById(id);
				return !!el && el.offsetParent !== null;
			};
			const el = (id) => document.getElementById(id);
			return {
				pickerVisible: vis('w2p-album-picker'),
				resultsVisible: vis('w2p-album-results'),
				pickerHiddenAttr: el('w2p-album-picker').hasAttribute('hidden'),
				resultsHiddenAttr: el('w2p-album-results').hasAttribute('hidden'),
				scanVisible: vis('w2p-album-scan-btn'),
				changeVisible: vis('w2p-album-change-btn'),
				changeDisabled: el('w2p-album-change-btn').disabled,
				pathValue: el('w2p-album-path').value,
				upDisabled: el('w2p-album-up-btn').disabled,
				resultsPath: el('w2p-album-results-path').textContent,
				rowCount: document.querySelectorAll('#w2p-album-rows .w2p-album-row').length,
				checkedCount: document.querySelectorAll('#w2p-album-rows .w2p-album-row-check:checked:not(:disabled)').length,
				importDisabled: el('w2p-album-import-btn').disabled,
				summary: el('w2p-album-scan-summary').textContent,
				progressVisible: vis('w2p-album-progress'),
				progressCount: el('w2p-album-progress-count').textContent,
				progressStatus: el('w2p-album-progress-status').textContent,
				emptyVisible: vis('w2p-album-empty'),
				scanBtnGlobal: document.querySelectorAll('#w2p-album-scan-btn').length,
				actions: window.__actions.slice(),
			};
		});

	/* ---------- 态 1：刚打开 ---------- */
	await sleep(120);
	let s = await snap();
	chk('初始：目录选择器可见', s.pickerVisible);
	chk('初始：结果区不可见', !s.resultsVisible);
	chk('初始：结果区带 hidden 属性', s.resultsHiddenAttr);
	chk('初始：Scan 按钮可见（能进第二态）', s.scanVisible);
	chk('初始：Change folder 不可见', !s.changeVisible);
	chk('初始：结果表 0 行', s.rowCount === 0, s.rowCount);
	chk('初始：没有重复的 Scan 按钮', s.scanBtnGlobal === 1, s.scanBtnGlobal);
	chk('初始：已经向 browse 接口要过一层子目录', s.actions.indexOf('w2p_album_browse') >= 0, s.actions.join(','));

	/* ---------- 下钻一层（顺带验 browse → 路径框 → Scan 这条链） ---------- */
	await page.evaluate(() => document.querySelector('.w2p-album-dir-item').click());
	await sleep(90);
	s = await snap();
	chk('下钻后：路径框被填成了子目录', s.pathValue === SCAN_PATH, s.pathValue);
	chk('下钻后：Up 按钮解禁（有上一级可回）', !s.upDisabled);

	/* ---------- 点 Scan → 态 2 ---------- */
	await page.evaluate(() => document.getElementById('w2p-album-scan-btn').click());
	await sleep(120);
	s = await snap();
	chk('扫描后：结果区可见', s.resultsVisible);
	chk('扫描后：目录选择器不可见', !s.pickerVisible);
	chk('扫描后：选择器带 hidden 属性', s.pickerHiddenAttr);
	chk('扫描后：Scan 按钮随之不可见', !s.scanVisible);
	chk('扫描后：Change folder 可见（有回去的路）', s.changeVisible);
	chk('扫描后：结果路径回显正确', s.resultsPath === SCAN_PATH, s.resultsPath);
	chk('扫描后：渲染出 2 行', s.rowCount === 2, s.rowCount);
	chk('扫描后：2 行默认都勾上（都是 New）', s.checkedCount === 2, s.checkedCount);
	chk('扫描后：导入按钮可用', !s.importDisabled);
	chk('扫描后：概要有文案', s.summary.length > 0, s.summary);
	chk('扫描后：空列表提示不显示', !s.emptyVisible);
	chk('扫描后：确实打了 scan 接口', s.actions.indexOf('w2p_album_scan') >= 0);

	/* ---------- 点 Change folder → 回态 1 ---------- */
	await page.evaluate(() => document.getElementById('w2p-album-change-btn').click());
	await sleep(60);
	s = await snap();
	chk('回退：目录选择器又可见', s.pickerVisible);
	chk('回退：结果区又不可见', !s.resultsVisible);
	chk('回退：Scan 按钮又可见', s.scanVisible);
	chk('回退：列表内容保留（没被清掉）', s.rowCount === 2, s.rowCount);

	/* ---------- 再进态 2，跑一次导入，验冻结与 ETA ---------- */
	await page.evaluate(() => document.getElementById('w2p-album-scan-btn').click());
	await sleep(120);
	s = await snap();
	chk('二次扫描：又回到态 2 且 2 行', s.resultsVisible && s.rowCount === 2, s.rowCount);

	await page.evaluate(() => document.getElementById('w2p-album-import-btn').click());
	await sleep(90); // 中段：set-a(10) 已完、set-b(25) 进行中
	s = await snap();
	chk('导入中：进度条显示出来', s.progressVisible);
	chk('导入中：Change folder 被禁用（不让中途换目录）', s.changeDisabled, s.changeDisabled);
	chk('导入中：左侧是图集口径', /Sets:\s*\d+\s*\/\s*2/.test(s.progressStatus), s.progressStatus);
	chk('导入中：右侧出现剩余时间估算', /About \d+ (s|min) left/.test(s.progressCount), s.progressCount);

	await sleep(900);
	s = await snap();
	chk('导完：Change folder 解禁', !s.changeDisabled);
	chk('导完：导入按钮变灰（勾选已清空）', s.importDisabled);
	chk('导完：剩余时间不再显示（跑完了就不该再报）', s.progressCount.indexOf('left') < 0, s.progressCount);
	chk('导完：进度是 2 / 2', /Sets:\s*2\s*\/\s*2/.test(s.progressStatus), s.progressStatus);
	chk(
		'导完：确实走了 create + batch 两条接口',
		s.actions.indexOf('w2p_album_create') >= 0 && s.actions.indexOf('w2p_album_import_batch') >= 0
	);

	await browser.close();

	let pass = 0;
	let fail = 0;
	for (const r of results) {
		if (r.ok) {
			pass++;
			console.log('  [PASS] ' + r.label);
		} else {
			fail++;
			console.log('  [FAIL] ' + r.label + (r.extra ? '  << ' + r.extra : ''));
		}
	}
	console.log('----------------------------------------');
	console.log('PASS ' + pass + ' / FAIL ' + fail);
	console.log(fail > 0 ? 'RESULT: FAILED' : 'RESULT: ALL PASSED');
	process.exit(fail > 0 ? 1 : 0);
})().catch((e) => {
	console.error('HARNESS ERROR: ' + e.message);
	process.exit(2);
});
