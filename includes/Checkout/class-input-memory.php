<?php
namespace Okuricart\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * #3 入力記憶: localStorage（この端末内のみ）で、次回訪問時に住所等の入力を省略できるようにする。
 * cookieは使わない（全リクエストでサーバへ送られPIIが漏れるため）。localStorageが使えない
 * 環境では保存しない。
 *
 * 方針（開発計画書§5-1の受入要件）:
 * - アカウント不要・この端末（ブラウザ）内のみに保存。サーバー・注文には一切保存しない。
 * - 既定OFF・明示的なopt-inチェックボックスでのみ有効化する。
 * - 決済情報は対象外（許可フィールドのホワイトリスト方式で構造的に除外する）。
 * - TTLは既定60日（計画書「30〜90日」の中間値）。設定画面（30〜90日）で変更でき、
 *   さらに `okuricart_input_memory_ttl_days` フィルタで上書きできる。
 * - 機能自体は設定画面で無効化できるが、同意チェックボックスの既定OFFは設定項目にしない（固定）。
 * - 手動クリア可能。
 *
 * PHP側の役割はホワイトリストと設定値を配布し、静的JSを読み込むことのみ。
 * 保存・読み出し・削除・既定値の適用は全てブラウザ側（assets/js/input-memory.js）で
 * 完結させ、本クラス自身は cookie もセッションも一切書き込まない
 * （＝「既定OFF」をサーバー側から破る余地を構造的に無くす）。
 */
class Input_Memory {

	/**
	 * 記憶対象フィールド（住所・氏名・電話・フリガナのみ）。
	 *
	 * ブロックチェックアウトの customerData（wc/store/cart）のキーをそのまま採用し、
	 * クラシックチェックアウトのDOM要素ID接尾辞は get_classic_suffix_map() で変換する。
	 * 決済関連のキーを絶対に含めないこと（JS側はこの配列に無いキーを一切読み書きしない
	 * ＝ホワイトリストがそのまま「決済情報を保存しない」の一次防衛線になる）。
	 *
	 * @return string[]
	 */
	public static function get_remembered_field_keys() {
		return array(
			'first_name',
			'last_name',
			'okuricart/kana-last-name',
			'okuricart/kana-first-name',
			'postcode',
			'state',
			'city',
			'address_1',
			'address_2',
			'phone',
		);
	}

	/**
	 * ブロックチェックアウトの customerData キー（例: okuricart/kana-last-name）→
	 * クラシックチェックアウトのDOM要素ID接尾辞（例: okuricart_kana_last_name）の対応表。
	 * 対応表に無いキーはそのままIDの接尾辞として使う（例: postcode → billing_postcode）。
	 *
	 * @return array<string, string>
	 */
	public static function get_classic_suffix_map() {
		return array(
			'okuricart/kana-last-name'  => 'okuricart_kana_last_name',
			'okuricart/kana-first-name' => 'okuricart_kana_first_name',
		);
	}

	/**
	 * 入力記憶のTTL（日数）。計画書は「30〜90日」を許容範囲としている。
	 *
	 * @return int
	 */
	public static function get_ttl_days() {
		/**
		 * 入力記憶のTTL（日数）。
		 *
		 * @param int $ttl_days 設定画面の値（既定60日・30〜90日）。
		 */
		return (int) apply_filters( 'okuricart_input_memory_ttl_days', \Okuricart\Admin\Settings::input_memory_ttl_days() );
	}

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue() {
		if ( ! \Okuricart\Admin\Settings::input_memory_enabled() ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		wp_enqueue_script(
			'okuricart-input-memory',
			OKURICART_URL . 'assets/js/input-memory.js',
			array( 'wp-data' ),
			OKURICART_VERSION,
			true
		);

		wp_enqueue_style(
			'okuricart-input-memory',
			OKURICART_URL . 'assets/css/input-memory.css',
			array(),
			OKURICART_VERSION
		);

		wp_localize_script(
			'okuricart-input-memory',
			'okuricartInputMemory',
			array(
				'fields'           => self::get_remembered_field_keys(),
				'classicSuffixMap' => self::get_classic_suffix_map(),
				'ttlDays'          => self::get_ttl_days(),
				'strings'          => array(
					'label' => __( 'Remember my details on this device (no need to re-enter next time)', 'okuricart' ),
					'note'  => __( 'Your name, address, and phone number are saved on this device only. Payment information is not saved. No account required.', 'okuricart' ),
					'clear' => __( 'Clear saved details', 'okuricart' ),
				),
			)
		);
	}
}
