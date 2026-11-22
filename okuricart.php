<?php
/**
 * Plugin Name:       Okuricart – Japanese Checkout for WooCommerce
 * Description:       Adds a reliable, polished, easy-to-set-up Japanese checkout for gift and food stores to WooCommerce: furigana, postal code to address autofill, nationwide postal code data import, input memory, free shipping bar, noshi requests, preferred delivery date and time, and a Specified Commercial Transactions Act notice.
 * Version:           0.7.4
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.9
 * WC tested up to:   11.3
 * Author:            Okuricart
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       okuricart
 * Domain Path:       /languages
 *
 * ⚠ 旧ブランド名「Todoke」は todoke®（アローリンク）との商標衝突懸念（区分9/35）があったため
 * 「Okuru Cart」（chore/rename-okuru-cart）を経て「Okuricart」へ改称（chore/rename-okuricart）。今後も名称変更の可能性に備え、
 * 名称・スラッグ・テキストドメインは一箇所で定義し差し替え可能な状態を維持すること。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'OKURICART_VERSION', '0.7.4' );
define( 'OKURICART_FILE', __FILE__ );
define( 'OKURICART_DIR', plugin_dir_path( __FILE__ ) );
define( 'OKURICART_URL', plugin_dir_url( __FILE__ ) );
// ブランド名/スラッグは将来また変更される可能性があるため、
// 差し替えが必要な箇所（将来の外部連携等）から参照する一点物としてここに定義する。
define( 'OKURICART_SLUG', 'okuricart' );
// 有料版（Okuricart Pro）の案内先。設定画面末尾のリンク1つにだけ使う（外部通信・追跡はしない）。
if ( ! defined( 'OKURICART_PRO_URL' ) ) {
	define( 'OKURICART_PRO_URL', 'https://okuricart.com/pro/' );
}

/**
 * アンインストール時のデータ削除（P1-2）。uninstall.php は置かず、WordPress 標準の
 * register_uninstall_hook で登録する。register_uninstall_hook は呼ばれた時点で
 * uninstall_plugins オプションへ登録される仕組みのため、plugins_loaded の外（トップレベル）で呼ぶ。
 * 実際の削除は includes/uninstall-cleanup.php の okuricart_uninstall_cleanup() が行う
 * （「アンインストール時に削除」設定がONのサイトのみ・マルチサイトは各サイト個別）。
 *
 * ※ Freemius SDK は 0.1.0 では未同梱。有料プランを導入するリリース（R2）で公式手順に沿って組み込む。
 */
require_once OKURICART_DIR . 'includes/uninstall-cleanup.php';
register_uninstall_hook( OKURICART_FILE, 'okuricart_uninstall_cleanup' );

/**
 * WooCommerce 機能互換の宣言（HPOS = custom_order_tables / Cart & Checkout Blocks）。
 * 注文アクセスは必ず CRUD API（wc_get_order 等）経由にすること（直接SQL/get_post_meta禁止）。
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * 1サイト分のインストール（jpcart_* テーブル作成＋サンプル郵便番号投入）。
 * 有効化リクエストでは（まだ非アクティブ扱いのため）通常の plugins_loaded フックが
 * 発火しないので、ここで直接ファイルを読み込んで実行する。
 *
 * @return void
 */
function okuricart_install_current_site() {
	require_once OKURICART_DIR . 'includes/Schema/class-migrator.php';
	\Okuricart\Schema\Migrator::install();

	require_once OKURICART_DIR . 'includes/Checkout/class-postal-code-importer.php';
	if ( \Okuricart\Checkout\Postal_Code_Importer::is_empty() ) {
		\Okuricart\Checkout\Postal_Code_Importer::import_from_csv( OKURICART_DIR . 'data/postal-code-sample.csv' );
	}

	// 全国データの初回取り込みをバックグラウンドで予約する（P0-2）。取り込み完了までは
	// 同梱サンプル＋zipcloud で補完が続くため体験は途切れない。月次自動更新も設定に従い予約する。
	require_once OKURICART_DIR . 'includes/Admin/class-settings.php';
	require_once OKURICART_DIR . 'includes/Admin/class-postal-import-job.php';
	\Okuricart\Admin\Postal_Import_Job::schedule_now();
	\Okuricart\Admin\Postal_Import_Job::sync_monthly_schedule();
}

