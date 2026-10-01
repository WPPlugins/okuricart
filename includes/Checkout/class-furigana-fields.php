<?php
namespace Okuricart\Checkout;

use Okuricart\Admin\Settings;
use Okuricart\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PoC #1: ブロック/クラシック両チェックアウトへ「フリガナ（姓カナ/名カナ）」を追加する。
 *
 * WooCommerce の Additional Checkout Fields API（8.9+）はブロックチェックアウトの UI・保存は
 * 自動で担うが、コア側の表示ヘルパ（CheckoutFields::get_order_additional_fields_with_values）は
 * 注文の created_via が 'store-api' の場合しか値を返さない既知の制限がある
 * （classic checkout 経由の注文は値が保存されていても表示側が空を返す＝woocommerce/woocommerce#68156）。
 * そのため表示は自前で行い、order meta（_wc_billing/okuricart/kana-last-name 等）を直接読む
 * 一本の経路（get_last_name/get_first_name）に統一する。ブロック・クラシックどちらの注文でも
 * 同じ経路で正しく取得できることが本PoCの受入基準。
 *
 * 上記の制限は「注文確認（Thank you）ページ」にも及ぶ：このページの住所表示は
 * `woocommerce_order_details_after_customer_details` フックを発火させる従来テンプレートを
 * 経由せず、WooCommerce Blocksの `woocommerce/order-confirmation-billing-address` /
 * `-shipping-address` ブロックが直接HTMLを生成する。これらのブロックも内部で
 * `CheckoutFields::get_order_additional_fields_with_values()` を呼ぶため、classic checkout
 * 注文では同じ理由でカナが欠落する。自前描画のフックが対象外になる唯一の箇所のため、
 * `render_block_{$block_name}` フィルタで個別に補完する（inject_into_confirmation_block）。
 */
class Furigana_Fields {

	const FIELD_LAST  = 'okuricart/kana-last-name';
	const FIELD_FIRST = 'okuricart/kana-first-name';

	/**
	 * 表示順（ブロック: index／クラシック: priority）。姓(10)・名(20)の直後、郵便番号(65)より前。
	 */
	const PRIORITY_LAST  = 25;
	const PRIORITY_FIRST = 26;

	public static function init() {
		// 入力系（フィールド登録・クラシック追加・検証・保存・送信値正規化・自動カナ）は、
		// 設定でフリガナ欄をOFFにしたとき登録しない。他プラグイン（Japanized 等）が同種の欄を
		// 追加しているサイトで、欄が二重に出るのを避けられるようにする。表示系（下）は既存注文の
		// 値を出すために常に登録する。
		if ( Settings::kana_enabled() ) {
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ) );

