<?php
namespace Okuricart\Shipping;

use Okuricart\Admin\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 送料無料バー「あと ¥○ で送料無料」（F-1・計画書§5-1）。
 *
 * しきい値は新設せず、WooCommerce の配送ゾーンにある「送料無料」メソッド
 * （WC_Shipping_Free_Shipping）の min_amount を読む。対象は requires が min_amount / either の
 * もののみ。送料無料メソッドが無いゾーンでは何も表示しない。
 *
 * 比較する金額は WC_Shipping_Free_Shipping::is_available() と同じルール（税込表示設定・
 * ignore_discounts を尊重）で算出し、判定が本体とズレないようにする。
 *
 * 表示: クラシックはカート/チェックアウトの合計直前フックへ出力（WooCommerce が Ajax で
 * 合計を再描画するたびフックが再発火して更新される）。ブロックは合計ブロックの直前へ
 * サーバ描画で差し込み、Store API 拡張＋小さな JS でカート更新時にリロードなしで更新する。
 */
class Free_Shipping_Bar {

	/** Store API 拡張の名前空間。 */
	const STORE_API_NAMESPACE = 'okuricart';

	public static function init() {
		if ( ! Settings::free_shipping_bar_enabled() ) {
			return;
		}

		// クラシック（ショートコード）チェックアウト／カート。
		add_action( 'woocommerce_before_cart_totals', array( __CLASS__, 'render_classic' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( __CLASS__, 'render_classic' ) );

		// ブロック（Cart & Checkout Blocks）: 合計ブロックの直前へ差し込む。
		add_filter( 'render_block_woocommerce/cart-totals-block', array( __CLASS__, 'inject_into_block' ), 10, 2 );
		add_filter( 'render_block_woocommerce/checkout-totals-block', array( __CLASS__, 'inject_into_block' ), 10, 2 );

		// Store API のカート情報に okuricart 拡張データを載せる（ブロックのリロードなし更新用）。
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api_data' ) );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * 現在のカートに対する送料無料バーの状態を返す。送料無料メソッドが無ければ null。
	 *
	 * @return array{min:float,total:float,remaining:float,achieved:bool}|null
	 */
	public static function get_status() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}

		$method = self::find_free_shipping_method();
		if ( ! $method ) {
			return null;
		}

		$min = (float) $method->min_amount;
		if ( $min <= 0 ) {
			return null;
		}

		$total     = self::qualifying_total( $method );
		$remaining = $min - $total;

		return array(
			'min'       => $min,
			'total'     => $total,
			'remaining' => max( 0.0, $remaining ),
			'achieved'  => $remaining <= 0,
		);
	}

	/**
	 * 現在のカートの配送先ゾーンから、対象となる送料無料メソッドを1つ探す。
	 *
	 * @return \WC_Shipping_Free_Shipping|null
	 */
	private static function find_free_shipping_method() {
		if ( ! class_exists( '\WC_Shipping_Zones' ) ) {
			return null;
		}

		$packages = WC()->cart->get_shipping_packages();
		foreach ( (array) $packages as $package ) {
			$zone = \WC_Shipping_Zones::get_zone_matching_package( $package );
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				if ( $method instanceof \WC_Shipping_Free_Shipping
					&& in_array( $method->requires, array( 'min_amount', 'either' ), true )
					&& (float) $method->min_amount > 0 ) {
					return $method;
				}
			}
		}

