<?php
namespace Okuricart\Noshi;

use Okuricart\Admin\Settings;
use Okuricart\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * F-2（R1）: のし受付 ―「のしを希望する」チェック＋自由記入（表書き・名入れなど）を
 * ブロック／クラシック両チェックアウトの「注文単位の追加情報」欄に追加する。
 *
 * 形式はフリガナ（Checkout\Furigana_Fields）と同じ Additional Checkout Fields API（WooCommerce 8.9+）を
 * 使い、location は 'order'（注文単位）。住所単位にはしない。
 *
 * 表示について（フリガナと同じ制限）: コアの表示ヘルパ
 * CheckoutFields::get_order_additional_fields_with_values() は created_via が 'store-api' の注文しか
 * 値を返さない（woocommerce/woocommerce#68156）。そのため
 *  - store-api（ブロックチェックアウト）注文: コアが「Additional information」として
 *    管理画面（配送欄の下）・メール（woocommerce_email_customer_details）・注文詳細
 *    （woocommerce_order_details_after_customer_details）・注文確認ブロックに表示する → 自前描画を抑止。
 *  - それ以外（クラシック）: コアは何も出さないので自前で描画する。
 * どちらの経路でも表示は「1回ずつ・重複ゼロ」になる。
 *
 * のしのフル機能（用途→表書き/水引 自動整合・名入れ構造化・縦書きプレビュー・明細行単位・課金）は
 * R3（有料版）。ここは受付のみで、保存先は order meta（_wc_other/okuricart/noshi-*）に留める。
 */
class Noshi_Request_Fields {

	const FIELD_REQUESTED = 'okuricart/noshi-requested';
	// 表書きと名入れを別欄にする（0.6.0）。noshi-note は 0.5.0 以前の注文の表示用に残す（入力には使わない）。
	const FIELD_OMOTEGAKI = 'okuricart/noshi-omotegaki';
	const FIELD_NAIRE     = 'okuricart/noshi-naire';
	const FIELD_NOTE      = 'okuricart/noshi-note';

	/**
	 * クラシックチェックアウトの input name（'order' セクション）。
	 * Additional Checkout Fields API のIDに含まれる '/' と '-' は input name に使えないため別名にする。
	 */
	const CLASSIC_REQUESTED = 'okuricart_noshi_requested';
	const CLASSIC_OMOTEGAKI = 'okuricart_noshi_omotegaki';
	const CLASSIC_NAIRE     = 'okuricart_noshi_naire';

	/**
	 * クラシックの 'order' セクション内の表示順。order_comments（priority 未指定）の後ろに並ぶ。
	 */
	const PRIORITY_REQUESTED = 20;
	const PRIORITY_OMOTEGAKI = 30;
	const PRIORITY_NAIRE     = 40;

	/**
	 * 各自由記入の最大文字数。
	 */
	const MAX_NOTE_LENGTH = 200;

	/**
	 * 店舗が「注文メモ」（order_comments）を有効にしているか。force_order_section() が
	 * woocommerce_enable_order_notes_field フィルタの入力値（＝店舗設定＋他プラグインの判断）を記録する。
	 * null はフィルタ未通過（設定値から直接判定する）。
	 *
	 * @var bool|null
	 */
	private static $order_notes_enabled = null;

	public static function init() {
		// 入力系（フィールド登録・クラシック追加・検証・保存）は、設定でのし受付をOFFにしたとき登録しない
		// （ギフト用途でない店舗向け）。表示系（下）は既存注文の値を出すために常に登録する。
		if ( Settings::noshi_request_enabled() ) {
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ) );