			// クラシック（ショートコード）チェックアウト fallback。
			add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'add_classic_fields' ) );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_fields' ), 10, 2 );
			add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic_fields' ) );
			// 送信値そのもの（WooCommerceが顧客情報に保存し、次回の初期値になる）も全角カタカナに正規化する。
			foreach ( array( 'billing', 'shipping' ) as $type ) {
				foreach ( array( 'last_name', 'first_name' ) as $part ) {
					add_filter( "woocommerce_process_checkout_field_{$type}_okuricart_kana_{$part}", array( __CLASS__, 'sanitize_kana' ) );
				}
			}

			// UI/UX②: 氏名（漢字）→フリガナ 自動生成（フロントのチェックアウト）。
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_auto_kana' ) );
		}

		// 表示：管理画面・注文詳細（マイアカウント/サンクスページ）・メール。
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'render_admin_billing' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'render_admin_shipping' ) );
		add_action( 'woocommerce_order_details_after_customer_details', array( __CLASS__, 'render_order_details' ) );
		add_action( 'woocommerce_email_customer_details', array( __CLASS__, 'render_email_details' ), 20, 4 );

		// 表示：注文確認（Thank you）ページ（WooCommerce Blocksの住所ブロックはコアのフックの外で描画される）。
		add_filter( 'render_block_woocommerce/order-confirmation-billing-address', array( __CLASS__, 'inject_into_confirmation_block' ), 10, 2 );
		add_filter( 'render_block_woocommerce/order-confirmation-shipping-address', array( __CLASS__, 'inject_into_confirmation_block' ), 10, 2 );

		// 表示：Analytics > 注文のCSVエクスポート（WooCommerceコアが提供する唯一の注文CSV出力経路）。
		add_filter( 'woocommerce_report_orders_export_columns', array( __CLASS__, 'add_export_columns' ) );
		add_filter( 'woocommerce_report_orders_prepare_export_item', array( __CLASS__, 'add_export_item_data' ), 10, 2 );
		// 件数が1ページに収まる場合、Analytics はCSVをブラウザ側で表の列から生成し、上の2フィルタを通らない。
		// その経路でもフリガナ列が出るよう、REST応答に値を足し、表に「既定で非表示」の列として追加する。
		add_filter( 'woocommerce_rest_prepare_report_orders', array( __CLASS__, 'add_report_rest_data' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_analytics_columns' ) );
	}

	/* ------------------------------------------------------------------ *
	 * 氏名（漢字）→フリガナ 自動生成（UI/UX②）
	 * ------------------------------------------------------------------ */

	/**
	 * 漢字氏名欄→フリガナ欄 の対応（ソースID → 候補ターゲットID配列）。
	 * DOMのIDはチェックアウト種別で異なるため、ここ（＝フィールド定義の隣）で一元的に組み立てる。
	 * - クラシック: `billing_last_name` → `billing_okuricart_kana_last_name`
	 * - ブロック  : `billing-last_name` → `billing-okuricart/kana-last-name`
	 *   （ブロックの追加フィールドIDは `{住所種別}-{フィールドID}`。将来の書式変更に備え代替候補も渡す）
	 *
	 * @return array<int, array{source:string, targets:string[]}>
	 */
	public static function auto_kana_pairs() {
		$pairs = array();

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			// クラシック（ショートコード）チェックアウト。
			$pairs[] = array(
				'source'  => "{$type}_last_name",
				'targets' => array( "{$type}_okuricart_kana_last_name" ),
			);
			$pairs[] = array(
				'source'  => "{$type}_first_name",
				'targets' => array( "{$type}_okuricart_kana_first_name" ),
			);

			// ブロックチェックアウト（Additional Checkout Fields API）。
			$pairs[] = array(
				'source'  => "{$type}-last_name",
				'targets' => array( "{$type}-" . self::FIELD_LAST, "{$type}-okuricart-kana-last-name" ),
			);
			$pairs[] = array(
				'source'  => "{$type}-first_name",
				'targets' => array( "{$type}-" . self::FIELD_FIRST, "{$type}-okuricart-kana-first-name" ),
			);
		}

		return $pairs;
	}

	public static function enqueue_auto_kana() {
		if ( ! Settings::kana_auto_generate_enabled() ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		wp_enqueue_script(
			'okuricart-furigana-autokana',
			OKURICART_URL . 'assets/js/furigana-autokana.js',
			array(),
			OKURICART_VERSION,
			true
		);

		wp_localize_script(
			'okuricart-furigana-autokana',
			'okuricartAutoKana',
			array(
				'pairs' => self::auto_kana_pairs(),
				'i18n'  => array(
					// 変換を伴う自動入力後に確認を促す注記（P1-4）。読みは誤り得るため。
					'confirm' => __( 'Please check the auto-filled furigana.', 'okuricart' ),
					// 予測変換等で読みを取りこぼし自動入力を見送ったときの注記（P1-4）。
					'manual'  => __( 'Furigana could not be filled in automatically. Please check and enter it.', 'okuricart' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * ブロックチェックアウト（Additional Checkout Fields API）
	 * ------------------------------------------------------------------ */

	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		// 登録は Compat::register_checkout_field() 経由（okuricart_checkout_field_registered を発火し、
		// 有料版が同じ順序規約でフィールドを足せるようにする）。

		// 配置：フリガナは氏名の直後に置く。住所フォームはフィールドの `index` 昇順で描画され、
		// 追加フィールドは既定で末尾（電話の後ろ）に回る。`index` は Additional Checkout Fields API の
		// 公式オプションではないが、登録時の wp_parse_args でそのまま保持され、コアフィールドの
		// index（JPロケール: 姓10・名20・郵便番号65…）と同じ基準で並べ替えられる（WC 11.2で確認）。
		// 将来のWCで無視されても末尾に表示されるだけで機能は壊れない。クラシック側の priority と揃える。
		Compat::register_checkout_field(
			array(
				'id'                => self::FIELD_LAST,
				'label'             => __( 'Last name (furigana)', 'okuricart' ),
				'location'          => 'address',
				'type'              => 'text',
				'index'             => self::PRIORITY_LAST,
				'required'          => Settings::kana_required(),
				'sanitize_callback' => array( __CLASS__, 'sanitize_kana' ),
				'validate_callback' => array( __CLASS__, 'validate_kana' ),
			)
		);

		Compat::register_checkout_field(
			array(
				'id'                => self::FIELD_FIRST,
				'label'             => __( 'First name (furigana)', 'okuricart' ),
				'location'          => 'address',
				'type'              => 'text',
				'index'             => self::PRIORITY_FIRST,
				'required'          => Settings::kana_required(),
				'sanitize_callback' => array( __CLASS__, 'sanitize_kana' ),
				'validate_callback' => array( __CLASS__, 'validate_kana' ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * クラシック（ショートコード）チェックアウト fallback
	 * ------------------------------------------------------------------ */

	public static function add_classic_fields( $fields ) {
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( empty( $fields[ $type ] ) ) {
				continue;
			}

			$fields[ $type ][ "{$type}_okuricart_kana_last_name" ]  = array(
				'label'    => __( 'Last name (furigana)', 'okuricart' ),
				'required' => Settings::kana_required(),
				'type'     => 'text',
				'class'    => array( 'form-row-first' ),
				'priority' => self::PRIORITY_LAST,
			);
			$fields[ $type ][ "{$type}_okuricart_kana_first_name" ] = array(
				'label'    => __( 'First name (furigana)', 'okuricart' ),
				'required' => Settings::kana_required(),
				'type'     => 'text',
				'class'    => array( 'form-row-last' ),
				'priority' => self::PRIORITY_FIRST,
			);
		}

		return $fields;
	}

	public static function validate_classic_fields( $data, $errors ) {
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			// 配送先を別指定していない場合、shipping_* はPOSTされない。
			if ( 'shipping' === $type && empty( $_POST['ship_to_different_address'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			foreach ( array( 'last_name', 'first_name' ) as $part ) {
				$key = "{$type}_okuricart_kana_{$part}";
				if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					continue;
				}

				// sanitize_kana() が値をサニタイズする（静的解析はカスタム関数をサニタイザーとして認識できないための誤検知）。
				$value  = self::sanitize_kana( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$labels = array(
					'last_name'  => __( 'Last name (furigana)', 'okuricart' ),
					'first_name' => __( 'First name (furigana)', 'okuricart' ),
				);
				$label  = 'shipping' === $type
					/* translators: %s: field label. */
					? sprintf( __( 'Shipping %s', 'okuricart' ), $labels[ $part ] )
					/* translators: %s: field label. */
					: sprintf( __( 'Billing %s', 'okuricart' ), $labels[ $part ] );
				$result = self::validate_kana( $value, array( 'label' => $label ) );
				if ( is_wp_error( $result ) ) {
					$errors->add( 'validation', $result->get_error_message() );
				}
			}
		}
	}

	public static function save_classic_fields( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			// 配送先を別指定していない場合、shipping_* のフリガナ欄は空でPOSTされる（validate_classic_fieldsと同じ扱い）。
			// WooCommerce は配送先住所を請求先からコピーするので、フリガナも請求先のものを配送先へコピーする
			// （ブロックチェックアウトの注文と同じく、お届け先フリガナが常に埋まった状態に揃える）。
			if ( 'shipping' === $type && empty( $_POST['ship_to_different_address'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				if ( $order->has_shipping_address() ) {
					foreach ( array( self::FIELD_LAST, self::FIELD_FIRST ) as $field_id ) {
						$order->update_meta_data( self::meta_key( $field_id, 'shipping' ), $order->get_meta( self::meta_key( $field_id, 'billing' ) ) );
					}
				}
				continue;
			}

			foreach (
				array(
					'last'  => self::FIELD_LAST,
					'first' => self::FIELD_FIRST,
				) as $part => $field_id
			) {
				$key = "{$type}_okuricart_kana_{$part}_name";
				if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					continue;
				}

				// sanitize_kana() が値をサニタイズする（静的解析はカスタム関数をサニタイザーとして認識できないための誤検知）。
				$value = self::sanitize_kana( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$order->update_meta_data( self::meta_key( $field_id, $type ), $value );
			}
		}

		$order->save();
	}

	/* ------------------------------------------------------------------ *
	 * サニタイズ／バリデーション（ブロック・クラシック共通）
	 * ------------------------------------------------------------------ */

	/**
	 * 半角カナ→全角カナ・ひらがな→カタカナに正規化する。
	 * （ヤマトB2の宛先名カナ列は半角カナ想定だが、チェックアウト保存時は全角カタカナに統一し、
	 *   送り状CSV生成時（R2）に半角変換する＝正規化の基準を1箇所に保つ）
	 */
	public static function sanitize_kana( $value ) {
		$value = (string) $value;
		$value = mb_convert_kana( $value, 'KVC', 'UTF-8' );
		// 連続する全角空白は1つに畳む。
		$value = preg_replace( '/\x{3000}+/u', '　', $value );
		// 先頭・末尾の空白（半角・全角の両方）を除去する。PHPの trim() は全角空白(U+3000)を
		// 削らないため、明示的に取り除く（先頭/末尾に全角空白が残ると宛名整形が崩れる）。
		$value = preg_replace( '/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $value );
		return $value;
	}

	/**
	 * 全角カタカナ→半角カタカナ（送り状 CSV 用。ヤマト B2 クラウドの宛先名カナ列は半角）。
	 * 全角空白は半角空白に、全角英数は半角に揃える。正規化の基準を無料版のこの1箇所に保ち、
	 * 有料版（送り状 CSV）はここを呼ぶ（R2 作業指示書 §2-2）。
	 *
	 * @param string $value 全角カタカナ（sanitize_kana() 済みを想定。ひらがなが混じっていてもカタカナ化する）。
	 * @return string
	 */
	public static function to_half_width_kana( $value ) {
		$value = (string) $value;
		// C: ひらがな→全角カタカナ（k と同時指定できないため2段階）、k: 全角カタカナ→半角カタカナ、a: 全角英数→半角英数。
		$value = mb_convert_kana( $value, 'C', 'UTF-8' );
		$value = mb_convert_kana( $value, 'ka', 'UTF-8' );
		$value = str_replace( '　', ' ', $value );

		/**
		 * 半角カナ変換の結果。送り状フォーマットごとの微調整（長音の扱い等）に使う。
		 *
		 * @since 0.3.0
		 * @param string $value 半角カタカナ。
		 */
		return (string) apply_filters( 'okuricart_kana_half_width', $value );
	}

	/**
	 * フリガナ1項目（セイ/メイ）の最大文字数。ヤマトB2等の送り状の氏名カナ列に収まる範囲に収め、
	 * 異常に長い入力（DoS・表示崩れ）を防ぐ。
	 */
	const MAX_KANA_LENGTH = 64;

	/**
	 * @param string $value 正規化済みの値。
	 * @param array  $field フィールド定義（ブロックは WooCommerce が渡す。label をエラー文に使う）。
	 * @return \WP_Error|null
	 */
	public static function validate_kana( $value, $field = array() ) {
		if ( '' === $value ) {
			return null;
		}

		if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_KANA_LENGTH ) {
			return new \WP_Error(
				'okuricart_kana_too_long',
				sprintf(
					/* translators: %d: maximum number of characters. */
					__( 'Furigana must be %d characters or fewer.', 'okuricart' ),
					self::MAX_KANA_LENGTH
				)
			);
		}

		// 許可文字はカタカナ全体（中点・長音符・繰り返し記号ヽヾを含む U+30A1〜U+30FE の範囲）と、
		// 区切りの空白（半角・全角）。フロントの自動カナ（isKanaOnly）が許可する集合と一致させている。
		if ( ! preg_match( '/^[\x{30A1}-\x{30FE}\x{3000} ]+$/u', $value ) ) {
			$label = is_array( $field ) && ! empty( $field['label'] ) ? $field['label'] : '';
			return new \WP_Error(
				'okuricart_invalid_kana',
				'' !== $label
					/* translators: %s: field label, e.g. セイ（フリガナ）. */
					? sprintf( __( 'Please enter %s in katakana.', 'okuricart' ), $label )
					: __( 'Please enter in katakana.', 'okuricart' )
			);
		}

		return null;
	}

	/* ------------------------------------------------------------------ *
	 * 読み出し（管理画面・注文詳細・メール・将来のCSV出力すべてがここを経由する）
	 * ------------------------------------------------------------------ */

	public static function meta_key( $field_id, $address_type = 'billing' ) {
		$prefix = 'shipping' === $address_type ? '_wc_shipping/' : '_wc_billing/';
		return $prefix . $field_id;
	}

	public static function get_last_name( \WC_Order $order, $address_type = 'billing' ) {
		return (string) $order->get_meta( self::meta_key( self::FIELD_LAST, $address_type ) );
	}

	public static function get_first_name( \WC_Order $order, $address_type = 'billing' ) {
		return (string) $order->get_meta( self::meta_key( self::FIELD_FIRST, $address_type ) );
	}

	public static function get_full_kana( \WC_Order $order, $address_type = 'billing' ) {
		$last  = self::get_last_name( $order, $address_type );
		$first = self::get_first_name( $order, $address_type );

		// 「別の住所へ配送」をOFFにした注文は、WooCommerceが請求先の氏名を配送先へコピーする一方、
		// 配送先フリガナは保存されない（validate/save_classic_fields が shipping をスキップするため）。
		// この場合、配送先氏名が請求先氏名と一致するなら請求先フリガナで補完する。
		// これを入れないと、Analytics CSV の配送先カナ列やR2の送り状（配送先カナ必須）が空になる。
		if ( 'shipping' === $address_type && '' === trim( $last . $first ) && self::shipping_name_matches_billing( $order ) ) {
			return self::get_full_kana( $order, 'billing' );
		}

		return trim( $last . ' ' . $first );
	}

	/**
	 * 配送先の氏名が請求先の氏名と同一か（＝「別の住所へ配送」OFFでコピーされた状態か）。
	 */
	private static function shipping_name_matches_billing( \WC_Order $order ) {
		$ship_last  = $order->get_shipping_last_name();
		$ship_first = $order->get_shipping_first_name();

		// 配送先氏名が空（配送先住所を持たない注文）なら請求先で代替してよい。
		if ( '' === trim( $ship_last . $ship_first ) ) {
			return true;
		}

		return $ship_last === $order->get_billing_last_name()
			&& $ship_first === $order->get_billing_first_name();
	}

	/**
	 * store-api（ブロックチェックアウト）経由の注文は、WooCommerceコア自身が
	 * 住所ブロック内にフリガナを自動表示する（注文詳細・メールとも）。
	 * その場合に自前描画を重ねると二重表示になるため抑止する。
	 * classic checkout 経由（created_via !== 'store-api'）はコア側が表示しない
	 * 既知の制限（woocommerce/woocommerce#68156）があるため、その場合のみ自前描画する。
	 */
	private static function core_display_covers_order( \WC_Order $order ) {
		return 'store-api' === $order->get_created_via();
	}

	/* ------------------------------------------------------------------ *
	 * 表示
	 * ------------------------------------------------------------------ */

	public static function render_admin_billing( $order ) {
		self::render_admin_block( $order, 'billing' );
	}

	public static function render_admin_shipping( $order ) {
		self::render_admin_block( $order, 'shipping' );
	}

	private static function render_admin_block( $order, $address_type ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$kana = self::get_full_kana( $order, $address_type );
		if ( '' === $kana ) {
			return;
		}

		printf(
			'<p class="okuricart-kana"><strong>%s:</strong> %s</p>',
			esc_html__( 'Furigana', 'okuricart' ),
			esc_html( $kana )
		);
	}

	public static function render_order_details( $order ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$billing_kana  = self::get_full_kana( $order, 'billing' );
		$shipping_kana = self::get_full_kana( $order, 'shipping' );

		if ( '' === $billing_kana && '' === $shipping_kana ) {
			return;
		}

		echo '<section class="okuricart-kana-details">';
		if ( '' !== $billing_kana ) {
			printf(
				'<p><strong>%s:</strong> %s</p>',
				esc_html__( 'Billing furigana', 'okuricart' ),
				esc_html( $billing_kana )
			);
		}
		if ( '' !== $shipping_kana && $shipping_kana !== $billing_kana ) {
			printf(
				'<p><strong>%s:</strong> %s</p>',
				esc_html__( 'Shipping furigana', 'okuricart' ),
				esc_html( $shipping_kana )
			);
		}
		echo '</section>';
	}

	// $email は未使用だが、woocommerce_email_customer_details フックの引数（4つ）と
	// シグネチャを一致させておくために宣言だけ残す。
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	public static function render_email_details( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$billing_kana  = self::get_full_kana( $order, 'billing' );
		$shipping_kana = self::get_full_kana( $order, 'shipping' );

		if ( '' === $billing_kana && '' === $shipping_kana ) {
			return;
		}

		if ( $plain_text ) {
			if ( '' !== $billing_kana ) {
				echo esc_html__( 'Billing furigana', 'okuricart' ) . ': ' . esc_html( $billing_kana ) . "\n";
			}
			if ( '' !== $shipping_kana && $shipping_kana !== $billing_kana ) {
				echo esc_html__( 'Shipping furigana', 'okuricart' ) . ': ' . esc_html( $shipping_kana ) . "\n";
			}
			return;
		}

		self::render_order_details( $order );
	}

	/* ------------------------------------------------------------------ *
	 * 注文確認（Thank you）ページ（WooCommerce Blocks 住所ブロック）
	 * ------------------------------------------------------------------ */

	public static function inject_into_confirmation_block( $block_content, $block ) {
		if ( '' === trim( (string) $block_content ) ) {
			return $block_content;
		}

		$order_id = absint( get_query_var( 'order-received' ) );
		if ( ! $order_id ) {
			return $block_content;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return $block_content;
		}

		$is_shipping  = false !== strpos( (string) $block['blockName'], 'shipping' );
		$address_type = $is_shipping ? 'shipping' : 'billing';
		$kana         = self::get_full_kana( $order, $address_type );

		if ( '' === $kana ) {
			return $block_content;
		}

		$label = $is_shipping
			? __( 'Shipping furigana', 'okuricart' )
			: __( 'Billing furigana', 'okuricart' );

		// コアの render_additional_field と同じ dt/dd マークアップに揃える
		// （ラベルへのコロン付与はコア側CSSの dt::after が担うため、ここでは付けない）。
		$insertion = sprintf(
			'<dl class="wc-block-components-additional-fields-list okuricart-kana"><dt>%s</dt><dd>%s</dd></dl>',
			esc_html( $label ),
			esc_html( $kana )
		);

		$closing_tag_pos = strrpos( $block_content, '</div>' );
		if ( false === $closing_tag_pos ) {
			return $block_content . $insertion;
		}

		return substr_replace( $block_content, $insertion, $closing_tag_pos, 0 );
	}

	/* ------------------------------------------------------------------ *
	 * Analytics > 注文 CSVエクスポート
	 * ------------------------------------------------------------------ */

	public static function add_export_columns( $columns ) {
		$columns['okuricart_billing_kana']  = __( 'Billing furigana', 'okuricart' );
		$columns['okuricart_shipping_kana'] = __( 'Shipping furigana', 'okuricart' );
		return $columns;
	}

	/**
	 * Analytics > 注文 のREST応答（表・ブラウザ側CSVの元データ）にフリガナを追加する。
	 *
	 * @param \WP_REST_Response $response 応答。
	 * @param array             $report   1行分のレポートデータ（order_id を含む）。
	 * @return \WP_REST_Response
	 */
	public static function add_report_rest_data( $response, $report ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$data = $response->get_data();
		$data = self::add_export_item_data( is_array( $data ) ? $data : array(), is_array( $report ) ? $report : array() );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Analytics（wc-admin）画面にだけ、注文レポート表へフリガナ列を足すスクリプトを読み込む。
	 *
	 * @param string $hook_suffix 管理画面のフック名。
	 */
	public static function enqueue_analytics_columns( $hook_suffix ) {
		unset( $hook_suffix );
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 画面判定のみ。
		if ( 'wc-admin' !== $page || ! current_user_can( 'view_woocommerce_reports' ) ) {
			return;
		}

		wp_enqueue_script(
			'okuricart-analytics-kana-columns',
			OKURICART_URL . 'assets/js/analytics-kana-columns.js',
			array( 'wp-hooks' ),
			OKURICART_VERSION,
			true
		);

		wp_localize_script(
			'okuricart-analytics-kana-columns',
			'okuricartAnalyticsKana',
			array( 'columns' => self::analytics_extra_columns() )
		);
	}

	/**
	 * Analytics > 注文 の表へ足す列（フリガナ＋他モジュール）。表とブラウザ側 CSV の列定義に使う。
	 *
	 * @return array<string, string> 列キー => ラベル。
	 */
	public static function analytics_extra_columns() {
		/**
		 * Analytics > 注文 の表（既定で非表示の列）に足す列。値は各モジュールが
		 * woocommerce_rest_prepare_report_orders で REST 応答に載せる。
		 *
		 * @since 0.3.0
		 * @param array<string, string> $columns 列キー => ラベル。
		 */
		return (array) apply_filters( 'okuricart_analytics_extra_columns', self::add_export_columns( array() ) );
	}

	public static function add_export_item_data( $export_item, $item ) {
		$order = ! empty( $item['order_id'] ) ? wc_get_order( $item['order_id'] ) : false;

		$export_item['okuricart_billing_kana']  = $order instanceof \WC_Order ? self::get_full_kana( $order, 'billing' ) : '';
		$export_item['okuricart_shipping_kana'] = $order instanceof \WC_Order ? self::get_full_kana( $order, 'shipping' ) : '';

		return $export_item;
	}
}
