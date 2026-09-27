<?php
namespace Okuricart;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 有料版（okuricart-pro・別プラグイン）向けの互換ヘルパ（R2 作業指示書 §2-2）。
 *
 * 有料版は `okuricart_loaded` アクションで起動し、まず Compat::at_least( '0.3.0' ) で無料版の
 * バージョンを確認する。要求バージョン未満なら管理画面に通知を出して停止する（致命的エラーにしない）。
 *
 * ここにあるメソッドと、Shipping_Group_Repository の公開メソッド
 * （create/update/get/get_by_order/delete_by_order/link_item/get_group_id_for_item）は
 * 有料版の公開 API とみなし、シグネチャを変えるときは非推奨期間を置く。
 */
class Compat {

	/**
	 * 無料版のバージョン（OKURICART_VERSION）。
	 *
	 * @return string
	 */
	public static function version() {
		return defined( 'OKURICART_VERSION' ) ? (string) OKURICART_VERSION : '0.0.0';
	}

	/**
	 * 無料版が $required 以上か。
	 *
	 * @param string $required 例: '0.3.0'。
	 * @return bool
	 */
	public static function at_least( $required ) {
		return version_compare( self::version(), (string) $required, '>=' );
	}

	/**
	 * Additional Checkout Fields API でフィールドを登録し、`okuricart_checkout_field_registered` を発火する。
	 *
	 * 無料版（フリガナ・のし）はすべてここを通す。有料版が配達日時指定などのフィールドを
	 * 無料版と同じ順序規約（`index`／`priority`）で追加する際の目印になる。
	 *
	 * @param array $args woocommerce_register_additional_checkout_field() の引数。
	 * @return bool 登録関数が存在し呼び出せた場合 true。
	 */
	public static function register_checkout_field( array $args ) {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || empty( $args['id'] ) ) {
			return false;
		}

		woocommerce_register_additional_checkout_field( $args );

		/**
		 * 無料版が Additional Checkout Fields API でフィールドを1つ登録した。
		 *
		 * @since 0.3.0
		 * @param string $field_id 登録したフィールドID（例: okuricart/kana-last-name）。
		 * @param array  $args     登録に使った引数（location／index 等を含む）。
		 */
		do_action( 'okuricart_checkout_field_registered', (string) $args['id'], $args );

		return true;
	}
}
