<?php
namespace Okuricart\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 無料版の設定値（オプション名・既定値・読み出し）の一元定義。
 *
 * 各機能は get_option() を直接呼ばず、必ずここのゲッター経由で設定を読む
 * （既定値が散らばらないようにするため）。設定画面（Settings_Page）とアンインストール処理
 * （uninstall-cleanup.php）も ここのオプション名を参照する。
 *
 * ⚠ 入力記憶の「チェックボックス既定OFF（明示opt-in）」はプライバシー/コンプライアンス要件の
 * 固定仕様であり、設定項目にしない。ここで変えられるのは「機能自体の有効/無効」と保存期間のみ。
 */
class Settings {

	const POSTAL_CODE_AUTOFILL = 'okuricart_postal_code_autofill_enabled';
	const POSTAL_CODE_ZIPCLOUD = 'okuricart_postal_code_zipcloud_fallback';
	const BEHIND_PROXY         = 'okuricart_behind_proxy';
	const POSTAL_MONTHLY       = 'okuricart_postal_monthly_update';
	const FREE_SHIPPING_BAR    = 'okuricart_free_shipping_bar_enabled';
	const NOSHI_ENABLED        = 'okuricart_noshi_request_enabled';
	const INPUT_MEMORY         = 'okuricart_input_memory_enabled';
	const INPUT_MEMORY_TTL     = 'okuricart_input_memory_ttl_days';
	const KANA_ENABLED         = 'okuricart_kana_enabled';
	const KANA_REQUIRED        = 'okuricart_kana_required';
	const KANA_AUTO            = 'okuricart_kana_auto_generate';
	const DELIVERY_ENABLED     = 'okuricart_delivery_datetime_enabled';
	const DELIVERY_LEAD_DAYS   = 'okuricart_delivery_lead_days';
	const DELIVERY_WINDOW_DAYS = 'okuricart_delivery_window_days';
	const DELIVERY_CLOSED_WDAY = 'okuricart_delivery_closed_weekdays';
	const DELIVERY_CLOSED_DATE = 'okuricart_delivery_closed_dates';
	const DELIVERY_TIME_SLOTS  = 'okuricart_delivery_time_slots';

	// 特定商取引法に基づく表記（F-4・0.5.0）。店舗が入力する項目。
	const LEGAL_SELLER_NAME     = 'okuricart_legal_seller_name';
	const LEGAL_SELLER_MANAGER  = 'okuricart_legal_seller_manager';
	const LEGAL_SELLER_ADDRESS  = 'okuricart_legal_seller_address';
	const LEGAL_SELLER_PHONE    = 'okuricart_legal_seller_phone';
	const LEGAL_SELLER_HOURS    = 'okuricart_legal_seller_hours';
	const LEGAL_SELLER_EMAIL    = 'okuricart_legal_seller_email';
	const LEGAL_PRICE           = 'okuricart_legal_price';
	const LEGAL_EXTRA_FEES      = 'okuricart_legal_extra_fees';
	const LEGAL_PAYMENT_METHODS = 'okuricart_legal_payment_methods';
	const LEGAL_PAYMENT_TIMING  = 'okuricart_legal_payment_timing';
	const LEGAL_DELIVERY_TIMING = 'okuricart_legal_delivery_timing';
	const LEGAL_RETURNS         = 'okuricart_legal_returns';
	const LEGAL_EXTRA           = 'okuricart_legal_extra';
	// 最終確認画面（注文確定前）の法定表示。
	const LEGAL_NOTICE_ENABLED = 'okuricart_legal_notice_enabled';
	const LEGAL_NOTICE_TEXT    = 'okuricart_legal_notice_text';
	// 生成した「特定商取引法に基づく表記」ページID（利用者が編集する設定ではなく状態）。
	const LEGAL_PAGE_ID = 'okuricart_legal_tokushoho_page_id';

	const DELETE_DATA = 'okuricart_delete_data_on_uninstall';

	/**
	 * 販売価格欄の既定文（各商品ページに表示する運用が一般的）。
	 */
	const LEGAL_PRICE_DEFAULT = '各商品ページに税込価格で表示します。';