			// クラシック（ショートコード）チェックアウト fallback。
			// クラシックのテンプレート（checkout/form-shipping.php）は WC 8.9〜10.x で 'order' セクション全体を
			// woocommerce_enable_order_notes_field（既定＝設定「注文メモを有効化」）で囲むため、注文メモOFFの店舗では
			// のし欄も描画されない。のし受付ONの間はセクションの描画を強制し、注文メモ自体の有無は
			// add_classic_fields() 側で店舗の設定どおりに保つ（order_comments を外す）。
			add_filter( 'woocommerce_enable_order_notes_field', array( __CLASS__, 'force_order_section' ), PHP_INT_MAX );
			add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'add_classic_fields' ) );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_fields' ), 10, 2 );
			add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic_fields' ) );
		}

		// 表示：管理注文詳細・メール・注文詳細（マイアカウント／サンクスページ／注文確認ブロックの合計表）。
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin' ) );
		// メールはコアの注文メタ欄（WC_Emails::order_meta）に載せ、コアのメールスタイルに揃える。
		add_filter( 'woocommerce_email_order_meta_fields', array( __CLASS__, 'add_email_meta_fields' ), 10, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'render_order_details' ) );

		// 表示：Analytics > 注文 の CSV エクスポート／表（フリガナと同じ3経路）。
		add_filter( 'woocommerce_report_orders_export_columns', array( __CLASS__, 'add_export_columns' ) );
		add_filter( 'woocommerce_report_orders_prepare_export_item', array( __CLASS__, 'add_export_item_data' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_report_orders', array( __CLASS__, 'add_report_rest_data' ), 10, 2 );
		add_filter( 'okuricart_analytics_extra_columns', array( __CLASS__, 'add_export_columns' ) );
	}

	/* ------------------------------------------------------------------ *
	 * ブロックチェックアウト（Additional Checkout Fields API）
	 * ------------------------------------------------------------------ */

	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		Compat::register_checkout_field(
			array(
				'id'       => self::FIELD_REQUESTED,
				'label'    => __( 'Request noshi', 'okuricart' ),
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);

		Compat::register_checkout_field(
			array(
				'id'                => self::FIELD_OMOTEGAKI,
				'label'             => __( 'Inscription (upper noshi)', 'okuricart' ),
				'location'          => 'order',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'maxLength' => self::MAX_NOTE_LENGTH,
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize_note' ),
				'validate_callback' => array( __CLASS__, 'validate_note' ),
			)
		);

		Compat::register_checkout_field(
			array(
				'id'                => self::FIELD_NAIRE,
				'label'             => __( 'Name (lower noshi)', 'okuricart' ),
				'location'          => 'order',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'maxLength' => self::MAX_NOTE_LENGTH,
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize_note' ),
				'validate_callback' => array( __CLASS__, 'validate_note' ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * クラシック（ショートコード）チェックアウト fallback
	 * ------------------------------------------------------------------ */

	/**
	 * woocommerce_enable_order_notes_field: 'order' セクションの描画を強制する（のし欄を出すため）。
	 * 入力値（店舗設定＋他プラグインの判断）は記録しておき、add_classic_fields() で注文メモの有無に反映する。
	 *
	 * @param mixed $enabled フィルタの入力値。
	 * @return true
	 */
	public static function force_order_section( $enabled ) {
		self::$order_notes_enabled = (bool) $enabled;
		return true;
	}

	/**
	 * 店舗が注文メモ（order_comments）を有効にしているか。
	 */
	private static function order_notes_enabled() {
		if ( null !== self::$order_notes_enabled ) {
			return self::$order_notes_enabled;
		}
		return 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' );
	}

	public static function add_classic_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		if ( empty( $fields['order'] ) || ! is_array( $fields['order'] ) ) {
			$fields['order'] = array();
		}

		// force_order_section() で描画を強制した結果、注文メモOFFの店舗でも WC_Checkout が order_comments を
		// 足してくるため、店舗の設定どおりに外す（のし欄だけを残す）。
		if ( ! self::order_notes_enabled() ) {
			unset( $fields['order']['order_comments'] );
		}

		$fields['order'][ self::CLASSIC_REQUESTED ] = array(
			'label'    => __( 'Request noshi', 'okuricart' ),
			'required' => false,
			'type'     => 'checkbox',
			'class'    => array( 'form-row-wide', 'okuricart-noshi-requested' ),
			'priority' => self::PRIORITY_REQUESTED,
		);
		$fields['order'][ self::CLASSIC_OMOTEGAKI ] = array(
			'label'     => __( 'Inscription (upper noshi)', 'okuricart' ),
			'required'  => false,
			'type'      => 'text',
			'class'     => array( 'form-row-wide', 'okuricart-noshi-omotegaki' ),
			'priority'  => self::PRIORITY_OMOTEGAKI,
			'maxlength' => self::MAX_NOTE_LENGTH,
		);
		$fields['order'][ self::CLASSIC_NAIRE ]     = array(
			'label'     => __( 'Name (lower noshi)', 'okuricart' ),
			'required'  => false,
			'type'      => 'text',
			'class'     => array( 'form-row-wide', 'okuricart-noshi-naire' ),
			'priority'  => self::PRIORITY_NAIRE,
			'maxlength' => self::MAX_NOTE_LENGTH,
		);

		return $fields;
	}

	/**
	 * @param array     $data   チェックアウトの投稿データ（未使用。フックのシグネチャ合わせ）。
	 * @param \WP_Error $errors エラー集約先。
	 */
	public static function validate_classic_fields( $data, $errors ) {
		unset( $data );
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}

		$targets = array(
			self::CLASSIC_OMOTEGAKI => __( 'Inscription (upper noshi)', 'okuricart' ),
			self::CLASSIC_NAIRE     => __( 'Name (lower noshi)', 'okuricart' ),
		);
		foreach ( $targets as $input => $label ) {
			if ( ! isset( $_POST[ $input ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce が process_checkout() で nonce を検証済み。
				continue;
			}
			// sanitize_note() が値をサニタイズする（静的解析はカスタム関数をサニタイザーとして認識できないための誤検知）。
			$value  = self::sanitize_note( wp_unslash( $_POST[ $input ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$result = self::validate_note( $value, array( 'label' => $label ) );
			if ( is_wp_error( $result ) ) {
				$errors->add( 'validation', $result->get_error_message() );
			}
		}
	}

	public static function save_classic_fields( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// チェックボックス: コアのブロック側と同じく、ON は '1' を保存する。OFF は保存しない（メタを残さない）。
		if ( ! empty( $_POST[ self::CLASSIC_REQUESTED ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce が process_checkout() で nonce を検証済み。
			$order->update_meta_data( self::meta_key( self::FIELD_REQUESTED ), '1' );
		} else {
			$order->delete_meta_data( self::meta_key( self::FIELD_REQUESTED ) );
		}

		$inputs = array(
			self::CLASSIC_OMOTEGAKI => self::FIELD_OMOTEGAKI,
			self::CLASSIC_NAIRE     => self::FIELD_NAIRE,
		);
		foreach ( $inputs as $input => $field_id ) {
			if ( ! isset( $_POST[ $input ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}
			// sanitize_note() が値をサニタイズする（静的解析はカスタム関数をサニタイザーとして認識できないための誤検知）。
			$value = self::sanitize_note( wp_unslash( $_POST[ $input ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' !== $value ) {
				$order->update_meta_data( self::meta_key( $field_id ), $value );
			} else {
				$order->delete_meta_data( self::meta_key( $field_id ) );
			}
		}

		$order->save();
	}

	/* ------------------------------------------------------------------ *
	 * サニタイズ／バリデーション（ブロック・クラシック共通）
	 * ------------------------------------------------------------------ */

	/**
	 * 自由記入を1行のプレーンテキストに正規化する（タグ除去・改行/連続空白の畳み込み・前後空白の除去）。
	 * PHP の trim() は全角空白(U+3000)を削らないため、明示的に取り除く。
	 *
	 * @param mixed $value 入力値。
	 * @return string
	 */
	public static function sanitize_note( $value ) {
		$value = sanitize_text_field( (string) $value );
		$value = preg_replace( '/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $value );
		return (string) $value;
	}

	/**
	 * @param string $value 正規化済みの値。
	 * @param array  $field フィールド定義（ブロックは WooCommerce が渡す。label をエラー文に使う）。
	 * @return \WP_Error|null
	 */
	public static function validate_note( $value, $field = array() ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return null;
		}

		if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_NOTE_LENGTH ) {
			$label = is_array( $field ) && ! empty( $field['label'] ) ? $field['label'] : __( 'Noshi request', 'okuricart' );
			return new \WP_Error(
				'okuricart_noshi_note_too_long',
				sprintf(
					/* translators: 1: field label, 2: maximum number of characters. */
					__( '%1$s must be %2$d characters or fewer.', 'okuricart' ),
					$label,
					self::MAX_NOTE_LENGTH
				)
			);
		}

		return null;
	}

	/* ------------------------------------------------------------------ *
	 * 読み出し（管理画面・注文詳細・メールすべてがここを経由する）
	 * ------------------------------------------------------------------ */

	/**
	 * 'order' ロケーションの追加フィールドは、コア（CheckoutFields::get_group_key('other')）と同じく
	 * `_wc_other/{field_id}` に保存される。ブロック・クラシックとも同じキーを使う。
	 */
	public static function meta_key( $field_id ) {
		return '_wc_other/' . $field_id;
	}

	/**
	 * のし希望か。コアのブロック側は '1'（真偽値が '1'/'' として保存される場合も含む）を保存するため、
	 * 真として解釈できる表現をまとめて受け付ける。
	 */
	public static function is_requested( \WC_Order $order ) {
		$value = $order->get_meta( self::meta_key( self::FIELD_REQUESTED ) );
		if ( true === $value ) {
			return true;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes' ), true );
	}

	public static function get_omotegaki( \WC_Order $order ) {
		return self::sanitize_note( $order->get_meta( self::meta_key( self::FIELD_OMOTEGAKI ) ) );
	}

	public static function get_naire( \WC_Order $order ) {
		return self::sanitize_note( $order->get_meta( self::meta_key( self::FIELD_NAIRE ) ) );
	}

	/**
	 * 0.5.0 以前の注文の「のしのご希望」（表書き・名入れ統合欄）。新規注文では使わない（後方互換の表示用）。
	 */
	public static function get_note( \WC_Order $order ) {
		return self::sanitize_note( $order->get_meta( self::meta_key( self::FIELD_NOTE ) ) );
	}

	/**
	 * store-api（ブロックチェックアウト）経由の注文は、WooCommerce コア自身が「Additional information」として
	 * 管理画面・注文詳細・メール・注文確認ブロックに表示する。その場合に自前描画を重ねると二重表示になる
	 * ため抑止する。classic checkout 経由（created_via !== 'store-api'）はコア側が表示しない既知の制限
	 * （woocommerce/woocommerce#68156）があるため、その場合のみ自前描画する。
	 */
	private static function core_display_covers_order( \WC_Order $order ) {
		return 'store-api' === $order->get_created_via();
	}

	/**
	 * 表示行（ラベル => 値）。表示すべきものが無ければ空配列。
	 *
	 * @return array<string, string>
	 */
	private static function display_rows( \WC_Order $order ) {
		$requested = self::is_requested( $order );
		$omotegaki = self::get_omotegaki( $order );
		$naire     = self::get_naire( $order );
		$note      = self::get_note( $order ); // 0.5.0 以前の注文のみ。

		if ( ! $requested && '' === $omotegaki && '' === $naire && '' === $note ) {
			return array();
		}

		$rows = array(
			__( 'Noshi', 'okuricart' ) => $requested ? __( 'Requested', 'okuricart' ) : __( 'Not requested', 'okuricart' ),
		);
		if ( '' !== $omotegaki ) {
			$rows[ __( 'Inscription', 'okuricart' ) ] = $omotegaki;
		}
		if ( '' !== $naire ) {
			$rows[ __( 'Name', 'okuricart' ) ] = $naire;
		}
		if ( '' !== $note ) {
			$rows[ __( 'Noshi request', 'okuricart' ) ] = $note;
		}

		return $rows;
	}

	/* ------------------------------------------------------------------ *
	 * 表示
	 * ------------------------------------------------------------------ */

	/**
	 * 管理画面 > 注文編集 > 「一般」列の下（woocommerce_admin_order_data_after_order_details）。
	 */
	public static function render_admin( $order ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$rows = self::display_rows( $order );
		if ( empty( $rows ) ) {
			return;
		}

		echo '<div class="okuricart-noshi">';
		foreach ( $rows as $label => $value ) {
			printf(
				'<p class="form-field form-field-wide"><strong>%s:</strong> %s</p>',
				esc_html( $label ),
				esc_html( $value )
			);
		}
		echo '</div>';
	}

	/**
	 * 注文詳細（マイアカウント・thankyou.php・注文確認ブロックの合計表）: woocommerce_order_details_after_order_table。
	 */
	public static function render_order_details( $order ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$rows = self::display_rows( $order );
		if ( empty( $rows ) ) {
			return;
		}

		echo '<section class="okuricart-noshi-details">';
		foreach ( $rows as $label => $value ) {
			printf(
				'<p><strong>%s:</strong> %s</p>',
				esc_html( $label ),
				esc_html( $value )
			);
		}
		echo '</section>';
	}

	/**
	 * メール: コアの注文メタ欄（woocommerce_email_order_meta_fields）に「のし」「のしのご希望」を載せる。
	 * コアが HTML は <p><strong>label:</strong> value</p>、プレーンは "label: value" で描画する。
	 * store-api 注文はコアが「追加情報」として別途表示するため載せない（二重表示防止）。
	 *
	 * @param array     $fields        既存のメタ欄（key => [label, value]）。
	 * @param bool      $sent_to_admin 管理者宛か（未使用）。
	 * @param \WC_Order $order         注文。
	 * @return array
	 */
	public static function add_email_meta_fields( $fields, $sent_to_admin = false, $order = null ) {
		unset( $sent_to_admin );

		if ( ! is_array( $fields ) ) {
			$fields = array();
		}
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return $fields;
		}

		$rows = self::display_rows( $order );
		if ( empty( $rows ) ) {
			return $fields;
		}

		$index = 0;
		foreach ( $rows as $label => $value ) {
			$fields[ 'okuricart_noshi_' . $index ] = array(
				'label' => $label,
				'value' => $value,
			);
			++$index;
		}

		return $fields;
	}

	/* ------------------------------------------------------------------ *
	 * Analytics > 注文 CSVエクスポート（フリガナと同じ3経路）
	 * ------------------------------------------------------------------ */

	public static function add_export_columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			$columns = array();
		}
		$columns['okuricart_noshi_requested'] = __( 'Noshi requested', 'okuricart' );
		$columns['okuricart_noshi_omotegaki'] = __( 'Inscription', 'okuricart' );
		$columns['okuricart_noshi_naire']     = __( 'Name', 'okuricart' );
		return $columns;
	}

	public static function add_export_item_data( $export_item, $item ) {
		$order = ! empty( $item['order_id'] ) ? wc_get_order( $item['order_id'] ) : false;

		if ( $order instanceof \WC_Order ) {
			$export_item['okuricart_noshi_requested'] = self::is_requested( $order ) ? __( 'Requested', 'okuricart' ) : '';
			// 名入れ欄には、0.5.0 以前の注文の統合欄（のしのご希望）もフォールバックとして出す。
			$export_item['okuricart_noshi_omotegaki'] = self::get_omotegaki( $order );
			$naire                                    = self::get_naire( $order );
			$export_item['okuricart_noshi_naire']     = '' !== $naire ? $naire : self::get_note( $order );
		} else {
			$export_item['okuricart_noshi_requested'] = '';
			$export_item['okuricart_noshi_omotegaki'] = '';
			$export_item['okuricart_noshi_naire']     = '';
		}

		return $export_item;
	}

	/**
	 * Analytics > 注文 のREST応答（表・ブラウザ側CSVの元データ）にのし列を追加する。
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
}
