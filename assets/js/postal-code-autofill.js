( function () {
	'use strict';

	var CONFIG = window.okuricartPostalCode || {};
	var cache = {};
	var pending = {}; // 応答待ちの郵便番号 => コールバックの配列。

	// 全角数字・全角ハイフン類を半角にする（例: １５０－０００１ → 150-0001）。
	function toHalfWidth( str ) {
		return String( str || '' )
			.replace( /[０-９]/g, function ( ch ) {
				return String.fromCharCode( ch.charCodeAt( 0 ) - 0xFEE0 );
			} )
			.replace( /[－ー‐−―]/g, '-' );
	}

	// 郵便番号欄の値 → 数字7桁（全角入力も受け付ける）。
	function zipDigits( value ) {
		return toHalfWidth( value ).replace( /[^0-9]/g, '' );
	}

	function isValidZip( zip ) {
		return /^\d{7}$/.test( zip );
	}

	function lookup( zip, cb ) {
		if ( cache[ zip ] ) {
			cb( cache[ zip ] );
			return;
		}

		// 同じ郵便番号の検索が応答待ちなら、新しく問い合わせずにその応答へ相乗りする。
		// ブロックチェックアウトでは「お届け先」と「請求先」が同時に同じ番号になるため、
		// これが無いと1回の入力で同じ番号の問い合わせが2回飛ぶ。
		if ( pending[ zip ] ) {
			pending[ zip ].push( cb );
			return;
		}
		pending[ zip ] = [ cb ];

		function finish( candidates, keep ) {
			var callbacks = pending[ zip ] || [];
			delete pending[ zip ];
			if ( keep ) {
				cache[ zip ] = candidates;
			}
			callbacks.forEach( function ( callback ) {
				callback( candidates );
			} );
		}

		fetch( CONFIG.restUrl + zip )
			.then( function ( res ) {
				return res.ok ? res.json() : { candidates: [] };
			} )
			.then( function ( data ) {
				finish( data && data.candidates ? data.candidates : [], true );
			} )
			.catch( function () {
				// 通信エラーは覚えない（次の入力でもう一度問い合わせる）。
				finish( [], false );
			} );
	}

	/**
	 * 住所1（町域＋番地）の先頭にある町域だけを新しい町域に差し替える。
	 * 直前に補完した郵便番号の候補町域のうち最長一致する接頭辞を町域とみなし、
	 * 以降（番地など利用者の入力）は保持する。住所1が空なら町域をそのまま入れる。
	 * どの候補とも一致しない手入力の住所1は壊さないよう null（変更なし）を返す。
	 */
	function replaceTown( address1, prevTowns, newTown ) {
		if ( ! address1 ) {
			return newTown;
		}

		var matched = null;
		( prevTowns || [] ).forEach( function ( town ) {
			if ( town && address1.indexOf( town ) === 0 && ( ! matched || town.length > matched.length ) ) {
				matched = town;
			}
		} );

		if ( null === matched ) {
			return null;
		}

		return newTown + address1.slice( matched.length );
	}

	function townsOf( candidates ) {
		return candidates.map( function ( candidate ) {
			return candidate.town;
		} );
	}

	/* ------------------------------------------------------------------ *
	 * クラシックチェックアウト
	 * ------------------------------------------------------------------ */

	function bindClassicType( type ) {
		var zipEl = document.getElementById( type + '_postcode' );
		if ( ! zipEl ) {
			return;
		}

		// 住所1のどこまでが町域かを判定するため、直前の郵便番号の候補町域を覚えておく。
		// セッション復元等で初期値がある場合も、その候補を先読みしておく。
		var prevTowns = [];
		var lastZip = zipDigits( zipEl.value );
		if ( isValidZip( lastZip ) ) {
			lookup( lastZip, function ( candidates ) {
				if ( ! prevTowns.length ) {
					prevTowns = townsOf( candidates );
				}
			} );
		}

		zipEl.addEventListener( 'blur', function () {
			// 全角で入力された場合は欄そのものを半角に直す（WooCommerce の郵便番号形式チェック対策）。
			var halfWidth = toHalfWidth( zipEl.value );
			if ( halfWidth !== zipEl.value ) {
				setClassicField( type + '_postcode', halfWidth );
			}

			var zip = zipDigits( zipEl.value );
			if ( ! isValidZip( zip ) || zip === lastZip ) {
				return;
			}
			lastZip = zip;

			lookup( zip, function ( candidates ) {
				if ( ! candidates.length ) {
					return;
				}

				// 応答が返るまでの間に郵便番号欄の値が変わっていたら、古い応答として無視する
				// （複数リクエストが順不同で返ってきても最新の入力を上書きしない）。
				var currentZip = zipDigits( zipEl.value );
				if ( currentZip !== zip ) {
					return;
				}

				applyClassicCandidate( type, candidates[ 0 ], prevTowns );
				prevTowns = townsOf( candidates );
				renderClassicTownPicker( type, candidates );
			} );
		} );
	}

	function setClassicField( id, value ) {
		var el = document.getElementById( id );
		if ( ! el || null === value || el.value === value ) {
			return;
		}
		el.value = value;
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// 郵便番号が変わるたびに都道府県・市区町村・町域を上書きする（番地・建物名は保持）。
	function applyClassicCandidate( type, candidate, prevTowns ) {
		var addressEl = document.getElementById( type + '_address_1' );

		setClassicField( type + '_state', candidate.pref_code );
		setClassicField( type + '_city', candidate.city );
		if ( addressEl ) {
			setClassicField( type + '_address_1', replaceTown( addressEl.value, prevTowns, candidate.town ) );
		}
	}

	// 複数町域のとき、住所1の直後に選択肢を出す（番地以降は引き続き手入力）。
	function renderClassicTownPicker( type, candidates ) {
		var pickerId = 'okuricart-town-picker-' + type;
		var existing = document.getElementById( pickerId );
		if ( existing ) {
			existing.remove();
		}

		if ( candidates.length < 2 ) {
			return;
		}

		var addressEl = document.getElementById( type + '_address_1' );
		if ( ! addressEl || ! addressEl.parentNode ) {
			return;
		}

		var select = document.createElement( 'select' );
		select.id = pickerId;
		select.className = 'okuricart-town-picker';
		select.style.marginTop = '4px';

		candidates.forEach( function ( candidate ) {
			var option = document.createElement( 'option' );
			option.value = candidate.town;
			option.textContent = candidate.town;
			select.appendChild( option );
		} );

		var towns = townsOf( candidates );
		select.addEventListener( 'change', function () {
			setClassicField( type + '_address_1', replaceTown( addressEl.value, towns, select.value ) );
		} );

		addressEl.parentNode.insertBefore( select, addressEl.nextSibling );
	}

	function bindClassic() {
		bindClassicType( 'billing' );
		bindClassicType( 'shipping' );
	}

	/* ------------------------------------------------------------------ *
	 * ブロックチェックアウト（wc/store/cart データストア経由）
	 * 複数町域の候補UIは今回未対応・最初の候補で自動補完する（follow-up）。
	 * ------------------------------------------------------------------ */

	function subscribeBlocks() {
		// null = 未観測。初回観測時は補完せず、既存値の候補町域だけ先読みする（クラシックと同じ）。
		// 全角で入力された郵便番号は、欄からフォーカスが外れた時点で半角に直してストアへ戻す
		// （入力中に書き換えるとIMEの変換を壊すため）。補完自体は全角のままでも zipDigits() で動く。
		document.addEventListener( 'focusout', function ( e ) {
			var match = e.target && e.target.id ? /^(billing|shipping)-postcode$/.exec( e.target.id ) : null;
			if ( ! match ) {
				return;
			}
			var customerData = wp.data.select( 'wc/store/cart' ).getCustomerData();
			var address = 'billing' === match[ 1 ] ? customerData.billingAddress : customerData.shippingAddress;
			var halfWidth = toHalfWidth( address && address.postcode );
			if ( address && halfWidth !== ( address.postcode || '' ) ) {
				var action = 'billing' === match[ 1 ] ? 'setBillingAddress' : 'setShippingAddress';
				wp.data.dispatch( 'wc/store/cart' )[ action ]( Object.assign( {}, address, { postcode: halfWidth } ) );
			}
		} );

		var lastSeenZip = { billing: null, shipping: null };
		var prevTowns = { billing: [], shipping: [] };

		wp.data.subscribe( function () {
			var customerData = wp.data.select( 'wc/store/cart' ).getCustomerData();
			if ( ! customerData ) {
				return;
			}

			[ 'billing', 'shipping' ].forEach( function ( type ) {
				var address = type === 'billing' ? customerData.billingAddress : customerData.shippingAddress;
				if ( ! address ) {
					return;
				}

				var zip = zipDigits( address.postcode );
				if ( null === lastSeenZip[ type ] ) {
					lastSeenZip[ type ] = zip;
					if ( isValidZip( zip ) ) {
						lookup( zip, function ( candidates ) {
							if ( ! prevTowns[ type ].length ) {
								prevTowns[ type ] = townsOf( candidates );
							}
						} );
					}
					return;
				}
				if ( ! isValidZip( zip ) || zip === lastSeenZip[ type ] ) {
					return;
				}
				lastSeenZip[ type ] = zip;

				lookup( zip, function ( candidates ) {
					if ( ! candidates.length ) {
						return;
					}

					// 応答が返るまでの間に郵便番号が変わっていたら、古い応答として無視する。
					var latestData = wp.data.select( 'wc/store/cart' ).getCustomerData();
					var latestAddress = type === 'billing' ? latestData.billingAddress : latestData.shippingAddress;
					var currentZip = zipDigits( latestAddress && latestAddress.postcode );
					if ( currentZip !== zip ) {
						return;
					}

					// 郵便番号が変わるたびに都道府県・市区町村・町域を上書きする（番地・建物名は保持）。
					var candidate = candidates[ 0 ];
					var patch = {
						state: candidate.pref_code,
						city: candidate.city,
					};
					var address1 = replaceTown( latestAddress.address_1, prevTowns[ type ], candidate.town );
					if ( null !== address1 ) {
						patch.address_1 = address1;
					}
					prevTowns[ type ] = townsOf( candidates );

					var action = type === 'billing' ? 'setBillingAddress' : 'setShippingAddress';
					wp.data.dispatch( 'wc/store/cart' )[ action ]( Object.assign( {}, latestAddress, patch ) );
				} );
			} );
		} );
	}

	function bindBlocks() {
		if ( ! window.wp || ! window.wp.data ) {
			return;
		}

		// wc/store/cart ストアはブロックチェックアウトのJSがロードされた後に登録されるため、
		// DOMContentLoaded 時点ではまだ存在しないことがある。存在してから購読する
		// （このスクリプトが先に走っても購読を取りこぼさないようにする）。存在しなければ
		// 何もしない（クラシックのみ動作）だけで害はない。
		if ( wp.data.select( 'wc/store/cart' ) ) {
			subscribeBlocks();
			return;
		}

		var tries = 0;
		var timer = setInterval( function () {
			tries++;
			if ( wp.data.select( 'wc/store/cart' ) ) {
				clearInterval( timer );
				subscribeBlocks();
			} else if ( tries >= 50 ) {
				clearInterval( timer ); // 約10秒待って諦める。
			}
		}, 200 );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		bindClassic();
		bindBlocks();
	} );
} )();
