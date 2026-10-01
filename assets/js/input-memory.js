/**
 * #3 入力記憶。
 *
 * - 既定OFF：チェックボックスは、過去に同意して保存されたデータがある場合のみONになる。
 *   このファイルのどこにも「既定でON」にするコードは存在しない。
 * - 保存対象は okuricartInputMemory.fields（PHP側で定義）に列挙されたキーのみ。
 *   決済情報（カード番号・決済方法等）は一切参照しない。
 * - 保存先は localStorage のみ（この端末内だけ・サーバへ送らない）。使えない環境
 *   （プライベートモード等）では保存しない。cookie は使わない（全リクエストでサーバへ
 *   送られPIIが漏れるため。旧版が保存したcookieは初期化時に消去する）。
 * - 保存の TTL は「初回保存から」で数える（絶対TTL・再保存で延長しない）。
 * - 「記憶をクリア」または同意チェックを外した時点で即座に全データを削除する。
 */
( function () {
	'use strict';

	var CONFIG      = window.okuricartInputMemory || {};
	var FIELDS      = CONFIG.fields || [];
	var SUFFIX_MAP  = CONFIG.classicSuffixMap || {};
	var TTL_DAYS    = CONFIG.ttlDays || 60;
	var TTL_MS      = TTL_DAYS * 24 * 60 * 60 * 1000;
	var STRINGS     = CONFIG.strings || {};
	var STORAGE_KEY = 'okuricart_remembered_address';

	/* ------------------------------------------------------------------ *
	 * ストレージ（localStorage優先・不可の場合はcookieへフォールバック）
	 * ------------------------------------------------------------------ */

	var lsAvailable = ( function () {
		try {
			var testKey = '__okuricart_ls_test__';
			window.localStorage.setItem( testKey, '1' );
			window.localStorage.removeItem( testKey );
			return true;
		} catch ( e ) {
			return false;
		}
	} )();

	// 旧バージョンが path=/ の cookie に住所等を保存していた場合に備え、消去だけは行う。
	// cookie はサイトへの全リクエストで送信されPIIがサーバのアクセスログ等に載るため、
	// 本プラグインは保存に一切使わない（「この端末にのみ保存・サーバには送らない」を厳守）。
	function deleteLegacyCookie() {
		document.cookie = STORAGE_KEY + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
	}

	function clearStorage() {
		if ( lsAvailable ) {
			window.localStorage.removeItem( STORAGE_KEY );
		}
		deleteLegacyCookie();
	}

	// 既存データの savedAt（初回保存時刻）を返す。無ければ null。
	// 再保存時もこの値を維持することで「絶対TTL」（初回保存から30〜90日で破棄）を担保する。
	// 保存の度に savedAt を更新すると、継続利用のユーザーの保存が事実上無期限になってしまう。
	function storedSavedAt() {
		if ( ! lsAvailable ) {
			return null;
		}
		try {
			var data = JSON.parse( window.localStorage.getItem( STORAGE_KEY ) );
			return data && data.savedAt ? data.savedAt : null;
		} catch ( e ) {
			return null;
		}
	}

	function loadStorage() {
		if ( ! lsAvailable ) {
			return null;
		}

		var raw = window.localStorage.getItem( STORAGE_KEY );
		if ( ! raw ) {
			return null;
		}

		var data;
		try {
			data = JSON.parse( raw );
		} catch ( e ) {
			return null;
		}

		if ( ! data || true !== data.consent || ! data.savedAt || ! data.fields ) {
			return null;
		}

		if ( Date.now() - data.savedAt > TTL_MS ) {
			clearStorage();
			return null;
		}

		return data;
	}

	function saveStorage( fields ) {
		// localStorage が使えない環境（プライベートモード等）では保存しない。
		// cookie へのフォールバックは行わない（サーバへPIIを送らないため）。
		if ( ! lsAvailable ) {
			return;
		}
		var savedAt = storedSavedAt() || Date.now();
		var raw     = JSON.stringify( { consent: true, savedAt: savedAt, fields: fields } );
		window.localStorage.setItem( STORAGE_KEY, raw );
	}

	function debounce( fn, waitMs ) {
		var timeoutId = null;
		return function () {
			var context = this;
			var args = arguments;
			clearTimeout( timeoutId );
			timeoutId = setTimeout( function () {
				fn.apply( context, args );
			}, waitMs );
		};
	}

	/**
	 * 要素がDOMに現れるまで待って callback を呼ぶ。
	 *
	 * WooCommerce Blocksのチェックアウトは React により非同期に描画されるため、
	 * DOMContentLoaded の時点ではまだ目的の要素が存在しないことがある
	 * （WC/WPのバージョン・テーマ・描画順序に依存）。MutationObserverで
	 * 出現を待つことで、初期化タイミングに依存せず確実にフックする。
	 *
	 * @param {string}   selector
	 * @param {Function} callback  見つかった要素を引数に呼ばれる。
	 * @param {number}   timeoutMs 監視を打ち切るまでの時間（既定15秒）。
	 */
	function waitForElement( selector, callback, timeoutMs ) {
		var existing = document.querySelector( selector );
		if ( existing ) {
			callback( existing );
			return;
		}

		var timeoutId = null;
		var observer = new MutationObserver( function () {
			var el = document.querySelector( selector );
			if ( ! el ) {
				return;
			}
			observer.disconnect();
			if ( timeoutId ) {
				clearTimeout( timeoutId );
			}
			callback( el );
		} );

		observer.observe( document.body, { childList: true, subtree: true } );

		// 対象がチェックアウトブロックを使っていない等、永遠に現れない場合に備えて
		// 監視を打ち切る（メモリリーク防止。要素が無い＝ブロックチェックアウト非対象として諦める）。
		timeoutId = setTimeout( function () {
			observer.disconnect();
		}, timeoutMs || 15000 );
	}

	/* ------------------------------------------------------------------ *
	 * UI（同意チェックボックス＋クリアボタン）
	 * ------------------------------------------------------------------ */

	function buildUi( hasExistingConsent ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'okuricart-input-memory';

		var label = document.createElement( 'label' );
		label.className = 'okuricart-input-memory__label';

		var checkbox = document.createElement( 'input' );
		checkbox.type = 'checkbox';
		checkbox.className = 'okuricart-input-memory__checkbox';
		checkbox.checked = !! hasExistingConsent;

		var text = document.createElement( 'span' );
		text.textContent = STRINGS.label || 'Remember my details on this device (no need to re-enter next time)';

		label.appendChild( checkbox );
		label.appendChild( text );
		wrap.appendChild( label );

		var note = document.createElement( 'p' );
		note.className = 'okuricart-input-memory__note';
		note.textContent = STRINGS.note || 'Your name, address, and phone number are saved on this device only. Payment information is not saved. No account required.';
		wrap.appendChild( note );

		var clearButton = document.createElement( 'button' );
		clearButton.type = 'button';
		clearButton.className = 'okuricart-input-memory__clear';
		clearButton.textContent = STRINGS.clear || 'Clear saved details';
		clearButton.style.display = hasExistingConsent ? '' : 'none';
		wrap.appendChild( clearButton );

		return { wrap: wrap, checkbox: checkbox, clearButton: clearButton };
	}

	/**
	 * チェックボックス・クリアボタンの挙動は、クラシック・ブロック共通。
	 *
	 * @param {Object}   ui           buildUi() の戻り値。
	 * @param {Function} captureNow   同意ONの間、現在の入力値を保存する関数。
	 */
	function bindUiEvents( ui, captureNow ) {
		ui.checkbox.addEventListener( 'change', function () {
			if ( ui.checkbox.checked ) {
				captureNow();
				ui.clearButton.style.display = '';
			} else {
				clearStorage();
				ui.clearButton.style.display = 'none';
			}
		} );

		ui.clearButton.addEventListener( 'click', function () {
			clearStorage();
			ui.checkbox.checked = false;
			ui.clearButton.style.display = 'none';
		} );
	}

	/* ------------------------------------------------------------------ *
	 * クラシックチェックアウト
	 * ------------------------------------------------------------------ */

	function classicFieldId( type, genericKey ) {
		return type + '_' + ( SUFFIX_MAP[ genericKey ] || genericKey );
	}

	function readClassicFields( type ) {
		var out = {};
		FIELDS.forEach( function ( key ) {
			var el = document.getElementById( classicFieldId( type, key ) );
			if ( el && el.value ) {
				out[ key ] = el.value;
			}
		} );
		return out;
	}

	function applyClassicFields( type, fields ) {
		FIELDS.forEach( function ( key ) {
			if ( ! fields[ key ] ) {
				return;
			}
			var el = document.getElementById( classicFieldId( type, key ) );
			if ( el && ! el.value ) {
				el.value = fields[ key ];
				el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} );
	}

	function bindClassicCapture( type, onChange ) {
		FIELDS.forEach( function ( key ) {
			var el = document.getElementById( classicFieldId( type, key ) );
			if ( el ) {
				el.addEventListener( 'change', onChange );
			}
		} );
	}

	function initClassic() {
		var form = document.querySelector( 'form.woocommerce-checkout, form.checkout' );
		if ( ! form ) {
			return;
		}

		var anchor  = document.getElementById( 'customer_details' ) || form;
		var existing = loadStorage();
		var ui       = buildUi( !! existing );

		anchor.parentNode.insertBefore( ui.wrap, anchor.nextSibling );

		if ( existing ) {
			applyClassicFields( 'billing', existing.fields.billing || {} );
			applyClassicFields( 'shipping', existing.fields.shipping || {} );
		}

		function captureNow() {
			saveStorage( {
				billing: readClassicFields( 'billing' ),
				shipping: readClassicFields( 'shipping' ),
			} );
		}

		bindClassicCapture( 'billing', function () {
			if ( ui.checkbox.checked ) {
				captureNow();
			}
		} );
		bindClassicCapture( 'shipping', function () {
			if ( ui.checkbox.checked ) {
				captureNow();
			}
		} );

		bindUiEvents( ui, captureNow );
	}

	/* ------------------------------------------------------------------ *
	 * ブロックチェックアウト（wc/store/cart データストア経由）
	 * ------------------------------------------------------------------ */

	function readBlockFields( address ) {
		var out = {};
		FIELDS.forEach( function ( key ) {
			if ( address[ key ] ) {
				out[ key ] = address[ key ];
			}
		} );
		return out;
	}

	function buildBlockPatch( existingFields, currentAddress ) {
		var patch   = {};
		var changed = false;

		FIELDS.forEach( function ( key ) {
			var value = existingFields[ key ];
			if ( value && ! currentAddress[ key ] ) {
				patch[ key ] = value;
				changed = true;
			}
		} );

		return changed ? patch : null;
	}

	function setupBlocksUi( anchor ) {
		if ( ! anchor.parentNode ) {
			return;
		}

		var existing = loadStorage();
		var ui        = buildUi( !! existing );
		var applied    = false;

		anchor.parentNode.insertBefore( ui.wrap, anchor );

		function captureNow() {
			var data = wp.data.select( 'wc/store/cart' ).getCustomerData();
			saveStorage( {
				billing: readBlockFields( data.billingAddress ),
				shipping: readBlockFields( data.shippingAddress ),
			} );
		}

		// 住所を1文字入力するたびに store が更新され captureNow が呼ばれ得るため、
		// 保存の書き込み回数を抑える（データの正しさには影響しない）。
		var debouncedCapture = debounce( captureNow, 400 );

		function applyIfNeeded() {
			if ( applied || ! existing ) {
				return;
			}
			applied = true;

			var data            = wp.data.select( 'wc/store/cart' ).getCustomerData();
			var billingPatch    = buildBlockPatch( existing.fields.billing || {}, data.billingAddress );
			var shippingPatch   = buildBlockPatch( existing.fields.shipping || {}, data.shippingAddress );

			if ( billingPatch ) {
				wp.data.dispatch( 'wc/store/cart' ).setBillingAddress( Object.assign( {}, data.billingAddress, billingPatch ) );
			}
			if ( shippingPatch ) {
				wp.data.dispatch( 'wc/store/cart' ).setShippingAddress( Object.assign( {}, data.shippingAddress, shippingPatch ) );
			}
		}

		// 同意チェック・クリアボタンの操作は debounce せず即座に保存/削除する
		// （ユーザーの明示的な操作なので、反映が遅れて見えるのは避けたい）。
		bindUiEvents( ui, captureNow );

		wp.data.subscribe( function () {
			applyIfNeeded();

			// React管理外のDOMなので通常は消えないが、万一の全体再マウントに備えて
			// 消えていたら挿し直す（挿入自体は副作用が無く何度呼んでも安全）。
			if ( ! document.body.contains( ui.wrap ) ) {
				var freshAnchor = document.querySelector( '.wc-block-checkout__payment-method' );
				if ( freshAnchor && freshAnchor.parentNode ) {
					freshAnchor.parentNode.insertBefore( ui.wrap, freshAnchor );
				}
			}

			if ( ui.checkbox.checked ) {
				debouncedCapture();
			}
		} );
	}

	function initBlocks() {
		if ( ! window.wp || ! wp.data || ! wp.data.select( 'wc/store/cart' ) ) {
			return;
		}

		// DOMContentLoaded の時点では、WooCommerce Blocksのチェックアウトが
		// まだ描画されておらずアンカー要素が存在しないことがあるため、
		// 出現を待ってから初期化する（一度だけで諦めない）。
		waitForElement( '.wc-block-checkout__payment-method', setupBlocksUi );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		// 旧バージョンが残したPII cookieを消しておく（現在は保存に使わない）。
		deleteLegacyCookie();
		initClassic();
		initBlocks();
	} );
} )();
