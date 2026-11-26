<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once OKURICART_DIR . 'includes/class-compat.php';
require_once OKURICART_DIR . 'includes/Schema/class-migrator.php';
require_once OKURICART_DIR . 'includes/Schema/class-shipping-group-repository.php';
require_once OKURICART_DIR . 'includes/Schema/class-shipping-group-sync.php';

// 有効化フックだけでなく毎回のロードでもバージョンを確認する（更新時の再有効化不要のため）。
\Okuricart\Schema\Migrator::maybe_upgrade();

require_once OKURICART_DIR . 'includes/Admin/class-settings.php';
require_once OKURICART_DIR . 'includes/Checkout/class-furigana-fields.php';
require_once OKURICART_DIR . 'includes/Checkout/class-postal-code-lookup.php';
require_once OKURICART_DIR . 'includes/Checkout/class-postal-code-importer.php';
require_once OKURICART_DIR . 'includes/Checkout/class-postal-code-rest-controller.php';
require_once OKURICART_DIR . 'includes/Checkout/class-input-memory.php';
require_once OKURICART_DIR . 'includes/Checkout/class-delivery-datetime-fields.php';

require_once OKURICART_DIR . 'includes/Admin/class-postal-import-job.php';
require_once OKURICART_DIR . 'includes/Admin/class-japanized-overlap.php';
require_once OKURICART_DIR . 'includes/Shipping/class-free-shipping-bar.php';
require_once OKURICART_DIR . 'includes/Noshi/class-noshi-request-fields.php';
require_once OKURICART_DIR . 'includes/Legal/class-legal-pages.php';

\Okuricart\Checkout\Furigana_Fields::init();
\Okuricart\Noshi\Noshi_Request_Fields::init();
\Okuricart\Checkout\Delivery_DateTime_Fields::init();
\Okuricart\Schema\Shipping_Group_Sync::init();
\Okuricart\Checkout\Postal_Code_Rest_Controller::init();
\Okuricart\Checkout\Input_Memory::init();
\Okuricart\Admin\Postal_Import_Job::init();
\Okuricart\Admin\Japanized_Overlap::init();
\Okuricart\Shipping\Free_Shipping_Bar::init();
\Okuricart\Legal\Legal_Pages::init();

// クラシックチェックアウトの郵便番号を半角に正規化してから WooCommerce の形式チェックに渡す
// （全角入力「１５００００１」が「正しい郵便番号ではありません」で弾かれないように。JS無効時の保険も兼ねる）。
foreach ( array( 'billing', 'shipping' ) as $okuricart_address_type ) {
	add_filter(
		"woocommerce_process_checkout_field_{$okuricart_address_type}_postcode",
		array( '\Okuricart\Checkout\Postal_Code_Lookup', 'normalize_postcode' )
	);
}

// WooCommerce → 設定 →「Okuricart」タブ。WC_Settings_Page は管理画面でのみ定義されるため、
// このフィルタの中で読み込む。
add_filter(
	'woocommerce_get_settings_pages',
	function ( $pages ) {
		require_once OKURICART_DIR . 'includes/Admin/class-settings-page.php';
		$pages[] = new \Okuricart\Admin\Settings_Page();
		return $pages;
	}
);

// プラグイン一覧の「設定」リンク。
add_filter(
	'plugin_action_links_' . plugin_basename( OKURICART_FILE ),
	function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=okuricart' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'okuricart' ) . '</a>' );
		return $links;
	}
);

// WP-CLI: `wp okuricart postal-code import <file>`（日本郵便 utf_ken_all.csv 取り込み）。
add_action( 'cli_init', array( '\Okuricart\Checkout\Postal_Code_Importer', 'register_wp_cli_command' ) );

add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! \Okuricart\Admin\Settings::postal_code_autofill_enabled() ) {
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		wp_enqueue_script(
			'okuricart-postal-code-autofill',
			OKURICART_URL . 'assets/js/postal-code-autofill.js',
			array( 'wp-data' ),
			OKURICART_VERSION,
			true
		);

		wp_localize_script(
			'okuricart-postal-code-autofill',
			'okuricartPostalCode',
			array( 'restUrl' => esc_url_raw( rest_url( 'okuricart/v1/postal-code/' ) ) )
		);
	}
);

// 注文完了画面（注文確認ブロック）の「追加情報」表が、スマホ幅でラベルと値が1行に詰まり
// 罫線が値に重なって見える WooCommerce 本体（11.3 時点）の CSS 不具合を、小さな上書きで直す。
// のし・配達希望日時はこの表に出るため、利用者には Okuricart の不具合に見える。詳細は CSS 内のコメント。
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		wp_enqueue_style(
			'okuricart-order-confirmation',
			OKURICART_URL . 'assets/css/order-confirmation.css',
			array(),
			OKURICART_VERSION
		);
	}
);

// 注文が完全に削除される直前に、紐づく jpcart_shipping_group / jpcart_order_item_link も削除する。
// `woocommerce_before_delete_order`（削除前・$orderを引数に渡す）を使うことで、注文がまだ存在する
// うちに確実にクリーンアップできる。削除後フック（woocommerce_delete_order）で wc_get_order すると、
// 発火タイミングによっては注文が取得できず孤児行が残ることがあった（HPOS/従来で挙動が異なる）。
add_action(
	'woocommerce_before_delete_order',
	function ( $order_id, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( $order instanceof \WC_Order ) {
			\Okuricart\Schema\Shipping_Group_Repository::delete_by_order( $order );
		}
	},
	10,
	2
);

/**
 * 無料版の初期化が完了した。有料版（okuricart-pro・別プラグイン）はこのアクションで起動する。
 * 無料版が未有効ならこのアクションは発火せず、有料版は何もしない（R2 作業指示書 §2-2）。
 *
 * @since 0.3.0
 */
do_action( 'okuricart_loaded' );
