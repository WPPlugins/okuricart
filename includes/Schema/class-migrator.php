<?php
namespace Okuricart\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * jpcart_* テーブルの作成・バージョン管理（dbDelta）。
 *
 * ここで作るのは M0 の背骨となる2テーブルのみ（計画書§10の依存関係:
 * 「M0の shipping_group + 明細 + line_noshi モデル → 送料エンジン(R2) → のし(R3)・複数配送先(R3)」）。
 * 運賃(R2)・のしマスタ(R3)等の残りのテーブルは、各機能のPoCで実データに列を合わせてから
 * 該当リリースで追加する（今ここで先に作ると、実運賃表(#9)やのし要件(R3)と食い違った時に
 * マイグレーションが二度手間になるため）。
 *
 * フリガナ等チェックアウト由来の日本語項目は jpcart_customer_meta を新設せず、
 * WooCommerce Additional Checkout Fields API のネイティブ注文/顧客メタをそのまま使う
 * （PoC #1で実証済み。同じデータを別テーブルに二重管理しない）。
 */
class Migrator {

	const DB_VERSION_OPTION = 'jpcart_db_version';
	const DB_VERSION        = '0.2.0';

	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		self::install();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$shipping_group_table  = $wpdb->prefix . 'jpcart_shipping_group';
		$order_item_link_table = $wpdb->prefix . 'jpcart_order_item_link';
		$postal_code_table     = $wpdb->prefix . 'jpcart_postal_code';

		// shipping_group: 配送先（パッケージ）。送料・のし・複数配送先はすべてこの1行に集約される。
		dbDelta(
			"CREATE TABLE {$shipping_group_table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				woo_order_id BIGINT UNSIGNED NOT NULL,
				seq SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				dest_zip VARCHAR(8) NOT NULL DEFAULT '',
				dest_pref VARCHAR(10) NOT NULL DEFAULT '',
				dest_city VARCHAR(100) NOT NULL DEFAULT '',
				dest_addr VARCHAR(255) NOT NULL DEFAULT '',
				dest_bld VARCHAR(255) NOT NULL DEFAULT '',
				dest_last VARCHAR(100) NOT NULL DEFAULT '',
				dest_first VARCHAR(100) NOT NULL DEFAULT '',
				dest_kana VARCHAR(200) NOT NULL DEFAULT '',
				dest_tel VARCHAR(20) NOT NULL DEFAULT '',
				carrier VARCHAR(20) NOT NULL DEFAULT '',
				temperature VARCHAR(10) NOT NULL DEFAULT 'normal',
				size_class_id BIGINT UNSIGNED NULL,
				time_slot VARCHAR(20) NOT NULL DEFAULT '',
				requested_date DATE NULL,
				computed_fee DECIMAL(10,2) NULL,
				exclude_invoice TINYINT(1) NOT NULL DEFAULT 0,
				noshi_ref BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY woo_order_id (woo_order_id)
			) {$charset_collate};"
		);

		// order_item_link: 注文明細(woo_order_item_id) → 配送先(shipping_group)。
		dbDelta(
			"CREATE TABLE {$order_item_link_table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				woo_order_item_id BIGINT UNSIGNED NOT NULL,
				shipping_group_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY woo_order_item_id (woo_order_item_id),
				KEY shipping_group_id (shipping_group_id)
			) {$charset_collate};"
		);

		// postal_code: 郵便番号→住所の同梱DB（日本郵便 utf_all.csv 由来／月次更新ジョブで差し替え予定）。
		// 1郵便番号に複数町域があるケースに対応するため zip7 は非ユニーク（候補選択UIで使う）。
		dbDelta(
			"CREATE TABLE {$postal_code_table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				zip7 CHAR(7) NOT NULL,
				pref VARCHAR(10) NOT NULL,
				city VARCHAR(100) NOT NULL,
				town VARCHAR(200) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY zip7 (zip7)
			) {$charset_collate};"
		);
	}
}
