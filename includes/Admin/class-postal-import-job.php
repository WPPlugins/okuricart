<?php
namespace Okuricart\Admin;

use Okuricart\Checkout\Postal_Code_Importer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 郵便番号 全国データの取り込みジョブ（P0-2）。
 *
 * 日本郵便の utf_ken_all.zip をダウンロード・展開して jpcart_postal_code へ取り込む処理は重い
 * （約12万行）ため、WooCommerce 同梱の Action Scheduler で非同期に実行する。管理画面の
 * 「全国データを取り込む」ボタン（admin-post・nonce＋manage_woocommerce）と、任意の月次自動更新
 * から起動する。取り込み中も既存データ＋zipcloud で補完は途切れない（Importer 側で一時テーブル入替）。
 */
class Postal_Import_Job {

	/** Action Scheduler / WP-Cron のフック名（単発）。 */
	const HOOK = 'okuricart_import_postal_code';

	/** 月次自動更新のフック名（定期）。 */
	const MONTHLY_HOOK = 'okuricart_import_postal_code_monthly';

	/** admin-post アクション名（取り込みボタン）。 */
	const ADMIN_POST_ACTION = 'okuricart_import_postal';

	/** 実行状態オプション（idle / queued / running / done / error）。 */
	const OPTION_STATUS  = 'okuricart_postal_import_status';
	const OPTION_MESSAGE = 'okuricart_postal_import_message';
	const OPTION_LAST_AT = 'okuricart_postal_last_import';
	const OPTION_COUNT   = 'okuricart_postal_last_count';

	/**
	 * アンインストール時に削除する本ジョブのランタイムオプション（設定値ではない）。
	 *
	 * @return string[]
	 */
	public static function runtime_option_names() {
		return array(
			self::OPTION_STATUS,
			self::OPTION_MESSAGE,
			self::OPTION_LAST_AT,
			self::OPTION_COUNT,
		);
	}

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::MONTHLY_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_post_' . self::ADMIN_POST_ACTION, array( __CLASS__, 'handle_admin_post' ) );

		// Okuricart 設定タブの保存時に、月次自動更新のスケジュールを設定値に同期する。
		add_action( 'woocommerce_update_options_okuricart', array( __CLASS__, 'sync_monthly_schedule' ) );
	}

	/**
	 * 取り込みを非同期でキューに入れる。既に実行中/キュー済みなら二重起動しない。
	 *
	 * @return bool キューに入れた（または既にキュー済み）なら true。
	 */
	public static function schedule_now() {
		if ( self::is_busy() ) {
			return true;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::HOOK ) ) {
				as_enqueue_async_action( self::HOOK, array(), 'okuricart' );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}

		update_option( self::OPTION_STATUS, 'queued', false );
		update_option( self::OPTION_MESSAGE, '', false );

		return true;
	}

	/**
	 * 取り込み本体（ジョブから呼ばれる）。日本郵便からダウンロード→取り込み→状態を記録する。
	 */
	public static function run() {
		// 二重実行の簡易ガード。
		if ( 'running' === get_option( self::OPTION_STATUS ) ) {
			return;
		}

		update_option( self::OPTION_STATUS, 'running', false );
		update_option( self::OPTION_MESSAGE, '', false );

		$result = Postal_Code_Importer::import_from_japanpost();

		if ( is_wp_error( $result ) ) {
			update_option( self::OPTION_STATUS, 'error', false );
			update_option( self::OPTION_MESSAGE, $result->get_error_message(), false );
			return;
		}

		update_option( self::OPTION_STATUS, 'done', false );
		update_option( self::OPTION_MESSAGE, '', false );
		update_option( self::OPTION_LAST_AT, time(), false );
		update_option( self::OPTION_COUNT, (int) $result, false );
	}

	/**
	 * 管理画面の「全国データを取り込む」ボタンのハンドラ。nonce＋権限を確認してキューに入れる。
	 */
	public static function handle_admin_post() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'okuricart' ) );
		}
		check_admin_referer( self::ADMIN_POST_ACTION );

		self::schedule_now();

		$redirect = add_query_arg(
			array(
				'page'                    => 'wc-settings',
				'tab'                     => 'okuricart',
				'okuricart_postal_queued' => '1',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * 月次自動更新のスケジュールを設定値に同期する（ON→予約／OFF→解除）。
	 */
	public static function sync_monthly_schedule() {
		$enabled = Settings::postal_monthly_update_enabled();

		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return; // Action Scheduler が無い環境では月次自動更新は行わない。
		}

		$scheduled = function_exists( 'as_next_scheduled_action' ) && false !== as_next_scheduled_action( self::MONTHLY_HOOK );

		if ( $enabled && ! $scheduled ) {
			as_schedule_recurring_action( time() + MONTH_IN_SECONDS, MONTH_IN_SECONDS, self::MONTHLY_HOOK, array(), 'okuricart' );
		} elseif ( ! $enabled && $scheduled && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::MONTHLY_HOOK );
		}
	}

	/**
	 * 取り込みが実行中またはキュー済みか。
	 *
	 * @return bool
	 */
	public static function is_busy() {
		$status = get_option( self::OPTION_STATUS );
		return in_array( $status, array( 'queued', 'running' ), true );
	}

	public static function status() {
		return (string) get_option( self::OPTION_STATUS, 'idle' );
	}

	public static function last_import_at() {
		$ts = (int) get_option( self::OPTION_LAST_AT, 0 );
		return $ts > 0 ? $ts : 0;
	}

	public static function error_message() {
		return (string) get_option( self::OPTION_MESSAGE, '' );
	}
}
