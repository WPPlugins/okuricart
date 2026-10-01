<?php
namespace Okuricart\Checkout;

use Okuricart\Admin\Settings;
use Okuricart\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * F-3（R1・無料版 0.4.0）: 配達希望日・時間帯の受付。
 *
 * 競合（Japanized for WooCommerce 無料版）が無料で提供する「配送希望日時＋休業日設定」に並ぶための機能。
 * のし（Noshi\Noshi_Request_Fields）と同じく Additional Checkout Fields API（WooCommerce 8.9+）を使い、
 * location は 'order'（注文単位）。保存先は order meta（_wc_other/okuricart/delivery-*）。
 *
 * 「シンプル版」の設計:
 *  - 日付は日付ピッカーJSを持たず、店舗設定（リードタイム／選択期間／定休曜日／店休日）から
 *    「選べる日付」を server 側で組み立てた select にする。休業日は選択肢から消えるだけなので、
 *    テーマに干渉せず・JS無効でも壊れない。ブロック／クラシック両対応。
 *  - 時間帯も設定で編集できる候補の select。
 *  - 「最短お届け日を発地→着地のリードタイム表から自動算出する」高度版は有料版（Okuricart Pro）。
 *    ここは店舗が一律に設定する範囲での受付に留め、jpcart_shipping_group の requested_date /
 *    time_slot 列（有料版が書く列）は触らない。有料版はこの order meta を読んで橋渡しできる。
 *
 * 表示について（のし・フリガナと同じ制限）: コアの表示ヘルパは created_via が 'store-api' の注文しか
 * 追加フィールドを表示しないため（woocommerce/woocommerce#68156）、store-api（ブロック）注文はコアの
 * 「Additional information」に任せて自前描画を抑止し、それ以外（クラシック）だけ自前描画する。
 * どちらの経路でも「1回ずつ・重複ゼロ」になる。
 */
class Delivery_DateTime_Fields {

	const FIELD_DATE = 'okuricart/delivery-date';
	const FIELD_SLOT = 'okuricart/delivery-time-slot';

	/**
	 * クラシックチェックアウトの input name（'order' セクション）。
	 * Additional Checkout Fields API のIDに含まれる '/' と '-' は input name に使えないため別名にする。
	 */
	const CLASSIC_DATE = 'okuricart_delivery_date';
	const CLASSIC_SLOT = 'okuricart_delivery_time_slot';

	/**
	 * クラシックの 'order' セクション内の表示順。のし（20/30）より後ろに並べる。
	 */
	const PRIORITY_DATE = 40;
	const PRIORITY_SLOT = 50;

	public static function init() {
		// 入力系は設定でOFFのとき登録しない。表示系（既存注文の値を出す）は常に登録する。
		if ( Settings::delivery_datetime_enabled() ) {
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ) );

