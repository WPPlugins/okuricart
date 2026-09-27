<?php
namespace Okuricart\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * jpcart_shipping_group / jpcart_order_item_link への唯一のアクセス経路（HPOS-safe）。
 *
 * WooCommerceの注文本体（ステータス・明細・金額等）へは必ず CRUD API
 * （wc_get_order() 等）経由でアクセスすること。本クラスが直接 $wpdb を使うのは
 * jpcart_* という「自前のテーブル」に対してのみで、WC側のデータ（post/postmeta、
 * HPOS注文テーブル）には一切触れない。呼び出し側は常に WC_Order / WC_Order_Item を
 * 渡し、生の post ID / order ID を推測して組み立てない（HPOS ON/OFF を問わず
 * $order->get_id() が正しいIDを返すことに委譲する）。
 *
 * jpcart_* は自社スキーマの独自テーブルであり、WP core APIが存在しないため
 * このクラス全体で直接 $wpdb クエリを使う（対象はjpcart_*のみ）。値は全箇所
 * $wpdb->prepare() 経由、テーブル名は table()/link_table() が生成する固定文字列
 * （ユーザー入力を含まない）。注文単位のCRUDであり読み取り頻度・データ量とも
 * 小さいためキャッシュは設けない。以降の直接クエリ・テーブル名連結に対する
 * phpcs:ignore はいずれもこの設計判断に基づく。
 */
class Shipping_Group_Repository {

	/**
	 * insert/update で受け付ける列と $wpdb 用フォーマット指定子。
	 * 配列キーを直接SQL列名として使わないためのホワイトリスト。
	 */
	private static function allowed_columns() {
		return array(
			'seq'             => '%d',
			'dest_zip'        => '%s',
			'dest_pref'       => '%s',
			'dest_city'       => '%s',
			'dest_addr'       => '%s',
			'dest_bld'        => '%s',
			'dest_last'       => '%s',
			'dest_first'      => '%s',
			'dest_kana'       => '%s',
			'dest_tel'        => '%s',
			'carrier'         => '%s',
			'temperature'     => '%s',
			'size_class_id'   => '%d',
			'time_slot'       => '%s',
			'requested_date'  => '%s',
			'computed_fee'    => '%f',
			'exclude_invoice' => '%d',
			'noshi_ref'       => '%d',
		);
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'jpcart_shipping_group';
	}

	private static function link_table() {
		global $wpdb;
		return $wpdb->prefix . 'jpcart_order_item_link';
	}

	/**
	 * @param array $data 許可列（allowed_columns）のみ。未知のキーは無視する。
	 */
	public static function create( \WC_Order $order, array $data ) {
		global $wpdb;

		list( $columns, $formats ) = self::filter_columns( $data );

		$columns['woo_order_id'] = $order->get_id();
		$formats[]               = '%d';

		$wpdb->insert( self::table(), $columns, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		return (int) $wpdb->insert_id;
	}

	public static function update( $group_id, array $data ) {
		global $wpdb;

		list( $columns, $formats ) = self::filter_columns( $data );

		if ( empty( $columns ) ) {
			return false;
		}

		return false !== $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table(),
			$columns,
			array( 'id' => (int) $group_id ),
			$formats,
			array( '%d' )
		);
	}

	public static function get( $group_id ) {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(int) $group_id
			),
			ARRAY_A
		);

		return null === $row ? null : $row;
	}

	/**
	 * @return array<int, array> 配送先を seq 順に並べた配列。
	 */
	public static function get_by_order( \WC_Order $order ) {
		global $wpdb;

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE woo_order_id = %d ORDER BY seq ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$order->get_id()
			),
			ARRAY_A
		);
	}

	public static function delete_by_order( \WC_Order $order ) {
		global $wpdb;

		$group_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT id FROM ' . self::table() . ' WHERE woo_order_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$order->get_id()
			)
		);

		if ( empty( $group_ids ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				'DELETE FROM ' . self::link_table() . " WHERE shipping_group_id IN ({$placeholders})",
				$group_ids
			)
		);

		$wpdb->delete( self::table(), array( 'woo_order_id' => $order->get_id() ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public static function link_item( \WC_Order_Item $item, $group_id ) {
		global $wpdb;

		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::link_table(),
			array(
				'woo_order_item_id' => $item->get_id(),
				'shipping_group_id' => (int) $group_id,
			),
			array( '%d', '%d' )
		);
	}

	public static function get_group_id_for_item( \WC_Order_Item $item ) {
		global $wpdb;

		$group_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				'SELECT shipping_group_id FROM ' . self::link_table() . ' WHERE woo_order_item_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$item->get_id()
			)
		);

		return null === $group_id ? null : (int) $group_id;
	}

	private static function filter_columns( array $data ) {
		$allowed = self::allowed_columns();
		$columns = array();
		$formats = array();

		foreach ( $allowed as $column => $format ) {
			if ( array_key_exists( $column, $data ) ) {
				$columns[ $column ] = $data[ $column ];
				$formats[]          = $format;
			}
		}

		return array( $columns, $formats );
	}
}
