<?php
/**
 * アンインストール時のデータ削除ロジック（P1-2 / P2-5）。
 *
 * uninstall.php は置かず、WordPress 標準の register_uninstall_hook（登録は okuricart.php の
 * トップレベル）から本ファイルの okuricart_uninstall_cleanup() を呼ぶ。将来 Freemius 等の
 * アンインストール処理と競合しないよう、削除ロジックはこの単一のコールバックに集約する
 * （0.1.0 では Freemius SDK は未同梱＝R2で組込）。
 *
 * 「アンインストール時にデータを削除する」設定（okuricart_delete_data_on_uninstall）が
 * ON のサイトのみ jpcart_* テーブル・オプション・transient を削除する。
 * 既定（未設定＝OFF）では何も削除しない＝データは残す。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'okuricart_uninstall_cleanup' ) ) {

	/**
	 * アンインストール時の後片付けエントリポイント。
	 * マルチサイトでは各サイトを個別に処理する（サブサイトにPII/設定/キャッシュを残さない）。
	 * 設定（削除する/しない）もサイトごとに判定する。
	 *
	 * @return void
	 */
	function okuricart_uninstall_cleanup() {
		// register_uninstall_hook 経由でアンインストール処理が走る際に Settings 定義を確実に使えるようにする。
		require_once OKURICART_DIR . 'includes/Admin/class-settings.php';

		if ( is_multisite() ) {
			$okuricart_site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $okuricart_site_ids as $okuricart_site_id ) {
				switch_to_blog( $okuricart_site_id );
				okuricart_uninstall_current_site();
				restore_current_blog();
			}
		} else {
			okuricart_uninstall_current_site();
		}
	}

	/**
	 * 1サイト分の Okuricart データ（jpcart_* テーブル・オプション・transient）を削除する。
	 * 「アンインストール時に削除」設定がONのサイトのみ削除する。
	 *
	 * @return void
	 */
	function okuricart_uninstall_current_site() {
		if ( ! \Okuricart\Admin\Settings::delete_data_on_uninstall() ) {
			return;
		}

		global $wpdb;

		$okuricart_tables = array(
			'jpcart_order_item_link', // shipping_group を参照するので先に削除。
			'jpcart_shipping_group',
			'jpcart_postal_code',
			'jpcart_postal_code_new', // 取り込み失敗で残り得る一時テーブル（P0-2）。
			'jpcart_postal_code_old', // 入れ替え途中で残り得る旧テーブル（P0-2）。
		);

		// アンインストール時の一度限りの後片付けであり、jpcart_* は自社スキーマの
		// 独自テーブルのため直接クエリ・スキーマ変更が必須（CRUD APIの対象外）。
		// $wpdb->prefix は switch_to_blog で対象サイトのプレフィックスに切り替わる。
		foreach ( $okuricart_tables as $okuricart_table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$okuricart_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		delete_option( 'jpcart_db_version' );
		foreach ( \Okuricart\Admin\Settings::option_names() as $okuricart_option ) {
			delete_option( $okuricart_option );
		}

		// 郵便番号取り込みジョブ（P0-2）のランタイムオプションと予約済みアクションを片付ける。
		require_once OKURICART_DIR . 'includes/Admin/class-postal-import-job.php';
		foreach ( \Okuricart\Admin\Postal_Import_Job::runtime_option_names() as $okuricart_option ) {
			delete_option( $okuricart_option );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( \Okuricart\Admin\Postal_Import_Job::HOOK );
			as_unschedule_all_actions( \Okuricart\Admin\Postal_Import_Job::MONTHLY_HOOK );
		}

		okuricart_uninstall_delete_transients();
	}

	/**
	 * 郵便番号→住所ルックアップが残す transient（キャッシュ `okuricart_pc_<zip>` と
	 * レート制限カウンタ `okuricart_pc_rl_*`）を接頭辞一致でまとめて削除する（P2-5）。
	 *
	 * 外部オブジェクトキャッシュ非使用時、transient は options テーブルに
	 * `_transient_okuricart_pc_*` / `_transient_timeout_okuricart_pc_*` として残るため、
	 * 実体・タイムアウト両方の行を削除する。
	 *
	 * @return void
	 */
	function okuricart_uninstall_delete_transients() {
		global $wpdb;

		// LIKE のワイルドカードはリテラルとして扱うため esc_like でエスケープする。
		$like_value   = $wpdb->esc_like( '_transient_okuricart_pc_' ) . '%';
		$like_timeout = $wpdb->esc_like( '_transient_timeout_okuricart_pc_' ) . '%';

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$like_value,
				$like_timeout
			)
		);
	}
}