			// クラシック（ショートコード）チェックアウト fallback。のしと同じく 'order' セクションの
			// 描画を強制し（注文メモOFFの店舗でも欄を出す）、注文メモ自体の有無は店舗設定どおりに保つ。
			add_filter( 'woocommerce_enable_order_notes_field', '__return_true', PHP_INT_MAX );
			add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'add_classic_fields' ) );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic_fields' ), 10, 2 );
			add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic_fields' ) );
		}

		// 表示：管理注文詳細・メール・注文詳細（マイアカウント／サンクスページ／注文確認ブロック）。
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( __CLASS__, 'add_email_meta_fields' ), 10, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'render_order_details' ) );

		// 表示：Analytics > 注文 の CSV エクスポート／表（のし・フリガナと同じ3経路）。
		add_filter( 'woocommerce_report_orders_export_columns', array( __CLASS__, 'add_export_columns' ) );
		add_filter( 'woocommerce_report_orders_prepare_export_item', array( __CLASS__, 'add_export_item_data' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_report_orders', array( __CLASS__, 'add_report_rest_data' ), 10, 2 );
		add_filter( 'okuricart_analytics_extra_columns', array( __CLASS__, 'add_export_columns' ) );
	}

	/* ------------------------------------------------------------------ *
	 * 選べる日付・時間帯の組み立て（設定から算出。テスト可能な純ロジック）
	 * ------------------------------------------------------------------ */

	/**
	 * 選べる配達希望日。'Y-m-d' => 表示ラベル の配列。定休曜日・店休日は除外する。
	 *
	 * @param \DateTimeInterface|null $base 基準日（既定は現在。テストで固定するために受け取る）。
	 * @return array<string, string>
	 */
	public static function selectable_dates( $base = null ) {
		$tz = wp_timezone();
		if ( $base instanceof \DateTimeInterface ) {
			$today = ( new \DateTimeImmutable( '@' . $base->getTimestamp() ) )->setTimezone( $tz );
		} else {
			$today = current_datetime();
		}
		// 時刻を捨てて日付だけにする（DST は日本に無いが安全側で正午起点にする）。
		$today = $today->setTime( 12, 0, 0 );

		$lead            = Settings::delivery_lead_days();
		$window          = Settings::delivery_window_days();
		$closed_weekdays = Settings::delivery_closed_weekdays();
		$closed_dates    = array_flip( Settings::delivery_closed_dates() );

		$start = $today->modify( sprintf( '+%d days', $lead ) );

		$dates = array();
		for ( $i = 0; $i < $window; $i++ ) {
			$day = $start->modify( sprintf( '+%d days', $i ) );
			$key = $day->format( 'Y-m-d' );

			// 定休曜日は 'N'（1=月〜7=日）で比較する（設定の保存形式に合わせる）。
			if ( in_array( (int) $day->format( 'N' ), $closed_weekdays, true ) ) {
				continue;
			}
			if ( isset( $closed_dates[ $key ] ) ) {
				continue;
			}

			$dates[ $key ] = self::format_date_label( $day );
		}

		return $dates;
	}

	/**
	 * 'Y-m-d' の日付を「Thu, 10/1」形式のラベルにする（ja 訳では「10月1日 (木)」）。
	 *
	 * @param \DateTimeInterface $day 日付。
	 * @return string
	 */
	public static function format_date_label( \DateTimeInterface $day ) {
		global $wp_locale;
		// 曜日はコアの翻訳（ja なら「水」、en_US なら「Wed」）を使う。
		$weekday = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( (int) $day->format( 'w' ) ) );
		return sprintf(
			/* translators: 1: month, 2: day of month, 3: abbreviated weekday name. */
			__( '%3$s, %1$d/%2$d', 'okuricart' ),
			(int) $day->format( 'n' ),
			(int) $day->format( 'j' ),
			$weekday
		);
	}

	/* ------------------------------------------------------------------ *
	 * ブロックチェックアウト（Additional Checkout Fields API）
	 * ------------------------------------------------------------------ */

	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		$dates = self::selectable_dates();
		if ( ! empty( $dates ) ) {
			$options = array();
			foreach ( $dates as $value => $label ) {
				$options[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
			Compat::register_checkout_field(
				array(
					'id'          => self::FIELD_DATE,
					'label'       => __( 'Preferred delivery date', 'okuricart' ),
					'location'    => 'order',
					'type'        => 'select',
					'required'    => false,
					'placeholder' => __( 'No preference', 'okuricart' ),
					'options'     => $options,
				)
			);
		}

		$slots = Settings::delivery_time_slots();
		if ( ! empty( $slots ) ) {
			$options = array();
			foreach ( $slots as $slot ) {
				$options[] = array(
					'value' => $slot,
					'label' => $slot,
				);
			}
			Compat::register_checkout_field(
				array(
					'id'          => self::FIELD_SLOT,
					'label'       => __( 'Preferred delivery time', 'okuricart' ),
					'location'    => 'order',
					'type'        => 'select',
					'required'    => false,
					'placeholder' => __( 'No preference', 'okuricart' ),
					'options'     => $options,
				)
			);
		}
	}

	/* ------------------------------------------------------------------ *
	 * クラシック（ショートコード）チェックアウト fallback
	 * ------------------------------------------------------------------ */

	public static function add_classic_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		if ( empty( $fields['order'] ) || ! is_array( $fields['order'] ) ) {
			$fields['order'] = array();
		}

		// force（__return_true）で描画を強制した結果、注文メモOFFの店舗でも WC_Checkout が
		// order_comments を足してくるため、店舗の設定どおりに外す（配達日時欄だけを残す）。
		// のし側も同様に外すが unset は冪等なので重複しても問題ない。
		if ( 'yes' !== get_option( 'woocommerce_enable_order_comments', 'yes' ) ) {
			unset( $fields['order']['order_comments'] );
		}

		$dates = self::selectable_dates();
		if ( ! empty( $dates ) ) {
			$fields['order'][ self::CLASSIC_DATE ] = array(
				'label'    => __( 'Preferred delivery date', 'okuricart' ),
				'required' => false,
				'type'     => 'select',
				'class'    => array( 'form-row-wide', 'okuricart-delivery-date' ),
				'priority' => self::PRIORITY_DATE,
				'options'  => array( '' => __( 'No preference', 'okuricart' ) ) + $dates,
			);
		}

		$slots = Settings::delivery_time_slots();
		if ( ! empty( $slots ) ) {
			$slot_options = array( '' => __( 'No preference', 'okuricart' ) );
			foreach ( $slots as $slot ) {
				$slot_options[ $slot ] = $slot;
			}
			$fields['order'][ self::CLASSIC_SLOT ] = array(
				'label'    => __( 'Preferred delivery time', 'okuricart' ),
				'required' => false,
				'type'     => 'select',
				'class'    => array( 'form-row-wide', 'okuricart-delivery-time-slot' ),
				'priority' => self::PRIORITY_SLOT,
				'options'  => $slot_options,
			);
		}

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

		if ( isset( $_POST[ self::CLASSIC_DATE ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce が process_checkout() で nonce を検証済み。
			$date = sanitize_text_field( wp_unslash( $_POST[ self::CLASSIC_DATE ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( '' !== $date && ! self::is_valid_date( $date ) ) {
				$errors->add( 'validation', __( 'The selected delivery date is not available. Please choose again.', 'okuricart' ) );
			}
		}

		if ( isset( $_POST[ self::CLASSIC_SLOT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$slot = sanitize_text_field( wp_unslash( $_POST[ self::CLASSIC_SLOT ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( '' !== $slot && ! self::is_valid_slot( $slot ) ) {
				$errors->add( 'validation', __( 'The selected delivery time is not available. Please choose again.', 'okuricart' ) );
			}
		}
	}

	public static function save_classic_fields( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( isset( $_POST[ self::CLASSIC_DATE ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce が process_checkout() で nonce を検証済み。
			$date = sanitize_text_field( wp_unslash( $_POST[ self::CLASSIC_DATE ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( '' !== $date && self::is_valid_date( $date ) ) {
				$order->update_meta_data( self::meta_key( self::FIELD_DATE ), $date );
			} else {
				$order->delete_meta_data( self::meta_key( self::FIELD_DATE ) );
			}
		}

		if ( isset( $_POST[ self::CLASSIC_SLOT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$slot = sanitize_text_field( wp_unslash( $_POST[ self::CLASSIC_SLOT ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( '' !== $slot && self::is_valid_slot( $slot ) ) {
				$order->update_meta_data( self::meta_key( self::FIELD_SLOT ), $slot );
			} else {
				$order->delete_meta_data( self::meta_key( self::FIELD_SLOT ) );
			}
		}

		$order->save();
	}

	/* ------------------------------------------------------------------ *
	 * バリデーション（ブロック・クラシック共通）
	 * ------------------------------------------------------------------ */

	/**
	 * 現時点で選べる日付か（＝設定範囲内かつ休業日でない）。
	 *
	 * @param string $value 'Y-m-d'。
	 * @return bool
	 */
	public static function is_valid_date( $value ) {
		return isset( self::selectable_dates()[ (string) $value ] );
	}

	/**
	 * 設定された時間帯候補に含まれるか。
	 *
	 * @param string $value 時間帯。
	 * @return bool
	 */
	public static function is_valid_slot( $value ) {
		return in_array( (string) $value, Settings::delivery_time_slots(), true );
	}

	/* ------------------------------------------------------------------ *
	 * 読み出し（管理画面・注文詳細・メール・CSV すべてがここを経由する）
	 * ------------------------------------------------------------------ */

	/**
	 * 'order' ロケーションの追加フィールドは、コアと同じく `_wc_other/{field_id}` に保存される。
	 */
	public static function meta_key( $field_id ) {
		return '_wc_other/' . $field_id;
	}

	/**
	 * 保存済みの配達希望日（'Y-m-d'）。未設定は ''。
	 */
	public static function get_date( \WC_Order $order ) {
		return sanitize_text_field( (string) $order->get_meta( self::meta_key( self::FIELD_DATE ) ) );
	}

	/**
	 * 保存済みの配達希望時間帯。未設定は ''。
	 */
	public static function get_slot( \WC_Order $order ) {
		return sanitize_text_field( (string) $order->get_meta( self::meta_key( self::FIELD_SLOT ) ) );
	}

	/**
	 * 保存済みの日付を表示ラベルにする。パースできなければ生値をそのまま返す。
	 */
	public static function get_date_label( \WC_Order $order ) {
		$date = self::get_date( $order );
		if ( '' === $date ) {
			return '';
		}
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date, wp_timezone() );
		return $parsed instanceof \DateTimeImmutable ? self::format_date_label( $parsed ) : $date;
	}

	/**
	 * store-api（ブロック）注文はコアが「Additional information」として表示するため自前描画を抑止する。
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
		$rows = array();

		$date = self::get_date_label( $order );
		if ( '' !== $date ) {
			$rows[ __( 'Preferred delivery date', 'okuricart' ) ] = $date;
		}

		$slot = self::get_slot( $order );
		if ( '' !== $slot ) {
			$rows[ __( 'Preferred delivery time', 'okuricart' ) ] = $slot;
		}

		return $rows;
	}

	/* ------------------------------------------------------------------ *
	 * 表示
	 * ------------------------------------------------------------------ */

	/**
	 * 管理画面 > 注文編集 >「一般」列の下（woocommerce_admin_order_data_after_order_details）。
	 */
	public static function render_admin( $order ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$rows = self::display_rows( $order );
		if ( empty( $rows ) ) {
			return;
		}

		echo '<div class="okuricart-delivery">';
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
	 * 注文詳細（マイアカウント・thankyou.php・注文確認ブロック）: woocommerce_order_details_after_order_table。
	 */
	public static function render_order_details( $order ) {
		if ( ! $order instanceof \WC_Order || self::core_display_covers_order( $order ) ) {
			return;
		}

		$rows = self::display_rows( $order );
		if ( empty( $rows ) ) {
			return;
		}

		echo '<section class="okuricart-delivery-details">';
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
	 * メール: コアの注文メタ欄（woocommerce_email_order_meta_fields）に載せてコアのスタイルに揃える。
	 * store-api 注文はコアが別途表示するため載せない（二重表示防止）。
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

		$date = self::get_date_label( $order );
		if ( '' !== $date ) {
			$fields['okuricart_delivery_date'] = array(
				'label' => __( 'Preferred delivery date', 'okuricart' ),
				'value' => $date,
			);
		}

		$slot = self::get_slot( $order );
		if ( '' !== $slot ) {
			$fields['okuricart_delivery_time_slot'] = array(
				'label' => __( 'Preferred delivery time', 'okuricart' ),
				'value' => $slot,
			);
		}

		return $fields;
	}

	/* ------------------------------------------------------------------ *
	 * Analytics > 注文 CSVエクスポート（のし・フリガナと同じ3経路）
	 * ------------------------------------------------------------------ */

	public static function add_export_columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			$columns = array();
		}
		$columns['okuricart_delivery_date']      = __( 'Preferred delivery date', 'okuricart' );
		$columns['okuricart_delivery_time_slot'] = __( 'Preferred delivery time', 'okuricart' );
		return $columns;
	}

	public static function add_export_item_data( $export_item, $item ) {
		$order = ! empty( $item['order_id'] ) ? wc_get_order( $item['order_id'] ) : false;

		if ( $order instanceof \WC_Order ) {
			// CSV は表計算で扱いやすいよう日付は 'Y-m-d' の生値を出す。
			$export_item['okuricart_delivery_date']      = self::get_date( $order );
			$export_item['okuricart_delivery_time_slot'] = self::get_slot( $order );
		} else {
			$export_item['okuricart_delivery_date']      = '';
			$export_item['okuricart_delivery_time_slot'] = '';
		}

		return $export_item;
	}

	/**
	 * Analytics > 注文 のREST応答（表・ブラウザ側CSV）に列を追加する。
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
