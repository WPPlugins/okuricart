<?php
namespace Okuricart\Legal;

use Okuricart\Admin\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * F-4（R1・無料版 0.5.0）: 法定ページの支援。
 *
 * 日本の通信販売で必要な「特定商取引法に基づく表記」を、店舗が入力した項目から生成し、
 * チェックアウトの注文確定前（最終確認）に法定の確認事項を表示する。
 *
 * 方針（重要）:
 *  - 本機能は法的助言ではない。店舗が入力した値を整形して表示するだけで、返品規約や
 *    プライバシーポリシーの「本文」をこちらで自動生成しない（＝不十分な定型文を配らない）。
 *    設定画面にその旨を明記する。
 *  - 特商法表記は ショートコード [okuricart_tokushoho] で常に最新の設定値を表示する
 *    （ページに本文を焼き込まず、設定＝単一の情報源にする）。「ページを生成」ボタンは、この
 *    ショートコードを内容に持つ固定ページを1枚作る（無ければ作成、あれば公開状態にする）。
 *  - 最終確認表示（改正特商法 2022）: 数量・金額・支払時期/方法・引渡時期は WooCommerce の
 *    注文内容表示が担うため、ここでは主に「申込みの撤回・解除（返品・キャンセル）」の確認と
 *    特商法表記ページへの導線を、ブロック／クラシック両方の確定前に出す。
 */
class Legal_Pages {

	const SHORTCODE         = 'okuricart_tokushoho';
	const ADMIN_POST_ACTION = 'okuricart_generate_tokushoho';
	const PAGE_TITLE_OPTION = '特定商取引法に基づく表記';

	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_tokushoho' ) );
		add_action( 'admin_post_' . self::ADMIN_POST_ACTION, array( __CLASS__, 'handle_generate_page' ) );

		// 最終確認（注文確定前）の法定表示。設定でOFF、または特商法情報が未入力なら出さない。
		if ( Settings::legal_notice_enabled() && Settings::has_tokushoho_data() ) {
			// クラシック: 送信ボタンの直前（規約表示の後）。
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_checkout_notice_classic' ) );
			// ブロック: 合計ブロックの直前へサーバ描画で差し込む（送料無料バーと同じ方式）。
			add_filter( 'render_block_woocommerce/checkout-totals-block', array( __CLASS__, 'inject_into_block' ), 10, 2 );
		}
	}

	/* ------------------------------------------------------------------ *
	 * 特商法表記（ショートコード）
	 * ------------------------------------------------------------------ */

	/**
	 * [okuricart_tokushoho] の描画。設定値から表を組み立てる。
	 *
	 * @return string
	 */
	public static function render_tokushoho() {
		$rows = Settings::tokushoho_fields();

		$html  = '<table class="okuricart-tokushoho">';
		$html .= '<tbody>';
		foreach ( $rows as $label => $value ) {
			$value = (string) $value;
			$cell  = '' === trim( $value ) ? '' : nl2br( esc_html( $value ) );
			// $cell は上で nl2br とエスケープを適用済みのため安全に出力できる。
			$html .= sprintf(
				'<tr><th scope="row">%s</th><td>%s</td></tr>',
				esc_html( $label ),
				$cell
			);
		}
		$html .= '</tbody></table>';

		return $html;
	}

	/* ------------------------------------------------------------------ *
	 * ページ生成（管理画面の admin-post）
	 * ------------------------------------------------------------------ */

	/**
	 * 「特定商取引法に基づく表記」ページを作成/確認して、設定画面に戻る。
	 * nonce + manage_woocommerce で保護。
	 */
	public static function handle_generate_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'okuricart' ) );
		}
		check_admin_referer( self::ADMIN_POST_ACTION );

		$page_id = self::ensure_page();

		$redirect = add_query_arg(
			array(
				'page'                      => 'wc-settings',
				'tab'                       => 'okuricart',
				'okuricart_tokushoho_saved' => $page_id > 0 ? '1' : '0',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * ショートコードを内容に持つ固定ページを用意する。
	 * 既存のIDが有効ならそれを公開状態にし、無ければ新規作成する。
	 *
	 * @return int ページID（失敗時 0）。
	 */
	public static function ensure_page() {
		$existing = Settings::tokushoho_page_id();
		if ( $existing > 0 ) {
			$post = get_post( $existing );
			if ( $post instanceof \WP_Post && 'page' === $post->post_type && 'trash' !== $post->post_status ) {
				if ( 'publish' !== $post->post_status ) {
					wp_update_post(
						array(
							'ID'          => $existing,
							'post_status' => 'publish',
						)
					);
				}
				return $existing;
			}
		}

		$page_id = wp_insert_post(
			array(
				'post_title'   => self::PAGE_TITLE_OPTION,
				'post_content' => '[' . self::SHORTCODE . ']',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			),
			true
		);

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return 0;
		}

		update_option( Settings::LEGAL_PAGE_ID, (int) $page_id );
		return (int) $page_id;
	}

	/**
	 * 生成済み特商法ページのURL（未生成なら空）。
	 */
	public static function tokushoho_url() {
		$id = Settings::tokushoho_page_id();
		if ( $id <= 0 ) {
			return '';
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return '';
		}
		return (string) get_permalink( $id );
	}

	/* ------------------------------------------------------------------ *
	 * 最終確認（注文確定前）の法定表示
	 * ------------------------------------------------------------------ */

	/**
	 * 表示するHTML。返品・キャンセルの記載と特商法ページへの導線を含む。
	 *
	 * @return string
	 */
	public static function notice_html() {
		$text    = Settings::legal_notice_text();
		$returns = trim( Settings::legal_returns() );
		$url     = self::tokushoho_url();

		$html  = '<div class="okuricart-legal-notice">';
		$html .= '<p class="okuricart-legal-notice__text">' . nl2br( esc_html( $text ) ) . '</p>';

		if ( '' !== $returns ) {
			$html .= '<p class="okuricart-legal-notice__returns"><strong>'
				. esc_html__( 'Returns and cancellations', 'okuricart' ) . '</strong><br>'
				. nl2br( esc_html( $returns ) ) . '</p>';
		}

		if ( '' !== $url ) {
			$html .= '<p class="okuricart-legal-notice__link"><a href="' . esc_url( $url ) . '">'
				. esc_html__( 'Specified Commercial Transactions Act Notice', 'okuricart' ) . '</a></p>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * クラシックチェックアウト: 送信ボタンの直前で描画する。
	 */
	public static function render_checkout_notice_classic() {
		echo self::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_html() 内で全値をエスケープ済み。
	}

	/**
	 * ブロックチェックアウト: 合計ブロックの直前に差し込む。
	 *
	 * @param string $content ブロックのHTML。
	 * @param array  $block   ブロック定義（未使用）。
	 * @return string
	 */
	public static function inject_into_block( $content, $block ) {
		unset( $block );
		return self::notice_html() . $content;
	}
}