		return null;
	}

	/**
	 * 送料無料判定に使う金額。WC_Shipping_Free_Shipping::is_available() と同じ計算。
	 *
	 * @param \WC_Shipping_Free_Shipping $method 送料無料メソッド。
	 * @return float
	 */
	private static function qualifying_total( $method ) {
		$cart = WC()->cart;

		// WC_Cart の非推奨プロパティ tax_display_cart は使わない（WooCommerce 4.4 で非推奨）。Store API の通信中に
		// 読むと WooCommerce が非推奨の警告を記録し、WordPress Playground（Live Preview）ではその通信が
		// 失敗して「サーバーから正しい応答がありませんでした」が出ていた（0.7.4 で修正）。
		$total = (float) $cart->get_displayed_subtotal();

		if ( 'no' === $method->ignore_discounts ) {
			$total = $total - (float) $cart->get_discount_total();
			if ( $cart->display_prices_including_tax() ) {
				$total = $total - (float) $cart->get_discount_tax();
			}
		}

		return round( $total, wc_get_price_decimals() );
	}

	/**
	 * バーの文言（HTML）。未達は「あと ¥{差額} で送料無料」、達成時は「送料無料です」。
	 *
	 * @param array $status get_status() の戻り値。
	 * @return string
	 */
	public static function message_html( array $status ) {
		if ( $status['achieved'] ) {
			return esc_html__( 'Free shipping unlocked', 'okuricart' );
		}

		return sprintf(
			/* translators: %s: 送料無料までの残り金額（wc_price 整形済み）。 */
			esc_html__( '%s more for free shipping', 'okuricart' ),
			wp_kses_post( wc_price( $status['remaining'] ) )
		);
	}

	/**
	 * バーの外枠 HTML を返す。$status が null のときは非表示状態の空コンテナ
	 * （ブロックはゾーン変更で後から有効化され得るため、JS が更新できるよう枠は残す）。
	 *
	 * @param array|null $status get_status() の戻り値。
	 * @return string
	 */
	public static function bar_html( $status ) {
		$active  = null !== $status;
		$classes = 'okuricart-free-shipping-bar';
		if ( $active && $status['achieved'] ) {
			$classes .= ' is-achieved';
		}
		$inner = $active ? self::message_html( $status ) : '';

		return sprintf(
			'<div class="%1$s" data-okuricart-free-shipping%2$s><span class="okuricart-fsb-text">%3$s</span></div>',
			esc_attr( $classes ),
			$active ? '' : ' hidden',
			$inner // 既に esc/kses 済みの断片。
		);
	}

	/**
	 * クラシック向け出力（合計の直前フック）。
	 */
	public static function render_classic() {
		$status = self::get_status();
		if ( null === $status ) {
			return;
		}
		echo self::bar_html( $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bar_html 内で各値を esc 済み。
	}

	/**
	 * ブロック向け: 合計ブロックの直前へバーを差し込む。
	 *
	 * @param string $block_content 既存のブロック HTML。
	 * @param array  $block         ブロック定義（未使用）。
	 * @return string
	 */
	public static function inject_into_block( $block_content, $block ) {
		unset( $block );
		$bar = self::bar_html( self::get_status() );

		// ブロックのルート要素の内側（先頭）に差し込む。ブロックの前に置くと、チェックアウトの
		// サイドバーレイアウト（main と sidebar が横並びの flex）ではバーが独立した「列」として
		// 描画され、ページ全高の帯になってしまう（Twenty Twenty-Five ＋ WC 11.2 で確認）。
		if ( preg_match( '/^\s*<div\b[^>]*>/i', (string) $block_content, $matches, PREG_OFFSET_CAPTURE ) ) {
			$position = $matches[0][1] + strlen( $matches[0][0] );
			return substr_replace( $block_content, $bar, $position, 0 );
		}

		return $bar . $block_content;
	}

	/**
	 * Store API のカート情報に送料無料バーの状態（有効/文言）を載せる。
	 */
	public static function register_store_api_data() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::STORE_API_NAMESPACE,
				'data_callback'   => array( __CLASS__, 'store_api_data' ),
				'schema_callback' => array( __CLASS__, 'store_api_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API 拡張データ。
	 *
	 * @return array
	 */
	public static function store_api_data() {
		$status = self::get_status();

		return array(
			'free_shipping_bar' => array(
				'active'   => null !== $status,
				'achieved' => null !== $status && $status['achieved'],
				'message'  => null !== $status ? self::message_html( $status ) : '',
			),
		);
	}

	/**
	 * Store API 拡張スキーマ。
	 *
	 * @return array
	 */
	public static function store_api_schema() {
		return array(
			'free_shipping_bar' => array(
				'description' => __( 'Free shipping bar status', 'okuricart' ),
				'type'        => 'object',
				'readonly'    => true,
				'properties'  => array(
					'active'   => array(
						'type'     => 'boolean',
						'readonly' => true,
					),
					'achieved' => array(
						'type'     => 'boolean',
						'readonly' => true,
					),
					'message'  => array(
						'type'     => 'string',
						'readonly' => true,
					),
				),
			),
		);
	}

	/**
	 * ブロックのカート/チェックアウトでリロードなし更新するための JS を読み込む。
	 */
	public static function enqueue() {
		if ( ! function_exists( 'is_cart' ) || ( ! is_cart() && ! is_checkout() ) ) {
			return;
		}

		wp_enqueue_script(
			'okuricart-free-shipping-bar',
			OKURICART_URL . 'assets/js/free-shipping-bar.js',
			array( 'wp-data' ),
			OKURICART_VERSION,
			true
		);

		wp_enqueue_style(
			'okuricart-free-shipping-bar',
			OKURICART_URL . 'assets/css/free-shipping-bar.css',
			array(),
			OKURICART_VERSION
		);
	}
}
