/**
 * 套图补齐按钮（albums 编辑页）
 *
 * 本站是经典编辑器（us-core 用 use_block_editor_for_post_type → false 全局关掉了古腾堡），
 * 所以正文读写走 TinyMCE，而不是 wp.data。
 *
 * 两条取数路径：
 *   ① 常规：admin-ajax.php → n8n → xiuren.biz
 *   ② 回退：n8n 抓不通时会把目标 URL 回传（reason=network + fetch_url），
 *      改由浏览器自己去抓。本站实测 xiuren.biz 会被按 SNI 间歇性阻断 ——
 *      服务端全挂，而浏览器（Chrome 的 ECH / HTTP3 把域名藏住了）能过。
 */
( function ( $ ) {
	'use strict';

	var P = window.w2pAlbumFetchParams || {};

	if ( ! P.ajaxUrl ) {
		return;
	}

	/**
	 * 写状态条。
	 *
	 * @param {string} message 文案。
	 * @param {string} kind    ok | error | busy。
	 */
	function setStatus( message, kind ) {
		$( '#w2p-fetch-status' )
			.removeClass( 'is-ok is-error is-busy' )
			.addClass( kind ? 'is-' + kind : '' )
			.text( message || '' );
	}

	/**
	 * 编号为空时显示提示。
	 *
	 * 必须跟着输入实时切换：新建文章时页面加载那一刻编号是空的，
	 * 只在 PHP 侧判定一次的话，用户把编号填进去提示也不会消失。
	 */
	function syncWarn() {
		var empty = ! $.trim( $( '#w2p-fetch-number' ).val() );

		$( '#w2p-fetch-warn' ).prop( 'hidden', ! empty );
	}

	/**
	 * 取当前可写的 TinyMCE 实例。
	 *
	 * 切到「文本」标签时编辑器是隐藏的，这时要退回写 textarea。
	 *
	 * @return {Object|null} TinyMCE 编辑器实例。
	 */
	function liveEditor() {
		if ( ! window.tinymce || typeof window.tinymce.get !== 'function' ) {
			return null;
		}

		var editor = window.tinymce.get( 'content' );

		return ( editor && ! editor.isHidden() ) ? editor : null;
	}

	/**
	 * 读正文。
	 *
	 * @return {string} 正文 HTML。
	 */
	function getContent() {
		var editor = liveEditor();

		if ( editor ) {
			return editor.getContent();
		}

		var textarea = document.getElementById( 'content' );

		return textarea ? textarea.value : '';
	}

	/**
	 * 写正文。
	 *
	 * @param {string} html 新正文。
	 * @return {boolean} 是否写入成功。
	 */
	function setContent( html ) {
		var editor = liveEditor();

		if ( editor ) {
			editor.setContent( html );
			// save() 把内容同步回 textarea —— 不调的话提交上去的还是旧值。
			editor.save();

			if ( typeof editor.setDirty === 'function' ) {
				editor.setDirty( true );
			}

			editor.fire( 'change', {} );

			return true;
		}

		var textarea = document.getElementById( 'content' );

		if ( textarea ) {
			textarea.value = html;
			return true;
		}

		return false;
	}

	/**
	 * 追加到正文末尾。
	 *
	 * @param {string} html 要追加的 HTML。
	 * @return {boolean} 是否写入成功。
	 */
	function appendContent( html ) {
		var current = getContent().replace( /\s+$/, '' );
		var next    = current.length ? current + '\n\n' + html : html;

		return setContent( next );
	}

	/**
	 * 写 ACF 字段。
	 *
	 * 优先用 ACF 自己的 JS API（它会同步内部 model）；拿不到实例时退回直接改输入框。
	 *
	 * @param {string} key   字段键（field_xxxxx）。
	 * @param {string} value 值。
	 * @return {boolean} 是否写入成功。
	 */
	function setAcfField( key, value ) {
		if ( ! key || value === '' || value === null || value === undefined ) {
			return false;
		}

		if ( window.acf && typeof window.acf.getField === 'function' ) {
			var field = window.acf.getField( key );

			if ( field && typeof field.val === 'function' ) {
				field.val( value );
				return true;
			}
		}

		var input = document.querySelector(
			'input[name="acf[' + key + ']"], textarea[name="acf[' + key + ']"]'
		);

		if ( ! input ) {
			return false;
		}

		input.value = value;
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		return true;
	}

	/**
	 * 抓取成功后的回填。
	 *
	 * @param {Object} data n8n 返回的数据。
	 */
	function applyResult( data ) {
		if ( ! appendContent( data.content ) ) {
			setStatus( P.i18n.noEditor, 'error' );
			return;
		}

		var applied = [];

		if ( setAcfField( P.countKey, String( data.count ) ) ) {
			applied.push( P.i18n.countSet );
		}

		/*
		 * 刻意不写「发行」字段（album-pub）。
		 * xiuren.biz 上只有它自己的转载上传时间，没有原厂发行日期，两者实测能差近一个月：
		 *   源站 XiuRen Vol.11319 的 date = 2026.03.03
		 *   本站同套图的 album-pub      = 2026.02.04
		 * 直接拿源站日期回填会往图集目录里写错数据，所以宁可不填。
		 * 若将来找到可靠的发行日期来源，在这里补一个 setAcfField( P.pubKey, ... ) 即可。
		 */

		var message = P.i18n.done
			.replace( '%1$s', data.count )
			.replace( '%2$s', data.title || data.query );

		// 「已回填：数量、发行」这类后缀的括号与分隔符都走 i18n ——
		// 中文顿号在英文界面下是错的，而硬编码分隔符没法翻译。
		if ( applied.length ) {
			message += P.i18n.appliedSuffix.replace(
				'%s',
				applied.join( P.i18n.listSeparator )
			);
		}

		setStatus( message, 'ok' );
	}

	/**
	 * 发一次请求给 admin-ajax.php。
	 *
	 * @param {Object} payload 额外参数。
	 * @return {Object} jQuery promise，resolve 的是 wp_send_json_* 的完整响应。
	 */
	function postToServer( payload ) {
		return $.post( P.ajaxUrl, $.extend( {
			action: 'w2p_album_fetch_images',
			nonce: P.nonce,
			post_id: P.postId
		}, payload ) );
	}

	/**
	 * 从 wp_send_json_* 的响应里取错误对象。
	 *
	 * @param {Object} response 响应。
	 * @return {Object|null} 错误对象（含 reason / message / fetch_url）。
	 */
	function errorOf( response ) {
		if ( ! response || response.success ) {
			return null;
		}

		if ( response.data && 'object' === typeof response.data ) {
			return response.data;
		}

		return { message: String( response.data || '' ) };
	}

	/**
	 * 用浏览器代抓：n8n 把抓不通的 URL 回传，这里由浏览器去取，
	 * 再把原始 JSON 交回 n8n 抽取（抽取逻辑只有一份，仍在 n8n 里）。
	 *
	 * @param {string} fetchUrl 目标 URL。
	 * @param {string} number   编号。
	 * @param {string} prefix   前缀。
	 * @return {Object} jQuery promise。
	 */
	function fetchViaBrowser( fetchUrl, number, prefix ) {
		setStatus( P.i18n.browserFetch, 'busy' );

		return window.fetch( fetchUrl, { credentials: 'omit' } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error(
						P.i18n.browserHttpError.replace( '%s', response.status )
					);
				}

				return response.json();
			} )
			.then( function ( list ) {
				if ( ! Array.isArray( list ) ) {
					throw new Error( P.i18n.browserBadPayload );
				}

				return postToServer( {
					number: number,
					prefix: prefix,
					raw: JSON.stringify( list )
				} );
			} )
			.then( function ( response ) {
				if ( response && response.success ) {
					applyResult( response.data );
					return;
				}

				var error = errorOf( response );

				setStatus( error && error.message ? error.message : P.i18n.failed, 'error' );
			} )
			.catch( function ( error ) {
				setStatus( P.i18n.browserFailed.replace( '%s', error.message ), 'error' );
			} );
	}

	/**
	 * 点击主流程。
	 */
	function run() {
		var $button = $( '#w2p-fetch-go' );
		var number  = $.trim( $( '#w2p-fetch-number' ).val() );
		var prefix  = $.trim( $( '#w2p-fetch-prefix' ).val() );

		if ( ! number ) {
			setStatus( P.i18n.needNumber, 'error' );
			$( '#w2p-fetch-number' ).trigger( 'focus' );
			return;
		}

		if ( ! P.postId ) {
			setStatus( P.i18n.needSave, 'error' );
			return;
		}

		$button.prop( 'disabled', true );
		setStatus( P.i18n.fetching, 'busy' );

		var request = postToServer( { number: number, prefix: prefix } );

		request
			.done( function ( response ) {
				if ( response && response.success ) {
					applyResult( response.data );
					return;
				}

				var error = errorOf( response );

				// 服务端被网络阻断 → 交给浏览器代抓。
				if ( error && 'network' === error.reason && error.fetch_url ) {
					request = fetchViaBrowser( error.fetch_url, number, prefix );
					return;
				}

				setStatus( error && error.message ? error.message : P.i18n.failed, 'error' );
			} )
			.fail( function () {
				setStatus( P.i18n.failed, 'error' );
			} )
			.always( function () {
				// fetchViaBrowser 接手时 request 已换人，得等它结束再解锁按钮。
				$.when( request ).always( function () {
					$button.prop( 'disabled', false );
				} );
			} );
	}

	$( function () {
		if ( ! document.getElementById( 'w2p-fetch-go' ) ) {
			return;
		}

		syncWarn();

		$( document ).on( 'input change', '#w2p-fetch-number', syncWarn );

		$( document ).on( 'click', '#w2p-fetch-go', run );

		// 编号框里直接回车也能触发。
		$( document ).on( 'keydown', '#w2p-fetch-number, #w2p-fetch-prefix', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				run();
			}
		} );
	} );
} )( jQuery );