// 有効化時にインストールする。ネットワーク一括有効化ではネットワーク内の全サイトを処理する
// （$network_wide は WordPress が register_activation_hook のコールバックへ渡す）。
register_activation_hook(
	__FILE__,
	function ( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $okuricart_site_id ) {
				switch_to_blog( $okuricart_site_id );
				okuricart_install_current_site();
				restore_current_blog();
			}
			return;
		}
		okuricart_install_current_site();
	}
);

// マルチサイトで新規サイトが作られたとき、本プラグインがネットワーク有効化されていれば
// そのサイトにもテーブル・サンプルを用意する。
add_action(
	'wp_initialize_site',
	function ( $new_site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( OKURICART_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $new_site->blog_id );
		okuricart_install_current_site();
		restore_current_blog();
	}
);

/**
 * 翻訳の読み込み。原文は英語で、日本語訳（languages/okuricart-ja.po/.mo）を同梱する。
 *
 * 1. translate.wordpress.org の言語パック（wp-content/languages/plugins/）があればそれを先に読む
 *    （翻訳チームが承認した訳を優先する）。
 * 2. 続けて同梱の訳も読む。WordPress 6.5 以降は同じテキストドメインに複数の訳ファイルを読み込むと
 *    先に読んだものから順に探すため、言語パックにまだ無い文（新しい版で増えた文）だけが同梱の訳で補われる。
 *    言語パックだけを読むと、翻訳の承認が済むまで新しい文が英語のまま出てしまう（0.7.3 で確認）。
 *
 * ブロックチェックアウトの欄は woocommerce_init（= WooCommerce の init 優先度0）で登録されるため、
 * それより前に読み込むよう優先度 -1 にする。
 */
function okuricart_load_textdomain( $locale = '' ) {
	if ( ! is_string( $locale ) || '' === $locale ) {
		$locale = determine_locale();
	}
	/** This filter is documented in wp-includes/l10n.php */
	$locale = apply_filters( 'plugin_locale', $locale, 'okuricart' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress コアのフィルタ。

	// WordPress 6.7 以降の「必要になったときに読む」仕組み向けに、同梱の訳の場所を登録しておく。
	load_plugin_textdomain( 'okuricart', false, dirname( plugin_basename( OKURICART_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- 同梱の日本語訳を読み込むため。

	// 言語パック → 同梱の訳 の順に読む（先に読んだ方が優先。無いファイルは読み飛ばされる）。
	// load_textdomain() は .l10n.php があればそちらを使い、同じファイルの二重読み込みもしない。
	foreach ( array( WP_LANG_DIR . '/plugins', OKURICART_DIR . 'languages' ) as $okuricart_lang_dir ) {
		load_textdomain( 'okuricart', $okuricart_lang_dir . '/okuricart-' . $locale . '.mo', $locale );
	}
}
add_action( 'init', 'okuricart_load_textdomain', -1 );
// 表示言語の切り替え（注文メールを顧客の言語で送るとき等）で訳が外されたら、同じ順で読み直す。
add_action( 'change_locale', 'okuricart_load_textdomain' );

/**
 * ブートストラップ。WooCommerce 未有効なら停止（Requires Plugins は WP6.5+ が担保）。
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>'
					. esc_html__( 'Okuricart requires WooCommerce.', 'okuricart' )
					. '</p></div>';
				}
			);
			return;
		}

		// TODO(M0): 残りのモジュールは順次 bootstrap.php から読み込む
		//   includes/Schema/       … jpcart_* テーブル定義・マイグレーション（R2以降）
		//   includes/Shipping/     … 送料エンジン・リードタイム・運賃インポート・送り状CSV(B2)
		//   includes/Noshi/        … のしマスタ・整合・SVGプレビュー
		//   includes/MultiShipping/… 複数配送先(方式A)・住所帳・宛先CSV
		//   includes/Payments/     … 決済抽象化+KOMOJU/AmazonPayアダプタ・Webhook(IPN)
		//   includes/Repeat/       … リピート注文・割引・リマインダー
		//   includes/Invoice/      … mPDF帳票
		//   includes/Admin/        … 管理UI（共通デザインシステム）
		require_once OKURICART_DIR . 'includes/bootstrap.php';
	}
);