	/**
	 * 最終確認画面の法定表示の既定文（改正特商法の確認事項を促す）。
	 */
	const LEGAL_NOTICE_DEFAULT = 'ご注文内容（数量・金額・お支払いの時期と方法・お届け時期）をご確認のうえ、お申し込みください。返品・キャンセルの可否や条件は「特定商取引法に基づく表記」をご確認ください。';

	/**
	 * 入力記憶の保存期間（日）。開発計画書§5-1「TTL30〜90日」。
	 */
	const TTL_MIN     = 30;
	const TTL_MAX     = 90;
	const TTL_DEFAULT = 60;

	/**
	 * 配達希望日（F-3・0.4.0）の選択範囲の境界値。
	 * LEAD＝最短受付までの日数（今日から何日後を最初に選べるか）。WINDOW＝そこから何日先まで選べるか。
	 */
	const DELIVERY_LEAD_MIN       = 0;
	const DELIVERY_LEAD_MAX       = 60;
	const DELIVERY_LEAD_DEFAULT   = 2;
	const DELIVERY_WINDOW_MIN     = 1;
	const DELIVERY_WINDOW_MAX     = 90;
	const DELIVERY_WINDOW_DEFAULT = 14;

	/**
	 * 時間帯の既定候補（ヤマト運輸の一般的な区分に準拠）。店舗が設定画面で自由に編集できる。
	 */
	const DELIVERY_TIME_SLOTS_DEFAULT = "午前中\n14:00-16:00\n16:00-18:00\n18:00-20:00\n19:00-21:00";

	/**
	 * @return array<string, string> オプション名 => 既定値（WooCommerce設定APIと同じ 'yes'/'no' 表現）。
	 */
	public static function defaults() {
		return array(
			self::POSTAL_CODE_AUTOFILL  => 'yes',
			self::POSTAL_CODE_ZIPCLOUD  => 'yes',
			self::BEHIND_PROXY          => 'no',
			self::POSTAL_MONTHLY        => 'yes',
			self::FREE_SHIPPING_BAR     => 'yes',
			self::NOSHI_ENABLED         => 'yes',
			self::INPUT_MEMORY          => 'yes',
			self::INPUT_MEMORY_TTL      => (string) self::TTL_DEFAULT,
			self::KANA_ENABLED          => 'yes',
			self::KANA_REQUIRED         => 'yes',
			self::KANA_AUTO             => 'yes',
			self::DELIVERY_ENABLED      => 'yes',
			self::DELIVERY_LEAD_DAYS    => (string) self::DELIVERY_LEAD_DEFAULT,
			self::DELIVERY_WINDOW_DAYS  => (string) self::DELIVERY_WINDOW_DEFAULT,
			self::DELIVERY_CLOSED_WDAY  => array(),
			self::DELIVERY_CLOSED_DATE  => '',
			self::DELIVERY_TIME_SLOTS   => self::DELIVERY_TIME_SLOTS_DEFAULT,
			self::LEGAL_SELLER_NAME     => '',
			self::LEGAL_SELLER_MANAGER  => '',
			self::LEGAL_SELLER_ADDRESS  => '',
			self::LEGAL_SELLER_PHONE    => '',
			self::LEGAL_SELLER_HOURS    => '',
			self::LEGAL_SELLER_EMAIL    => '',
			self::LEGAL_PRICE           => self::LEGAL_PRICE_DEFAULT,
			self::LEGAL_EXTRA_FEES      => '',
			self::LEGAL_PAYMENT_METHODS => '',
			self::LEGAL_PAYMENT_TIMING  => '',
			self::LEGAL_DELIVERY_TIMING => '',
			self::LEGAL_RETURNS         => '',
			self::LEGAL_EXTRA           => '',
			self::LEGAL_NOTICE_ENABLED  => 'no',
			self::LEGAL_NOTICE_TEXT     => self::LEGAL_NOTICE_DEFAULT,
			self::LEGAL_PAGE_ID         => '0',
			self::DELETE_DATA           => 'no',
		);
	}

