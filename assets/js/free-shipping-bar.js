/**
 * 送料無料バー（F-1）のブロックチェックアウト/カート向けリロードなし更新。
 *
 * サーバが差し込んだ `[data-okuricart-free-shipping]` の枠に対し、Store API の
 * カート拡張（extensions.okuricart.free_shipping_bar）を購読して文言・表示を更新する。
 * クラシックは WooCommerce が合計を Ajax 再描画する際にサーバ側フックで更新されるため、
 * この JS はブロックのみを対象にする（枠が無ければ何もしない）。
 */
( function () {
	'use strict';

	if ( ! window.wp || ! wp.data || ! wp.data.subscribe || ! wp.data.select ) {
		return;
	}

	function apply() {
		var store = wp.data.select( 'wc/store/cart' );
		if ( ! store || ! store.getCartData ) {
			return;
		}

		var cart = store.getCartData();
		var ext  = cart && cart.extensions && cart.extensions.okuricart;
		var data = ext && ext.free_shipping_bar;
		if ( ! data ) {
			return;
		}

		var bars = document.querySelectorAll( '[data-okuricart-free-shipping]' );
		for ( var i = 0; i < bars.length; i++ ) {
			updateBar( bars[ i ], data );
		}
	}

	function updateBar( bar, data ) {
		if ( ! data.active ) {
			bar.setAttribute( 'hidden', '' );
			return;
		}

		// 変化が無ければ DOM を触らない（購読は頻繁に発火するため）。
		var signature = ( data.achieved ? '1' : '0' ) + '|' + ( data.message || '' );
		if ( bar.getAttribute( 'data-okuricart-sig' ) === signature ) {
			return;
		}
		bar.setAttribute( 'data-okuricart-sig', signature );

		bar.removeAttribute( 'hidden' );
		if ( bar.classList ) {
			bar.classList.toggle( 'is-achieved', !! data.achieved );
		}

		var text = bar.querySelector( '.okuricart-fsb-text' );
		if ( text ) {
			// data.message は自プラグインがサーバ側で生成した安全な断片（wc_price 等）。
			text.innerHTML = data.message;
		}
	}

	wp.data.subscribe( apply );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', apply );
	} else {
		apply();
	}
} )();
