<?php
namespace Okuricart\Schema;

use Okuricart\Checkout\Furigana_Fields;
use Okuricart\Checkout\Postal_Code_Lookup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 注文 ⇄ 配送先レコード（jpcart_shipping_group）の同期（R2 作業指示書 §2-1）。
 *
 * M0 の背骨である jpcart_shipping_group は、送料エンジン・送り状 CSV・複数配送先（いずれも有料版）が
 * 前提にする行だが、0.2.0 までは注文時に作られていなかった。無料版 0.3.0 から、注文ごとに必ず
 * seq = 1 の行を1件作り、全明細をその行に紐づける。
 *
 * - ブロック: woocommerce_store_api_checkout_order_processed／クラシック: woocommerce_checkout_order_created。
 *   どちらもフリガナ等の追加フィールドが注文に保存された後に発火する（dest_kana を埋めるため）。
 * - 管理画面で住所を編集したら（woocommerce_process_shop_order_meta・WC_Meta_Box_Order_Data::save の後）行を更新する。
 *   0.3.0 より前の注文や管理画面で作成した注文のように行が無い場合はこのときに作る。
 * - 公開アクション（有料版の公開 API）:
 *     do_action( 'okuricart_shipping_group_created', int $group_id, WC_Order $order )
 *     do_action( 'okuricart_shipping_group_updated', int $group_id, WC_Order $order )
 *
 * 更新するのは宛先列（dest_*）のみ。carrier／temperature／time_slot／requested_date／computed_fee 等は
 * 有料版が書く列なので、ここでは触らない。明細の紐づけも「未割当の明細」だけを seq=1 に付け、
 * 有料版（複数配送先）が別の行に割り当てた明細は付け替えない。
 */
class Shipping_Group_Sync {

	/**
	 * 宛先列の最大文字数（Migrator の CREATE TABLE と揃える）。超過分は切り詰めて INSERT 失敗を防ぐ。
	 */
	const COLUMN_LENGTHS = array(
		'dest_zip'   => 8,
		'dest_pref'  => 10,
		'dest_city'  => 100,
		'dest_addr'  => 255,
		'dest_bld'   => 255,
		'dest_last'  => 100,
		'dest_first' => 100,
		'dest_kana'  => 200,
		'dest_tel'   => 20,
	);

	public static function init() {
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'sync_on_checkout' ) );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'sync_on_checkout' ) );
		// WC_Meta_Box_Order_Data::save（priority 40）で住所が保存された後に同期する。
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'sync_on_admin_save' ), 60, 2 );
	}

	/**
	 * @param mixed $order WC_Order（ブロック・クラシックとも注文オブジェクトが渡る）。
	 */
	public static function sync_on_checkout( $order ) {
		if ( $order instanceof \WC_Order ) {
			self::sync( $order );
		}
	}

	/**
	 * @param int   $order_id 注文ID（従来ストレージでは post ID）。
	 * @param mixed $order    WC_Order（HPOS）または WP_Post（従来ストレージ）。
	 */
	public static function sync_on_admin_save( $order_id, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		self::sync( $order );
	}

	/**
	 * 注文の配送先（無ければ請求先）を seq=1 の行に反映し、未割当の明細を紐づける。
	 *
	 * @return int 行ID（作成できなかった場合は 0）。
	 */
	public static function sync( \WC_Order $order ) {
		$data    = self::destination_from_order( $order );
		$primary = self::primary_group( $order );

		if ( null !== $primary ) {
			$group_id = (int) $primary['id'];
			Shipping_Group_Repository::update( $group_id, $data );
			self::link_unassigned_items( $order, $group_id );

			/**
			 * 配送先レコード（seq=1）が注文の住所で更新された。
			 *
			 * @since 0.3.0
			 * @param int       $group_id jpcart_shipping_group.id
			 * @param \WC_Order $order    注文。
			 */
			do_action( 'okuricart_shipping_group_updated', $group_id, $order );

			return $group_id;
		}

		$data['seq'] = 1;
		$group_id    = Shipping_Group_Repository::create( $order, $data );
		if ( $group_id <= 0 ) {
			return 0;
		}
		self::link_unassigned_items( $order, $group_id );

		/**
		 * 注文に対して配送先レコード（seq=1）が作成された。
		 *
		 * @since 0.3.0
		 * @param int       $group_id jpcart_shipping_group.id
		 * @param \WC_Order $order    注文。
		 */
		do_action( 'okuricart_shipping_group_created', $group_id, $order );

		return $group_id;
	}

	/**
	 * 注文の主配送先（seq=1。無ければ seq 最小の行）。
	 *
	 * @return array|null
	 */
	public static function primary_group( \WC_Order $order ) {
		$groups = Shipping_Group_Repository::get_by_order( $order );
		foreach ( $groups as $group ) {
			if ( 1 === (int) $group['seq'] ) {
				return $group;
			}
		}
		return empty( $groups ) ? null : $groups[0];
	}

	/**
	 * 注文の配送先住所（無ければ請求先）から宛先列を組み立てる。
	 *
	 * @return array<string, string>
	 */
	public static function destination_from_order( \WC_Order $order ) {
		$type = $order->has_shipping_address() ? 'shipping' : 'billing';

		$country = (string) $order->{"get_{$type}_country"}();
		$state   = (string) $order->{"get_{$type}_state"}();
		$states  = ( function_exists( 'WC' ) && WC()->countries ) ? WC()->countries->get_states( $country ) : array();
		$pref    = is_array( $states ) && isset( $states[ $state ] ) ? $states[ $state ] : $state;

		$tel = 'shipping' === $type ? (string) $order->get_shipping_phone() : '';
		if ( '' === $tel ) {
			$tel = (string) $order->get_billing_phone();
		}

		$data = array(
			'dest_zip'   => Postal_Code_Lookup::normalize_postcode( $order->{"get_{$type}_postcode"}() ),
			'dest_pref'  => $pref,
			'dest_city'  => (string) $order->{"get_{$type}_city"}(),
			'dest_addr'  => (string) $order->{"get_{$type}_address_1"}(),
			'dest_bld'   => (string) $order->{"get_{$type}_address_2"}(),
			'dest_last'  => (string) $order->{"get_{$type}_last_name"}(),
			'dest_first' => (string) $order->{"get_{$type}_first_name"}(),
			// 配送先カナ。別配送先OFFの注文は get_full_kana() が請求先カナで補完する。
			'dest_kana'  => Furigana_Fields::get_full_kana( $order, 'shipping' ),
			'dest_tel'   => $tel,
		);

		foreach ( self::COLUMN_LENGTHS as $column => $length ) {
			$data[ $column ] = mb_substr( (string) $data[ $column ], 0, $length, 'UTF-8' );
		}

		return $data;
	}

	/**
	 * まだどの配送先にも紐づいていない明細（line_item）を $group_id に紐づける。
	 */
	private static function link_unassigned_items( \WC_Order $order, $group_id ) {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item ) {
				continue;
			}
			if ( null === Shipping_Group_Repository::get_group_id_for_item( $item ) ) {
				Shipping_Group_Repository::link_item( $item, $group_id );
			}
		}
	}
}