	/**
	 * @return string[] 本プラグインが保存しうる設定オプション名（アンインストール時の削除対象）。
	 */
	public static function option_names() {
		return array_keys( self::defaults() );
	}

	public static function postal_code_autofill_enabled() {
		return self::is_yes( self::POSTAL_CODE_AUTOFILL );
	}

	public static function zipcloud_fallback_enabled() {
		return self::is_yes( self::POSTAL_CODE_ZIPCLOUD );
	}

	/**
	 * CDN／リバースプロキシ配下で運用しているか。ON のとき、zipcloud フォールバックの
	 * レート制限に使うクライアントIPを REMOTE_ADDR ではなく CF-Connecting-IP／
	 * X-Forwarded-For から取る（信頼できるプロキシ構成でのみ有効化する想定）。
	 */
	public static function behind_proxy() {
		return self::is_yes( self::BEHIND_PROXY );
	}

	/**
	 * 郵便番号 全国データの月次自動更新が有効か（既定ON）。P0-2。
	 */
	public static function postal_monthly_update_enabled() {
		return self::is_yes( self::POSTAL_MONTHLY );
	}

	/**
	 * 送料無料バー「あと¥○で送料無料」を表示するか（既定ON）。F-1。
	 */
	public static function free_shipping_bar_enabled() {
		return self::is_yes( self::FREE_SHIPPING_BAR );
	}

	/**
	 * のし受付（「のしを希望する」＋自由記入）をチェックアウトに出すか（既定ON）。F-2。
	 */
	public static function noshi_request_enabled() {
		return self::is_yes( self::NOSHI_ENABLED );
	}

	public static function input_memory_enabled() {
		return self::is_yes( self::INPUT_MEMORY );
	}

	public static function input_memory_ttl_days() {
		return self::sanitize_ttl_days( get_option( self::INPUT_MEMORY_TTL, self::TTL_DEFAULT ) );
	}

	public static function kana_enabled() {
		return self::is_yes( self::KANA_ENABLED );
	}

	public static function kana_required() {
		return self::is_yes( self::KANA_REQUIRED );
	}

	public static function kana_auto_generate_enabled() {
		return self::is_yes( self::KANA_AUTO );
	}

	/**
	 * 配達希望日・時間帯の受付をチェックアウトに出すか（既定ON）。F-3。
	 */
	public static function delivery_datetime_enabled() {
		return self::is_yes( self::DELIVERY_ENABLED );
	}

	/**
	 * 最短受付までの日数（今日から何日後を最初に選べるか）。
	 */
	public static function delivery_lead_days() {
		return self::sanitize_delivery_lead_days( get_option( self::DELIVERY_LEAD_DAYS, self::DELIVERY_LEAD_DEFAULT ) );
	}

	/**
	 * 選択できる期間（最短受付日から何日先まで）。
	 */
	public static function delivery_window_days() {
		return self::sanitize_delivery_window_days( get_option( self::DELIVERY_WINDOW_DAYS, self::DELIVERY_WINDOW_DEFAULT ) );
	}

	/**
	 * 定休の曜日（PHP の date('N') と同じ 1=月〜7=日）。
	 * WooCommerce の multiselect 保存が array_filter で偽値（'0'）を落とすため、日曜=0 の 'w' ではなく
	 * 0 を含まない 'N'（1〜7）を採用する。
	 *
	 * @return int[]
	 */
	public static function delivery_closed_weekdays() {
		return self::sanitize_delivery_closed_weekdays( get_option( self::DELIVERY_CLOSED_WDAY, array() ) );
	}

	/**
	 * 店休日（個別指定）。'Y-m-d' 形式の配列。
	 *
	 * @return string[]
	 */
	public static function delivery_closed_dates() {
		return self::parse_delivery_closed_dates( get_option( self::DELIVERY_CLOSED_DATE, '' ) );
	}

	/**
	 * 配達時間帯の候補。1行1件の文字列を配列にして返す。
	 *
	 * @return string[]
	 */
	public static function delivery_time_slots() {
		return self::parse_delivery_time_slots( get_option( self::DELIVERY_TIME_SLOTS, self::DELIVERY_TIME_SLOTS_DEFAULT ) );
	}

