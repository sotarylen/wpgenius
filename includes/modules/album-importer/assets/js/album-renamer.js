/**
 * Album Importer — bulk rename workbench
 *
 * 流程：选工作室 → 分页加载 → 勾选 → 预览（模板渲染 / 单变量格式化）→ 应用 → 可撤销。
 *
 * 两条硬约束（都是踩过的坑，不是风格偏好）：
 *
 *  ① **并发保持 1**。FPM 池只有 6 个子进程且容器 1GiB，并发只会把池子占满，
 *     表现是「每一批都失败」。批量一律串行 + 间隔，与导入侧同一结论。
 *  ② **必须先预览再应用**。批量改标题不可逆，前端把新标题渲染进表格的
 *     New Title 列，人看过才点 Apply —— 服务端不提供「直接改」的入口。
 *
 * 模板渲染放在服务端（render_title）算，前端只负责把结果填进表格：
 * 服务端与落库走的是同一份代码，预览和实际结果不可能不一致。
 *
 * @package WP_Genius
 * @subpackage Modules/AlbumImporter
 */
(function ($) {
	'use strict';

	var P = window.w2pAlbumRenameParams || {};
	var i18n = P.i18n || {};

	/** 已加载的行，key 为 post ID。 */
	var rows = {};

	/** 分页状态。 */
	var cursor = 0;
	var hasMore = false;
	var totalCount = 0;
	var loading = false;

	/** 落库进行中标志：落库途中禁掉所有会改 rows 的操作。 */
	var applying = false;

	/** 应用批大小，来自服务端常量。 */
	var BATCH = P.applyBatch || 20;

	/**
	 * 取国际化文案并按顺序替换 %1$s / %2$s / %s 占位符。
	 *
	 * @param {string} key      键。
	 * @param {string} fallback 兜底文案。
	 * @return {string}
	 */
	function t(key, fallback) {
		var args = Array.prototype.slice.call(arguments, 1);
		if (typeof args[0] === 'string') {
			fallback = args.shift();
		} else {
			fallback = '';
		}
		var out = i18n[key] || fallback || key;
		var values = args;

		values.forEach(function (value, index) {
			out = out.replace('%' + (index + 1) + '$s', value);
		});

		return out.replace(/%s/, values.length ? values[0] : '');
	}

	/**
	 * 发 Ajax 请求（自动带 nonce）。
	 *
	 * ⚠️ 载荷里绝不能出现 `offset` 字段。us-core 的 US_Filter_Indexer 挂在 save_post 上，
	 * 会无条件读 $_POST['offset']；带一个 >0 的值过去，它会以为要续跑全站索引
	 * （25 万篇）。本文件一律用 `cursor`。
	 *
	 * @param {Object} data    载荷。
	 * @param {number} timeout 毫秒；0 = 不限时。
	 * @return {jqXHR}
	 */
	function request(data, timeout) {
		return $.ajax({
			url: P.ajaxUrl,
			type: 'POST',
			data: $.extend({ nonce: P.nonce }, data),
			timeout: timeout || 0
		});
	}

	/**
	 * HTML 转义（拼字符串时用；走 textContent 的地方不需要）。
	 *
	 * @param {string} str 原始串。
	 * @return {string}
	 */
	function esc(str) {
		return $('<div>').text(str === undefined || str === null ? '' : String(str)).html();
	}

	/**
	 * 提示。
	 *
	 * @param {string} msg  文案。
	 * @param {string} type 类型。
	 */
	function toast(msg, type) {
		if (window.w2p && typeof window.w2p.toast === 'function') {
			window.w2p.toast(msg, type);
			return;
		}
		window.alert(msg);
	}

	/**
	 * 二次确认。优先用插件自带的模态框，退回原生 confirm。
	 *
	 * @param {string} msg  文案。
	 * @param {Function} onOk 确认后的回调。
	 */
	function confirmThen(msg, onOk) {
		if (window.w2p && typeof window.w2p.confirm === 'function') {
			w2p.confirm(msg, onOk);
			return;
		}
		// eslint-disable-next-line no-alert
		if (window.confirm(msg)) {
			onOk();
		}
	}

	/**
	 * 刷新进度条与按钮可用状态。
	 */
	function refreshControls() {
		var selected = getSelectedRows();
		var count = selected.length;
		var busy = loading || applying;

		$('#w2p-album-rename-check-all').prop('disabled', busy || !hasAnyRow());
		$('#w2p-album-rename-load-btn').prop('disabled', loading);
		$('#w2p-album-rename-loadmore-btn').prop('disabled', busy || !hasMore).prop('hidden', !hasMore);
		$('#w2p-album-rename-studio').prop('disabled', applying);
		$('#w2p-album-rename-recalc-btn').prop('disabled', busy || count === 0);
		$('#w2p-album-rename-preview-btn').prop('disabled', busy || count === 0);
		$('#w2p-album-rename-patch-btn').prop('disabled', busy || count === 0);
		// Apply 只有在「已经算过预览」之后才亮：不能绕过预览直接改标题。
		$('#w2p-album-rename-apply-btn').prop('disabled', busy || count === 0 || !hasPending());
		$('#w2p-album-rename-tpl').prop('disabled', applying);
	}

	/**
	 * 是否已加载任何行。
	 *
	 * @return {boolean}
	 */
	function hasAnyRow() {
		return Object.keys(rows).length > 0;
	}

	/**
	 * 是否有待写入的新标题。
	 *
	 * @return {boolean}
	 */
	function hasPending() {
		return getPending().length > 0;
	}

	/**
	 * 取勾选中的行。
	 *
	 * @return {Array}
	 */
	function getSelectedRows() {
		var out = [];
		$('#w2p-album-rename-rows .w2p-album-rename-check:checked').each(function () {
			var id = parseInt($(this).closest('tr').attr('data-id'), 10);
			if (rows[id]) {
				out.push(rows[id]);
			}
		});
		return out;
	}

	/**
	 * 取勾选且算出了新标题、且新标题与现标题不同的行。
	 *
	 * @return {Array}
	 */
	function getPending() {
		return getSelectedRows().filter(function (row) {
			return row.pending && row.pending !== row.title;
		});
	}

	/**
	 * 设置进度条。
	 *
	 * @param {boolean} visible 是否显示。
	 * @param {string}  status  状态文案。
	 * @param {number}  done    已完成。
	 * @param {number}  all     总数。
	 */
	function setProgress(visible, status, done, all) {
		var $box = $('#w2p-album-rename-progress');
		$box.prop('hidden', !visible);

		if (!visible) {
			return;
		}

		$('#w2p-album-rename-progress-status').text(status || '');
		$('#w2p-album-rename-progress-count').text(all ? done + ' / ' + all : '');

		var pct = all ? Math.min(100, Math.round((done / all) * 100)) : 0;
		$('#w2p-album-rename-progress-bar').css('width', pct + '%');
	}

	/**
	 * 填工作室下拉（数据来自服务端，55 个词条量级无压力）。
	 */
	function renderStudios() {
		var $sel = $('#w2p-album-rename-studio');
		var studios = P.studios || [];

		studios.forEach(function (studio) {
			$sel.append(
				$('<option>')
					.val(studio.id)
					.text(studio.name + ' (' + studio.count + ')')
			);
		});
	}

	/**
	 * 渲染一行。
	 *
	 * @param {Object} row 行数据。
	 */
	function renderRow(row) {
		var tpl = document.getElementById('w2p-album-rename-row-tpl');
		if (!tpl) {
			return;
		}

		var node = tpl.content.firstElementChild.cloneNode(true);
		var $tr = $(node);

		$tr.attr('data-id', row.id);
		$tr.find('.w2p-album-cell-id').text(row.id);
		$tr.find('.w2p-album-cell-title').text(row.title).attr('title', row.title);
		$tr.find('.w2p-album-cell-studio').text(row.studio || '—');
		$tr.find('.w2p-album-cell-models').text((row.models || []).join(', ') || '—');
		$tr.find('.w2p-album-cell-date').text(row.pub || '—');
		$tr.find('.w2p-album-cell-number').text(row.number || '—');

		// 图数量与存库字段不一致时标黄 —— 这正是「重算图数量」要修的那批。
		var $count = $tr.find('.w2p-album-cell-count').text(row.img_count);
		if (row.stored_cnt !== row.img_count) {
			$count.addClass('w2p-album-rename-count-drift').attr(
				'title',
				'stored: ' + row.stored_cnt + ' / actual: ' + row.img_count
			);
		}

		$tr.find('.w2p-album-cell-newtitle').text(row.pending || '');

		$('#w2p-album-rename-rows').append(node);
	}

	/**
	 * 只更新一行的 New Title 单元格（预览/应用后刷新，避免整表重绘丢失勾选状态）。
	 *
	 * @param {number} id  文章 ID。
	 */
	function refreshRowNewTitle(id) {
		var row = rows[id];
		if (!row) {
			return;
		}
		$('#w2p-album-rename-rows tr[data-id="' + id + '"] .w2p-album-cell-newtitle')
			.text(row.pending || '');
	}

	/**
	 * 载入一页。
	 *
	 * @param {boolean} append 是否追加到现有列表。
	 */
	function loadPage(append) {
		if (loading || applying) {
			return;
		}

		loading = true;
		refreshControls();

		var studio = parseInt($('#w2p-album-rename-studio').val(), 10) || 0;

		if (!append) {
			cursor = 0;
			rows = {};
			$('#w2p-album-rename-rows').empty();
		}

		$('#w2p-album-rename-summary').text(t('loading'));

		request({
			action: 'w2p_album_rename_list',
			studio: studio,
			cursor: cursor,
			limit: 200
		})
			.done(function (res) {
				if (!res || !res.success) {
					toast((res && res.data) || t('loadFailed'), 'error');
					return;
				}

				var data = res.data;
				(data.rows || []).forEach(function (row) {
					rows[row.id] = row;
					renderRow(row);
				});

				cursor = data.last_id || 0;
				hasMore = !!data.has_more;
				totalCount = data.total || 0;

				$('#w2p-album-rename-summary').text(
					t('loadedCount', Object.keys(rows).length, totalCount)
				);
				$('#w2p-album-rename-empty').prop('hidden', hasAnyRow());

				if (!append && !hasAnyRow()) {
					$('#w2p-album-rename-empty').text(t('noAlbums')).prop('hidden', false);
				}
			})
			.fail(function () {
				toast(t('loadFailed'), 'error');
			})
			.always(function () {
				loading = false;
				refreshControls();
			});
	}

	/**
	 * 重算所选文章的图数量并回写 album-count。
	 */
	function recalcCounts() {
		var selected = getSelectedRows();

		if (!selected.length) {
			toast(t('nothingSelected'), 'warning');
			return;
		}

		var ids = selected.map(function (row) {
			return row.id;
		});

		$('#w2p-album-rename-recalc-btn').prop('disabled', true);
		$('#w2p-album-rename-summary').text(t('loading'));

		request({ action: 'w2p_album_rename_recalc', ids: JSON.stringify(ids) })
			.done(function (res) {
				if (!res || !res.success) {
					toast((res && res.data) || t('recalcFailed'), 'error');
					return;
				}

				var detail = res.data.detail || {};

				// 本地同步一份，表格不用整表重载。
				Object.keys(detail).forEach(function (id) {
					id = parseInt(id, 10);
					if (rows[id]) {
						rows[id].stored_cnt = detail[id].new;
						renderRowRefreshCounts(id);
					}
				});

				toast(t('recalcDone', res.data.updated, ids.length));
			})
			.fail(function () {
				toast(t('recalcFailed'), 'error');
			})
			.always(function () {
				refreshControls();
			});
	}

	/**
	 * 重绘一行的图数量单元格（含偏差标记）。
	 *
	 * @param {number} id 文章 ID。
	 */
	function renderRowRefreshCounts(id) {
		var row = rows[id];
		var $cell = $('#w2p-album-rename-rows tr[data-id="' + id + '"] .w2p-album-cell-count');
		if (!row || !$cell.length) {
			return;
		}

		$cell.text(row.img_count).removeClass('w2p-album-rename-count-drift').removeAttr('title');

		if (row.stored_cnt !== row.img_count) {
			$cell.addClass('w2p-album-rename-count-drift').attr(
				'title',
				'stored: ' + row.stored_cnt + ' / actual: ' + row.img_count
			);
		}
	}

	/**
	 * 预览：服务端按模板算好新标题，填进 New Title 列。
	 *
	 * 渲染逻辑只在服务端有一份（render_title），前端不复刻 —— 否则预览和落库
	 * 迟早会不一致，而这种不一致只在批量改完几千篇之后才会被发现。
	 */
	function previewTemplate() {
		var tpl = $('#w2p-album-rename-tpl').val() || '';

		if (!tpl.trim()) {
			toast(t('tplRequired'), 'warning');
			return;
		}

		var selected = getSelectedRows();
		if (!selected.length) {
			toast(t('nothingSelected'), 'warning');
			return;
		}

		$('#w2p-album-rename-preview-btn').prop('disabled', true);

		request({
			action: 'w2p_album_rename_preview',
			tpl: tpl,
			ids: JSON.stringify(selected.map(function (row) {
				return row.id;
			}))
		}, 120000)
			.done(function (res) {
				if (!res || !res.success) {
					toast((res && res.data) || t('applyFailed'), 'error');
					return;
				}

				var preview = res.data.preview || {};
				var changed = 0;

				selected.forEach(function (row) {
					if (!preview[row.id]) {
						row.pending = null;
					} else {
						row.pending = preview[row.id];
						if (preview[row.id] !== row.title) {
							changed++;
						}
					}
					refreshRowNewTitle(row.id);
				});

				if (changed) {
					toast(t('previewReady', changed), 'success');
				} else {
					toast(t('previewClean'), 'warning');
				}
			})
			.fail(function () {
				toast(t('applyFailed'), 'error');
			})
			.always(function () {
				refreshControls();
			});
	}

	/**
	 * 预览单个变量格式化。
	 */
	function previewPatch() {
		var key = $('#w2p-album-rename-patch-key').val();
		var selected = getSelectedRows();

		if (!selected.length) {
			toast(t('nothingSelected'), 'warning');
			return;
		}

		if (!key) {
			toast(t('patchPick'), 'warning');
			return;
		}

		$('#w2p-album-rename-patch-btn').prop('disabled', true);

		request({
			action: 'w2p_album_rename_preview',
			patch: key,
			ids: JSON.stringify(selected.map(function (row) {
				return row.id;
			}))
		}, 120000)
			.done(function (res) {
				if (!res || !res.success) {
					toast((res && res.data) || t('applyFailed'), 'error');
					return;
				}

				var data = res.data;
				var preview = data.preview || {};
				var missed = 0;
				var changed = 0;

				Object.keys(preview).forEach(function (id) {
					id = parseInt(id, 10);
					if (!rows[id]) {
						return;
					}
					if (!preview[id].hit) {
						missed++;
						rows[id].pending = null;
					} else {
						changed++;
						rows[id].pending = preview[id].title;
					}
					refreshRowNewTitle(id);
				});

				if (missed) {
					toast(t('patchMissed', missed), 'warning');
				}
				if (changed) {
					toast(t('patchDone', changed), 'success');
				}
			})
			.fail(function () {
				toast(t('applyFailed'), 'error');
			})
			.always(function () {
				refreshControls();
			});
	}

	/**
	 * 应用：分批串行落库，带进度。
	 *
	 * 每批 20 篇。每篇 wp_update_post 都会走一遍 save_post 钩子链
	 * （实测 us-core 过滤器索引器每篇 4~7 条 SQL），串行是为了不占满只有 6 个子进程的 FPM 池。
	 */
	function applyRename() {
		if (applying || loading) {
			return;
		}

		var pending = getPending();

		if (!pending.length) {
			toast(t('nothingSelected'), 'warning');
			return;
		}

		// One operation id spans all batches; the server keeps the first snapshot per ID.
		var opId = 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);

		confirmThen(t('confirmApply', pending.length), function () {
			if (applying || loading) {
				return;
			}
			runApply(pending, 0, pending.length, opId, true);
		});
	}

	/**
	 * 分批落库主循环。
	 *
	 * @param {Array}  pending   待写入的 { id, title }。
	 * @param {number} done      已完成数（递归时透传）。
	 * @param {number} sentTotal 已发出的总条数（用于「跳过备份」判断）。
	 */
	function runApply(pending, done, sentTotal, opId, isFirst) {
		done = done || 0;
		sentTotal = sentTotal || pending.length;

		if (!pending.length) {
			applying = false;
			setProgress(false);
			refreshControls();

			toast(t('applyDone', done, sentTotal));

			// 有备份了，把 Undo 按钮点亮。
			$('#w2p-album-rename-undo-btn').prop('disabled', false);
			return;
		}

		applying = true;
		refreshControls();

		var chunk = pending.slice(0, BATCH);
		var rest = pending.slice(BATCH);

		setProgress(true, t('applying', done, sentTotal), done, sentTotal);

		request({
			action: 'w2p_album_rename_apply',
			op_id: opId,
			op_start: isFirst ? 1 : 0,
			items: JSON.stringify(chunk.map(function (item) {
				return { id: item.id, title: item.pending };
			}))
		}, 120000)
			.done(function (res) {
				if (!res || !res.success) {
					applying = false;
					setProgress(false);
					refreshControls();
					toast((res && res.data) || t('applyFailed'), 'error');
					return;
				}

				var skipped = res.data.skipped || {};
				var skippedIds = Object.keys(skipped);
				var hasSkipped = function (id) {
					return Object.prototype.hasOwnProperty.call(skipped, String(id));
				};

				// Only rows that were actually written update the UI; failed rows keep
				// their original title and pending value so they can be retried.
				chunk.forEach(function (item) {
					if (hasSkipped(item.id)) {
						return;
					}
					var row = rows[item.id];
					if (row) {
						// item.pending is the NEW title; item.title is the old one.
						var nextTitle = item.pending;
						row.title = nextTitle;
						row.pending = null;
						var $tr = $('#w2p-album-rename-rows tr[data-id="' + item.id + '"]');
						$tr.find('.w2p-album-cell-title').text(nextTitle).attr('title', nextTitle);
					}
				});

				if (skippedIds.length < chunk.length) {
					$('#w2p-album-rename-undo-btn').prop('disabled', false);
				}

				if (skippedIds.length > 0) {
					toast(skipped[skippedIds[0]] || t('applyFailed'), 'error');
				}

				// Count only rows the server actually updated (not merely "not skipped").
				var updatedCount = res.data && typeof res.data.updated !== 'undefined'
					? (parseInt(res.data.updated, 10) || 0)
					: (chunk.length - skippedIds.length);
				if (updatedCount > 0) {
					$('#w2p-album-rename-undo-btn').prop('disabled', false);
				}

				// 串行 + 80ms 节流：给 FPM 池子腾出子进程的时间。
				window.setTimeout(function () {
					runApply(rest, done + updatedCount, sentTotal, opId, false);
				}, 80);
			})
			.fail(function () {
				applying = false;
				setProgress(false);
				refreshControls();
				// The server may have committed before the response was lost — expose Undo.
				$('#w2p-album-rename-undo-btn').prop('disabled', false);
				toast(t('applyFailed'), 'error');
			});
	}

	/**
	 * 撤销：恢复上一次批量重命名前的标题。
	 */
	function undoRename() {
		if (applying || loading) {
			return;
		}

		confirmThen(t('confirmUndo'), function () {
			// Re-check after the async confirm modal.
			if (applying || loading) {
				return;
			}
			applying = true;
			refreshControls();
			$('#w2p-album-rename-undo-btn').prop('disabled', true);

			request({ action: 'w2p_album_rename_rollback' }, 120000)
				.done(function (res) {
					applying = false;
					refreshControls();
					if (!res || !res.success) {
						toast((res && res.data) || t('undoFailed'), 'error');
						$('#w2p-album-rename-undo-btn').prop('disabled', false);
						return;
					}

					toast(t('undone', res.data.restored));
					// Failed restore rows stay in the snapshot and can be retried.
					$('#w2p-album-rename-undo-btn').prop('disabled', !(res.data.failed > 0));
					if (res.data.failed > 0) {
						toast(t('applyFailed'), 'error');
					}
					if (res.data.backup_error) {
						toast(res.data.backup_error, 'error');
						$('#w2p-album-rename-undo-btn').prop('disabled', true);
					}

					// 整表重载：被恢复的可能是任意一篇，包括没被勾选的那些。
					loadPage(false);
				})
				.fail(function () {
					applying = false;
					refreshControls();
					toast(t('undoFailed'), 'error');
					$('#w2p-album-rename-undo-btn').prop('disabled', false);
				});
		});
	}

	/* ------------------------------------------------------------------ 初始化 */

	$(function () {
		if (!$('#w2p-album-renamer').length) {
			return;
		}

		renderStudios();

		$('#w2p-album-rename-load-btn').on('click', function () {
			loadPage(false);
		});

		$('#w2p-album-rename-loadmore-btn').on('click', function () {
			loadPage(true);
		});

		$('#w2p-album-rename-studio').on('change', function () {
			$('#w2p-album-rename-empty').text(t('pickStudio')).prop('hidden', true);
			loadPage(false);
		});

		$('#w2p-album-rename-check-all').on('change', function () {
			var checked = this.checked;
			$('#w2p-album-rename-rows .w2p-album-rename-check').prop('checked', checked);
			refreshControls();
		});

		$('#w2p-album-rename-rows').on('change', '.w2p-album-rename-check', function () {
			refreshControls();
		});

		$('#w2p-album-rename-recalc-btn').on('click', recalcCounts);
		$('#w2p-album-rename-preview-btn').on('click', previewTemplate);
		$('#w2p-album-rename-patch-btn').on('click', previewPatch);
		$('#w2p-album-rename-apply-btn').on('click', applyRename);
		$('#w2p-album-rename-undo-btn').on('click', undoRename);

		// 变量按钮：插到模板末尾并保持焦点，方便连点多个。
		$('#w2p-album-rename-vars').on('click', '.w2p-album-rename-var', function () {
			var $input = $('#w2p-album-rename-tpl');
			$input.val(($input.val() || '') + $(this).data('var'));
			$input.trigger('focus');
		});

		refreshControls();
	});
})(jQuery);
