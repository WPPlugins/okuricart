/**
 * UI/UX②: 氏名（漢字）の入力に合わせてフリガナ（カタカナ）を自動生成する。
 *
 * 方式: 形態素解析やサーバ辞書は使わず、IMEの「変換前の読み（かな）」を
 * composition イベントから捉えてカタカナ化する（＝お客様が実際にタイプした読みをそのまま使う）。
 * これにより辞書に無い姓名でも正しい読みが得られ、通信も発生しない。
 *
 * 対象は姓(セイ)・名(メイ)の各ペア。ブロック/クラシック両チェックアウトに対応し、
 * ブロックは後から描画されるため MutationObserver で出現時にバインドする（多重バインドは防止）。
 *
 * 原則: フリガナ欄を破壊しない。お客様が手で編集した欄・復元済みの欄は自動上書きしない。
 */
( function () {
	'use strict';

	var CONFIG = window.okuricartAutoKana || {};
	var PAIRS = CONFIG.pairs || [];
	var I18N = CONFIG.i18n || {};

	// ひらがな(U+3041–U+3096) → カタカナ(+0x60)。
	function toKatakana( str ) {
		return str.replace( /[ぁ-ゖ]/g, function ( ch ) {
			return String.fromCharCode( ch.charCodeAt( 0 ) + 0x60 );
		} );
	}

	// 漢字（CJK統合漢字・互換漢字）を含むか。読みとして採用してよいのは漢字を含まない文字列のみ。
	function containsKanji( str ) {
		return /[㐀-䶿一-鿿豈-﫿]/.test( str );
	}

	// かな系（ひらがな・カタカナ・長音・中点・スペース）だけで構成されるか。IMEを介さない直接入力の追従用。
	function isKanaOnly( str ) {
		return str.length > 0 && /^[ぁ-ゖァ-ヺー・ヽヾ　 ]+$/.test( str );
	}

	// React制御の入力欄（ブロックチェックアウト）にも値変更を認識させるため、ネイティブsetterで書き込む。
	var nativeInputValueSetter = ( function () {
		var desc = Object.getOwnPropertyDescriptor( window.HTMLInputElement.prototype, 'value' );
		return desc && desc.set ? desc.set : null;
	} )();

	function setInputValue( el, value ) {
		if ( nativeInputValueSetter ) {
			nativeInputValueSetter.call( el, value );
		} else {
			el.value = value;
		}
	}

	function firstExisting( ids ) {
		for ( var i = 0; i < ids.length; i++ ) {
			var el = document.getElementById( ids[ i ] );
			if ( el ) {
				return el;
			}
		}
		return null;
	}

	function bindPair( sourceEl, targetEl ) {
		if ( ! sourceEl || ! targetEl ) {
			return;
		}
		// 同じソース欄への二重バインドを防ぐ。
		if ( sourceEl.getAttribute( 'data-okuricart-autokana' ) ) {
			return;
		}
		sourceEl.setAttribute( 'data-okuricart-autokana', '1' );

		// 変換確定済みのセグメント（確定した文字列とその読み）。氏名欄の編集に追従させるため、
		// 読みの累積文字列ではなくセグメント単位で持つ。
		var segments = [];
		var pendingReading = '';  // 変換中セグメントの読み（かな。変換前の状態）。
		var composing = false;
		var autoWriting = false;  // 自前でtarget欄へ書いている間だけtrue（手編集検知の誤爆防止）。
		// 氏名欄が確定済みセグメントと対応付けられない形に編集された（例: 1語で変換した「山田」から
		// 「田」だけを消した）ため、読みを推測できない状態。氏名欄を空にするまで自動更新を止め、
		// その時点のフリガナを保持する（誤った読みを足し込むより、正しかった値を残す方が安全）。
		var frozen = false;

		// 復元済み・手入力済みのフリガナは尊重し、自動上書きしない。
		var userOwnsTarget = '' !== ( targetEl.value || '' );

		// 自動入力の確認を促す注記（P1-4）。スマホの予測変換では読みを誤り得るため、
		// 変換を伴う自動入力後や、読みの取りこぼしで自動入力を見送ったときに欄の下へ出す。
		var noteEl = null;

		function ensureNote() {
			if ( noteEl ) {
				return noteEl;
			}
			noteEl = document.createElement( 'p' );
			noteEl.className = 'okuricart-kana-note';
			noteEl.setAttribute( 'role', 'note' );
			// テーマ非依存で控えめに。既存の入力記憶ヒントと同程度の小さめ表示。
			noteEl.style.cssText = 'margin:.25em 0 0;font-size:.85em;line-height:1.5;color:#8a6d00;';
			if ( targetEl.parentNode ) {
				targetEl.parentNode.insertBefore( noteEl, targetEl.nextSibling );
			}
			return noteEl;
		}

		function showNote( message ) {
			if ( ! message ) {
				return;
			}
			ensureNote().textContent = message;
			noteEl.style.display = '';
		}

		function hideNote() {
			if ( noteEl ) {
				noteEl.style.display = 'none';
			}
			targetEl.removeAttribute( 'data-okuricart-autofilled' );
		}

		function markAutofilled( message ) {
			targetEl.setAttribute( 'data-okuricart-autofilled', '1' );
			showNote( message );
		}

		targetEl.addEventListener( 'input', function () {
			if ( ! autoWriting ) {
				userOwnsTarget = true;
				// お客様が手で編集したら、自動入力の印と確認注記を消す。
				hideNote();
			}
		} );

		function writeTarget( kana, force ) {
			if ( ( userOwnsTarget || frozen ) && ! force ) {
				return;
			}
			if ( targetEl.value === kana ) {
				return;
			}
			autoWriting = true;
			setInputValue( targetEl, kana );
			targetEl.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			targetEl.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			autoWriting = false;
		}

		function committedKana() {
			return segments.map( function ( segment ) {
				return segment.kana;
			} ).join( '' );
		}

		function currentKana() {
			return committedKana() + toKatakana( pendingReading );
		}

		// 変換を介さない編集（Backspace・削除・貼り付け等）の後、氏名欄の値と確定済みセグメントを突き合わせる。
		// 先頭から一致するセグメントだけを残し、残りの文字が説明できなければ自動更新を止める。
		function reconcile( value ) {
			var text = '';
			var kept = [];
			for ( var i = 0; i < segments.length; i++ ) {
				if ( 0 !== value.indexOf( text + segments[ i ].text ) ) {
					break;
				}
				text += segments[ i ].text;
				kept.push( segments[ i ] );
			}

			if ( kept.length === segments.length && value === text ) {
				return; // 変化なし。
			}

			segments = kept;
			if ( value.length > text.length ) {
				frozen = true;
				return;
			}
			writeTarget( committedKana() );
		}

		sourceEl.addEventListener( 'compositionstart', function () {
			composing = true;
			pendingReading = '';
		} );

		sourceEl.addEventListener( 'compositionupdate', function ( e ) {
			var data = e.data || '';
			// 変換前の読み（かな）だけを保持。候補が漢字へ変換されても読みは上書きしない。
			if ( '' !== data && ! containsKanji( data ) ) {
				pendingReading = data;
			}
			writeTarget( currentKana() );
		} );

		sourceEl.addEventListener( 'compositionend', function ( e ) {
			composing = false;
			var data = e.data || '';
			// 変換せず確定＝確定文字列がそのまま読み。漢字へ変換＝直前に捉えた変換前のかなを採用。
			var isConversion = '' !== data && containsKanji( data );
			var reading = isConversion ? pendingReading : data;

			if ( '' === data ) {
				pendingReading = '';
				writeTarget( committedKana() );
				return;
			}

			// S-2: 氏名欄の値が「確定済みテキスト＋今回の確定分」の形になっていなければ、
			// 全選択→打ち直し等で既存の確定分が置き換えられている。蓄積を捨てて今回分から作り直す
			// （そのままだと「佐藤」を「山田」に打ち直したとき「サトウヤマダ」が残ってしまう）。
			// frozen も戻す（氏名欄が丸ごと新しくなれば以前の「読みを推測できない状態」も解消）。
			// userOwnsTarget は触らない（手編集したフリガナは引き続き上書きしない）。
			var committedText = segments.map( function ( segment ) {
				return segment.text;
			} ).join( '' );
			if ( 0 !== sourceEl.value.indexOf( committedText ) ) {
				segments = [];
				frozen = false;
			}

			// P1-4 予測変換対策: 変換後の漢字文字数に対して読みが短すぎる場合は、読みの取りこぼし
			// （スマホの予測変換で「た」→「田中」のように一部の読みしか拾えていない等）とみなし、
			// この確定分は自動入力しない。判定は「読みの文字数 < 漢字文字数」。
			// これは完全な判定ではない（同数でも取りこぼす例があり、逆に拗音・促音・長音で
			// 正しい読みが漢字より短くなる例もある）。誤ったカナを送り状に載せる実害を避けるため、
			// 取りこぼしの疑いがあるものは書き込まず、手入力/確認を促す側に倒す。
			var readingTooShort = isConversion && reading.length < data.length;

			if ( readingTooShort ) {
				// 突き合わせ（reconcile）が壊れないよう text は残し、カナは持たせない。
				segments.push( { text: data, kana: '' } );
				pendingReading = '';
				// 手入力/復元済みの欄には触れない（見送りの注記も出さない）。
				if ( ! userOwnsTarget && ! frozen ) {
					markAutofilled( I18N.manual );
				}
				return;
			}

			segments.push( {
				text: data,
				kana: toKatakana( reading ),
			} );
			pendingReading = '';
			writeTarget( committedKana() );

			// 変換を伴う自動入力は読みを誤り得るため、確認を促す注記を出す
			// （直接かな入力・未変換確定は読みが確実なので注記しない）。
			if ( isConversion && ! userOwnsTarget && ! frozen ) {
				markAutofilled( I18N.confirm );
			}
		} );

		sourceEl.addEventListener( 'input', function ( e ) {
			if ( composing || ( e && e.isComposing ) ) {
				return;
			}

			// 氏名欄が空になったら自動生成分の蓄積をリセットする。ただしフリガナ欄をクリアするのは
			// 「自動管理中（ユーザーが手編集も復元もしていない）」のときだけにする。
			// force クリアにすると、入力記憶で復元済み/手入力済みのフリガナや、ブロック再描画で
			// ソース値が一瞬空になった場合にまで、ユーザーの値を消してしまうため行わない。
			if ( '' === sourceEl.value ) {
				segments = [];
				pendingReading = '';
				frozen = false;
				userOwnsTarget = false;
				writeTarget( '', true );
				hideNote();
				return;
			}

			// IMEを介さずカナ/かなを直接入力・貼り付けした場合に追従する（読みは確実なので注記は消す）。
			if ( isKanaOnly( sourceEl.value ) ) {
				segments = [ {
					text: sourceEl.value,
					kana: toKatakana( sourceEl.value ),
				} ];
				pendingReading = '';
				frozen = false;
				writeTarget( committedKana() );
				hideNote();
				return;
			}

			reconcile( sourceEl.value );
		} );
	}

	function bindAll() {
		PAIRS.forEach( function ( pair ) {
			var sourceEl = document.getElementById( pair.source );
			if ( ! sourceEl ) {
				return;
			}
			var targetEl = firstExisting( pair.targets || [] );
			if ( ! targetEl ) {
				return;
			}
			bindPair( sourceEl, targetEl );
		} );
	}

	function start() {
		bindAll();

		// ブロックチェックアウトの入力欄は後から描画され、配送先の表示切替でも出入りするため、
		// DOM変化のたびに（冪等に）バインドし直す。
		if ( window.MutationObserver ) {
			var scheduled = false;
			var observer = new MutationObserver( function () {
				if ( scheduled ) {
					return;
				}
				scheduled = true;
				window.requestAnimationFrame( function () {
					scheduled = false;
					bindAll();
				} );
			} );
			observer.observe( document.body, { childList: true, subtree: true } );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