	/* ------------------------------------------------------------------ *
	 * 特定商取引法に基づく表記・法定ページ（F-4）
	 * ------------------------------------------------------------------ */

	/**
	 * 特商法表記の項目（表示順）。ラベル => 保存値。空値の項目は表示側で扱う。
	 *
	 * @return array<string, string>
	 */
	public static function tokushoho_fields() {
		$rows = array(
			__( 'Seller', 'okuricart' )                    => get_option( self::LEGAL_SELLER_NAME, '' ),
			__( 'Responsible manager', 'okuricart' )       => get_option( self::LEGAL_SELLER_MANAGER, '' ),
			__( 'Address', 'okuricart' )                   => get_option( self::LEGAL_SELLER_ADDRESS, '' ),
			__( 'Phone number', 'okuricart' )              => self::join_phone_hours(),
			__( 'Email address', 'okuricart' )             => get_option( self::LEGAL_SELLER_EMAIL, '' ),
			__( 'Price', 'okuricart' )                     => get_option( self::LEGAL_PRICE, self::LEGAL_PRICE_DEFAULT ),
			__( 'Additional fees', 'okuricart' )           => get_option( self::LEGAL_EXTRA_FEES, '' ),
			__( 'Payment methods', 'okuricart' )           => get_option( self::LEGAL_PAYMENT_METHODS, '' ),
			__( 'Payment timing', 'okuricart' )            => get_option( self::LEGAL_PAYMENT_TIMING, '' ),
			__( 'Delivery timing', 'okuricart' )           => get_option( self::LEGAL_DELIVERY_TIMING, '' ),
			__( 'Returns and cancellations', 'okuricart' ) => get_option( self::LEGAL_RETURNS, '' ),
			__( 'Other', 'okuricart' )                     => get_option( self::LEGAL_EXTRA, '' ),
		);

		return array_map(
			static function ( $value ) {
				return is_string( $value ) ? $value : '';
			},
			$rows
		);
	}

	/**
	 * 電話番号に受付時間を併記する（受付時間が入力されている場合）。
	 */
	private static function join_phone_hours() {
		$phone = trim( (string) get_option( self::LEGAL_SELLER_PHONE, '' ) );
		$hours = trim( (string) get_option( self::LEGAL_SELLER_HOURS, '' ) );
		if ( '' === $phone ) {
			return '';
		}
		if ( '' === $hours ) {
			return $phone;
		}
		/* translators: 1: phone number, 2: business hours. */
		return sprintf( __( '%1$s (hours: %2$s)', 'okuricart' ), $phone, $hours );
	}

