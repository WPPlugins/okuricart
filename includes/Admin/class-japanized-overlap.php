<?php
namespace Okuricart\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Japanized for WooCommerce（woocommerce-for-japan）との機能の重なりを知らせる（0.7.3）。
 *
 * 2026-11-13 の確認（WordPress Playground・WooCommerce 最新・Japanized 3.0.2・ブロックのチェックアウト）で、
 * 両方のプラグインで同じ機能をオンにするとチェックアウトに欄が2組並ぶことが分かった。
 *
 * - フリガナ: Japanized の「名前 (よみがな)」と Okuricart のフリガナ欄
 * - 配達希望日: Japanized の配達希望日と Okuricart の配達希望日
 *
 * 方針: Okuricart 側の設定は勝手に変えない（ストアの表示が持ち主の知らないうちに変わらないように）。
 * 両方オンのときだけ、Okuricart の設定画面に「どちらかをオフに」と通知を出す。
 * 判定は Japanized の設定値（オプション）を読むだけで、Japanized のコードは呼ばない。
 */
class Japanized_Overlap {

	/** Japanized for WooCommerce のプラグインファイル（WordPress.org のスラッグ woocommerce-for-japan）。 */
	const PLUGIN_FILE = 'woocommerce-for-japan/woocommerce-for-japan.php';

	/** 重なりの種類: フリガナ。 */
	const FURIGANA = 'furigana';

	/** 重なりの種類: 配達希望日。 */
	const DELIVERY_DATE = 'delivery_date';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Japanized for WooCommerce が有効か。
	 *
	 * @return bool
	 */
	public static function japanized_active() {
		$active = in_array( self::PLUGIN_FILE, (array) get_option( 'active_plugins', array() ), true );

		if ( ! $active && is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active  = isset( $network[ self::PLUGIN_FILE ] );
		}

		return $active;
	}

	/**
	 * 機能ごとに、Japanized 側のどのオプションがオンなら重なりとみなすか。
	 *
	 * @return array<string, string[]> 重なりの種類 => Japanized のオプション名の一覧（どれか1つがオンなら該当）。
	 */
	public static function japanized_option_map() {
		$map = array(
			self::FURIGANA      => array( 'wc4jp-yomigana' ),
			self::DELIVERY_DATE => array( 'wc4jp-delivery-date' ),
		);

		/**
		 * Japanized for WooCommerce の機能がオンかを判定するオプション名の一覧。
		 * Japanized 側で設定名が変わったときに差し替えられるようにしておく。
		 *
		 * @since 0.7.3
		 * @param array<string, string[]> $map 重なりの種類 => オプション名の一覧。
		 */
		return (array) apply_filters( 'okuricart_japanized_option_map', $map );
	}

	/**
	 * Japanized のオプション値が「オン」か。チェックボックスは '1' / 'yes' / 'on' 等で保存される。
	 *
	 * @param mixed $value オプション値。
	 * @return bool
	 */
	protected static function is_on( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		$value = strtolower( trim( (string) $value ) );
		return '' !== $value && ! in_array( $value, array( '0', 'no', 'off', 'false' ), true );
	}

	/**
	 * いま重なっている機能の一覧（Japanized と Okuricart の両方でオンのもの）。
	 *
	 * @return string[] self::FURIGANA / self::DELIVERY_DATE の配列。重なりが無ければ空。
	 */
	public static function overlaps() {
		if ( ! self::japanized_active() ) {
			return array();
		}

		$okuricart_on = array(
			self::FURIGANA      => Settings::kana_enabled(),
			self::DELIVERY_DATE => Settings::delivery_datetime_enabled(),
		);

		$overlaps = array();
		foreach ( self::japanized_option_map() as $feature => $options ) {
			if ( empty( $okuricart_on[ $feature ] ) ) {
				continue;
			}
			foreach ( (array) $options as $option ) {
				if ( self::is_on( get_option( (string) $option ) ) ) {
					$overlaps[] = $feature;
					break;
				}
			}
		}

		return $overlaps;
	}

	/**
	 * いま WooCommerce → 設定 →「Okuricart」タブを開いているか。
	 *
	 * @return bool
	 */
	protected static function on_settings_screen() {
		// 表示先の判定だけで状態は変えないため nonce 不要。
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return 'wc-settings' === $page && 'okuricart' === $tab;
	}

	/**
	 * 通知の各行（重なりの種類 => 説明文）。
	 *
	 * @return array<string, string>
	 */
	public static function messages() {
		return array(
			self::FURIGANA      => sprintf(
				/* translators: %s: Okuricart setting label "Furigana fields". */
				__( 'Furigana: Japanized\'s "Name (yomigana)" and Okuricart\'s furigana fields are both on, so two sets of furigana fields appear. To keep Japanized\'s, turn off "%s" below.', 'okuricart' ),
				__( 'Furigana fields', 'okuricart' )
			),
			self::DELIVERY_DATE => sprintf(
				/* translators: %s: Okuricart setting label "Delivery date and time fields". */
				__( 'Preferred delivery date: the delivery date fields of both Japanized and Okuricart are on, so "Preferred delivery date" appears twice. To keep Japanized\'s, turn off "%s" below.', 'okuricart' ),
				__( 'Delivery date and time fields', 'okuricart' )
			),
		);
	}

	/**
	 * 設定画面に重なりの通知を出す（admin_notices）。
	 */
	public static function render_notice() {
		if ( ! self::on_settings_screen() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$overlaps = self::overlaps();
		if ( empty( $overlaps ) ) {
			return;
		}

		$messages = self::messages();
		?>
		<div class="notice notice-warning okuricart-japanized-overlap">
			<p><strong><?php esc_html_e( 'Okuricart and Japanized for WooCommerce are adding the same fields to the checkout.', 'okuricart' ); ?></strong></p>
			<ul style="list-style: disc; padding-left: 2em;">
				<?php foreach ( $overlaps as $feature ) : ?>
					<?php if ( isset( $messages[ $feature ] ) ) : ?>
						<li><?php echo esc_html( $messages[ $feature ] ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<p><?php esc_html_e( 'Turn one of them off. To keep Okuricart\'s, turn the feature off in the Japanized for WooCommerce settings instead.', 'okuricart' ); ?></p>
		</div>
		<?php
	}
}