	/**
	 * 特商法表記に最低限の入力があるか（事業者名・所在地・電話のいずれか）。
	 * 空のまま最終確認表示やページ生成を行わないための判定に使う。
	 */
	public static function has_tokushoho_data() {
		foreach ( array( self::LEGAL_SELLER_NAME, self::LEGAL_SELLER_ADDRESS, self::LEGAL_SELLER_PHONE ) as $option ) {
			if ( '' !== trim( (string) get_option( $option, '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 生成済みの「特定商取引法に基づく表記」ページID（0 = 未生成）。
	 */
	public static function tokushoho_page_id() {
		return (int) get_option( self::LEGAL_PAGE_ID, 0 );
	}

	/**
	 * 最終確認画面（注文確定前）の法定表示を出すか（既定OFF＝情報入力後に有効化する運用）。
	 */
	public static function legal_notice_enabled() {
		return self::is_yes( self::LEGAL_NOTICE_ENABLED );
	}

	/**
	 * 最終確認画面の法定表示の文言。
	 */
	public static function legal_notice_text() {
		$text = (string) get_option( self::LEGAL_NOTICE_TEXT, self::LEGAL_NOTICE_DEFAULT );
		return '' === trim( $text ) ? self::LEGAL_NOTICE_DEFAULT : $text;
	}

	/**
	 * 返品・キャンセルの記載（最終確認表示で参照）。
	 */
	public static function legal_returns() {
		return (string) get_option( self::LEGAL_RETURNS, '' );
	}

	public static function delete_data_on_uninstall() {
		return self::is_yes( self::DELETE_DATA );
	}

	/**
	 * リードタイム（日）を 0〜60 に丸める。数値でなければ既定値。
	 *
	 * @param mixed $value 入力値。
	 * @return int
	 */
	public static function sanitize_delivery_lead_days( $value ) {
		if ( ! is_numeric( $value ) ) {
			return self::DELIVERY_LEAD_DEFAULT;
		}
		return max( self::DELIVERY_LEAD_MIN, min( self::DELIVERY_LEAD_MAX, (int) $value ) );
	}

	/**
	 * 選択期間（日）を 1〜90 に丸める。数値でなければ既定値。
	 *
	 * @param mixed $value 入力値。
	 * @return int
	 */
	public static function sanitize_delivery_window_days( $value ) {
		if ( ! is_numeric( $value ) ) {
			return self::DELIVERY_WINDOW_DEFAULT;
		}
		return max( self::DELIVERY_WINDOW_MIN, min( self::DELIVERY_WINDOW_MAX, (int) $value ) );
	}

	/**
	 * 定休曜日を 1〜7（1=月〜7=日、PHP の date('N')）の整数配列に正規化する（重複除去・範囲外除外・昇順）。
	 *
	 * @param mixed $value 入力値（配列またはカンマ区切り文字列）。
	 * @return int[]
	 */
	public static function sanitize_delivery_closed_weekdays( $value ) {
		if ( is_string( $value ) ) {
			$value = '' === $value ? array() : explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$days = array();
		foreach ( $value as $day ) {
			if ( is_numeric( $day ) ) {
				$day = (int) $day;
				if ( $day >= 1 && $day <= 7 ) {
					$days[ $day ] = $day;
				}
			}
		}
		ksort( $days );
		return array_values( $days );
	}

	/**
	 * 店休日テキスト（1行1件）を 'Y-m-d' の配列に正規化する。実在しない日付・書式違いは捨てる。
	 *
	 * @param mixed $value 入力値。
	 * @return string[]
	 */
	public static function parse_delivery_closed_dates( $value ) {
		$dates = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $value ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = explode( '-', $line );
			if ( 3 !== count( $parts ) || ! ctype_digit( implode( '', $parts ) ) ) {
				continue;
			}
			list( $y, $m, $d ) = array( (int) $parts[0], (int) $parts[1], (int) $parts[2] );
			if ( checkdate( $m, $d, $y ) ) {
				$normalized           = sprintf( '%04d-%02d-%02d', $y, $m, $d );
				$dates[ $normalized ] = $normalized;
			}
			if ( count( $dates ) >= 366 ) {
				break;
			}
		}
		ksort( $dates );
		return array_values( $dates );
	}

	/**
	 * 時間帯テキスト（1行1件）を配列に正規化する（前後空白除去・空行除去・重複除去・上限）。
	 *
	 * @param mixed $value 入力値。
	 * @return string[]
	 */
	public static function parse_delivery_time_slots( $value ) {
		$slots = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $value ) as $line ) {
			$line = sanitize_text_field( $line );
			$line = preg_replace( '/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$line           = mb_substr( $line, 0, 50, 'UTF-8' );
			$slots[ $line ] = $line;
			if ( count( $slots ) >= 20 ) {
				break;
			}
		}
		return array_values( $slots );
	}

	/**
	 * 保存期間を 30〜90日 に丸める。数値でない値は既定値に戻す。
	 *
	 * @param mixed $value 入力値。
	 * @return int
	 */
	public static function sanitize_ttl_days( $value ) {
		if ( ! is_numeric( $value ) ) {
			return self::TTL_DEFAULT;
		}

		return max( self::TTL_MIN, min( self::TTL_MAX, (int) $value ) );
	}

	private static function is_yes( $option ) {
		$defaults = self::defaults();
		return 'yes' === get_option( $option, $defaults[ $option ] );
	}
}
