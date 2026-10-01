<?php
namespace Okuricart\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce → 設定 →「Okuricart」タブ（無料版の最小限の設定画面）。
 *
 * 方針（開発計画書§5-1/§12）: 無料版は「素っ気ないが使いやすい」。WooCommerce標準の設定UIに
 * 載せるだけで独自のデザインは持たない。凝った管理UX（ダッシュボード・注文一覧の追加列・
 * 整形パネル・一括操作）は有料版の領分のためここには置かない。
 *
 * セキュリティ: 保存は WC_Admin_Settings::save() 経由でのみ行われ、同関数が
 * manage_woocommerce 権限と woocommerce-settings nonce を検証してから本クラスの save() を呼ぶ。
 * 値は WC_Admin_Settings::save_fields() が型ごとにサニタイズし（checkbox は yes/no に正規化）、
 * 保存期間は woocommerce_admin_settings_sanitize_option_* で 30〜90日 に丸める。
 * 出力のエスケープは WooCommerce 標準のフィールド描画が行う。
 */
class Settings_Page extends \WC_Settings_Page {

	public function __construct() {
		$this->id    = 'okuricart';
		$this->label = __( 'Okuricart', 'okuricart' );

		add_filter(
			'woocommerce_admin_settings_sanitize_option_' . Settings::INPUT_MEMORY_TTL,
			array( Settings::class, 'sanitize_ttl_days' )
		);

		// 配達日時指定（F-3）の各値を保存時に正規化する。
		add_filter(
			'woocommerce_admin_settings_sanitize_option_' . Settings::DELIVERY_LEAD_DAYS,
			array( Settings::class, 'sanitize_delivery_lead_days' )
		);
		add_filter(
			'woocommerce_admin_settings_sanitize_option_' . Settings::DELIVERY_WINDOW_DAYS,
			array( Settings::class, 'sanitize_delivery_window_days' )
		);
		add_filter(
			'woocommerce_admin_settings_sanitize_option_' . Settings::DELIVERY_CLOSED_WDAY,
			array( Settings::class, 'sanitize_delivery_closed_weekdays' )
		);

		// 全国データ取り込みの状態・ボタンを描画するカスタムフィールド（P0-2）。表示専用のため
		// 保存対象にしない（null を返すと WC_Admin_Settings::save_fields が保存をスキップする）。
		add_action( 'woocommerce_admin_field_okuricart_postal_import', array( $this, 'render_postal_import_ui' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_okuricart_postal_import_ui', '__return_null' );

		// 特商法ページの生成ボタン（F-4）。表示専用のため保存対象にしない。
		add_action( 'woocommerce_admin_field_okuricart_tokushoho_generate', array( $this, 'render_tokushoho_ui' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_okuricart_tokushoho_ui', '__return_null' );

		parent::__construct();
	}

	/**
	 * 「全国データ取り込み」の状態表示と実行ボタンを描画する（P0-2 カスタムフィールド）。
	 * 保存対象の値は持たず、表示とジョブ起動のみ。ボタンは admin-post + nonce + manage_woocommerce。
	 */
	public function render_postal_import_ui() {
		$count     = \Okuricart\Checkout\Postal_Code_Importer::count();
		$status    = Postal_Import_Job::status();
		$last_at   = Postal_Import_Job::last_import_at();
		$busy      = Postal_Import_Job::is_busy();
		$error_msg = Postal_Import_Job::error_message();

		$status_labels = array(
			'idle'    => __( 'Not run yet', 'okuricart' ),
			'queued'  => __( 'Queued', 'okuricart' ),
			'running' => __( 'Importing…', 'okuricart' ),
			'done'    => __( 'Completed', 'okuricart' ),
			'error'   => __( 'Error', 'okuricart' ),
		);
		$status_text   = isset( $status_labels[ $status ] ) ? $status_labels[ $status ] : $status;

		$count_line = sprintf(
			/* translators: %s: 取り込み済みの件数。 */
			__( 'Records imported: %s', 'okuricart' ),
			number_format_i18n( $count )
		);
		$status_line = sprintf(
			/* translators: %s: 取り込み状態のラベル。 */
			__( 'Status: %s', 'okuricart' ),
			$status_text
		);

		// 表示用フラグ（状態変更を伴わないため nonce 不要）。
		$queued = isset( $_GET['okuricart_postal_queued'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Nationwide data import', 'okuricart' ); ?></th>
			<td class="forminp">
				<?php if ( $queued ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'Import started. It runs in the background. Reload this page in a few minutes to check the status.', 'okuricart' ); ?></p></div>
				<?php endif; ?>
				<p>
					<?php echo esc_html( $count_line ); ?><br>
					<?php if ( $last_at > 0 ) : ?>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: 最終取り込み日時。 */
								__( 'Last import: %s', 'okuricart' ),
								wp_date( 'Y-m-d H:i', $last_at )
							)
						);
						?>
						<br>
					<?php endif; ?>
					<?php echo esc_html( $status_line ); ?>
					<?php if ( 'error' === $status && '' !== $error_msg ) : ?>
						<br><span style="color:#b32d2e;"><?php echo esc_html( $error_msg ); ?></span>
					<?php endif; ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Postal_Import_Job::ADMIN_POST_ACTION ); ?>">
					<?php wp_nonce_field( Postal_Import_Job::ADMIN_POST_ACTION ); ?>
					<button type="submit" class="button" <?php disabled( $busy ); ?>><?php esc_html_e( 'Import nationwide data', 'okuricart' ); ?></button>
				</form>
				<p class="description"><?php esc_html_e( 'Downloads and imports Japan Post\'s nationwide postal code data (about 120,000 records). The import runs in the background, and lookups keep working with the existing data and the external API in the meantime. After the import, you can turn off "External API fallback".', 'okuricart' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * サブタブ（WooCommerce の設定「セクション」）。無料版は「全般」の1つだけ。
	 * 有料版は okuricart_settings_tabs で「送料」「決済」等を足し、その中身は WooCommerce 標準の
	 * woocommerce_get_settings_okuricart（$section_id 付き）または設定セクションレジストリで返す。
	 *
	 * @return array<string, string> セクションID => ラベル（'' が既定タブ）。
	 */
	protected function get_own_sections() {
		/**
		 * 設定タブ「Okuricart」のサブタブ。
		 *
		 * @since 0.3.0
		 * @param array<string, string> $sections セクションID => ラベル。'' は既定タブで、除去しないこと。
		 */
		$sections = (array) apply_filters( 'okuricart_settings_tabs', array( '' => __( 'General', 'okuricart' ) ) );
		if ( ! isset( $sections[''] ) ) {
			$sections = array( '' => __( 'General', 'okuricart' ) ) + $sections;
		}
		return $sections;
	}

	/**
	 * 「特定商取引法に基づく表記」ページの生成ボタンと現在の状態を描画する（F-4 カスタムフィールド）。
	 * 保存対象の値は持たず、表示とページ生成（admin-post + nonce + manage_woocommerce）のみ。
	 */
	public function render_tokushoho_ui() {
		$url   = \Okuricart\Legal\Legal_Pages::tokushoho_url();
		$saved = isset( $_GET['okuricart_tokushoho_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示用フラグ（状態変更なし）。
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Legal notice page', 'okuricart' ); ?></th>
			<td class="forminp">
				<?php if ( $saved ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'The "Specified Commercial Transactions Act notice" page is ready. Its content reflects the values in the form above.', 'okuricart' ); ?></p></div>
				<?php endif; ?>
				<?php if ( '' !== $url ) : ?>
					<p>
						<?php esc_html_e( 'Current page:', 'okuricart' ); ?>
						<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $url ); ?></a>
					</p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( \Okuricart\Legal\Legal_Pages::ADMIN_POST_ACTION ); ?>">
					<?php wp_nonce_field( \Okuricart\Legal\Legal_Pages::ADMIN_POST_ACTION ); ?>
					<button type="submit" class="button">
						<?php echo '' !== $url ? esc_html__( 'Republish page', 'okuricart' ) : esc_html__( 'Create legal notice page', 'okuricart' ); ?>
					</button>
				</form>
				<p class="description"><?php esc_html_e( 'You can also add the shortcode [okuricart_tokushoho] to any page. The content always reflects the form above.', 'okuricart' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * 定休曜日の選択肢（PHP の date('N') と同じ 1=月〜7=日）。
	 * 0 を含まないのは、WooCommerce の multiselect 保存が array_filter で偽値（'0'）を落とすため。
	 *
	 * @return array<int, string>
	 */
	protected static function weekday_options() {
		return array(
			1 => __( 'Monday', 'okuricart' ),
			2 => __( 'Tuesday', 'okuricart' ),
			3 => __( 'Wednesday', 'okuricart' ),
			4 => __( 'Thursday', 'okuricart' ),
			5 => __( 'Friday', 'okuricart' ),
			6 => __( 'Saturday', 'okuricart' ),
			7 => __( 'Sunday', 'okuricart' ),
		);
	}

	/**
	 * 有料版（Okuricart Pro）の案内。説明1段落とリンク1つだけで、追跡・外部通信は一切しない。
	 *
	 * @return array WooCommerce設定APIのフィールド定義（title/sectionend）。
	 */
	public static function pro_notice_fields() {
		$link = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( OKURICART_PRO_URL ),
			esc_html__( 'Learn more about Okuricart Pro', 'okuricart' )
		);

		return array(
			array(
				'id'    => 'okuricart_pro',
				'type'  => 'title',
				'title' => __( 'Okuricart Pro (paid)', 'okuricart' ),
				'desc'  => esc_html__( 'The shipping engine (rate tables, lead times, delivery date/time), shipping label CSV (Yamato B2 Cloud, etc.), payment bridges (KOMOJU / Amazon Pay), full noshi features, multiple shipping addresses, documents, and repeat orders are provided by the separate plugin "Okuricart Pro". Everything in the free version keeps working as is.', 'okuricart' ) . ' ' . $link,
			),
			array(
				'id'   => 'okuricart_pro',
				'type' => 'sectionend',
			),
		);
	}

	/**
	 * @return array WooCommerce設定APIのフィールド定義。
	 */
	protected function get_settings_for_default_section() {
		$defaults = Settings::defaults();

		$settings = array(
			array(
				'id'    => 'okuricart_postal_code',
				'type'  => 'title',
				'title' => __( 'Postal code → address autofill', 'okuricart' ),
			),
			array(
				'id'      => Settings::POSTAL_CODE_AUTOFILL,
				'type'    => 'checkbox',
				'title'   => __( 'Autofill', 'okuricart' ),
				'desc'    => __( 'Fill in prefecture, city, and town from the postal code', 'okuricart' ),
				'default' => $defaults[ Settings::POSTAL_CODE_AUTOFILL ],
			),
			array(
				'id'       => Settings::POSTAL_CODE_ZIPCLOUD,
				'type'     => 'checkbox',
				'title'    => __( 'External API fallback', 'okuricart' ),
				'desc'     => __( 'Query zipcloud (an external service) when the postal code is not found in the site\'s data', 'okuricart' ),
				'desc_tip' => __( 'When enabled, the entered postal code (7 digits only) is sent to zipcloud. You can disable this once Japan Post\'s nationwide data has been imported.', 'okuricart' ),
				'default'  => $defaults[ Settings::POSTAL_CODE_ZIPCLOUD ],
			),
			array(
				'id'       => Settings::BEHIND_PROXY,
				'type'     => 'checkbox',
				'title'    => __( 'Behind CDN/proxy', 'okuricart' ),
				'desc'     => __( 'This site runs behind a CDN or reverse proxy (Cloudflare, etc.)', 'okuricart' ),
				'desc_tip' => __( 'Identifies visitors for the external API (zipcloud) rate limit by CF-Connecting-IP / X-Forwarded-For instead of the server IP. Behind a CDN, all visitors appear to share one IP and lookups may stop working, so turn this on in that case. Enable only with a trusted proxy setup (these headers can be spoofed).', 'okuricart' ),
				'default'  => $defaults[ Settings::BEHIND_PROXY ],
			),
			array(
				'id'   => 'okuricart_postal_import_ui',
				'type' => 'okuricart_postal_import',
			),
			array(
				'id'       => Settings::POSTAL_MONTHLY,
				'type'     => 'checkbox',
				'title'    => __( 'Monthly auto-update', 'okuricart' ),
				'desc'     => __( 'Re-import nationwide data automatically every month', 'okuricart' ),
				'desc_tip' => __( 'A monthly background job re-imports the nationwide data that Japan Post updates every month. You can also click the "Import nationwide data" button manually.', 'okuricart' ),
				'default'  => $defaults[ Settings::POSTAL_MONTHLY ],
			),
			array(
				'id'   => 'okuricart_postal_code',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_input_memory',
				'type'  => 'title',
				'title' => __( 'Input memory', 'okuricart' ),
				'desc'  => __( 'Only with the customer\'s consent, saves their name, address, and phone number in that device\'s browser so they can skip typing next time. The consent checkbox is always shown unchecked (not configurable). Payment information is never saved.', 'okuricart' ),
			),
			array(
				'id'      => Settings::INPUT_MEMORY,
				'type'    => 'checkbox',
				'title'   => __( 'Input memory', 'okuricart' ),
				'desc'    => __( 'Show "Remember my details on this device" at checkout', 'okuricart' ),
				'default' => $defaults[ Settings::INPUT_MEMORY ],
			),
			array(
				'id'                => Settings::INPUT_MEMORY_TTL,
				'type'              => 'number',
				'title'             => __( 'Retention period (days)', 'okuricart' ),
				/* translators: 1: minimum days, 2: maximum days. */
				'desc'              => sprintf( __( '%1$d–%2$d days', 'okuricart' ), Settings::TTL_MIN, Settings::TTL_MAX ),
				'default'           => $defaults[ Settings::INPUT_MEMORY_TTL ],
				'css'               => 'width: 6em;',
				'custom_attributes' => array(
					'min'  => Settings::TTL_MIN,
					'max'  => Settings::TTL_MAX,
					'step' => 1,
				),
			),
			array(
				'id'   => 'okuricart_input_memory',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_kana',
				'type'  => 'title',
				'title' => __( 'Furigana', 'okuricart' ),
			),
			array(
				'id'       => Settings::KANA_ENABLED,
				'type'     => 'checkbox',
				'title'    => __( 'Furigana fields', 'okuricart' ),
				'desc'     => __( 'Show furigana fields (last name / first name) at checkout', 'okuricart' ),
				'desc_tip' => __( 'If another plugin (such as Japanized for WooCommerce) already adds furigana fields, turn this off to avoid duplicate fields.', 'okuricart' ),
				'default'  => $defaults[ Settings::KANA_ENABLED ],
			),
			array(
				'id'      => Settings::KANA_REQUIRED,
				'type'    => 'checkbox',
				'title'   => __( 'Required', 'okuricart' ),
				'desc'    => __( 'Make furigana (last name / first name) required', 'okuricart' ),
				'default' => $defaults[ Settings::KANA_REQUIRED ],
			),
			array(
				'id'       => Settings::KANA_AUTO,
				'type'     => 'checkbox',
				'title'    => __( 'Auto-generate', 'okuricart' ),
				'desc'     => __( 'Fill in furigana automatically as the name (kanji) is typed', 'okuricart' ),
				'desc_tip' => __( 'Fills in the furigana fields from the reading (kana before IME conversion) as the customer types their name in kanji. Customers can edit the furigana manually. Because predictive input on smartphones may give incomplete readings, a message asking customers to check is shown after autofill.', 'okuricart' ),
				'default'  => $defaults[ Settings::KANA_AUTO ],
			),
			array(
				'id'   => 'okuricart_kana',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_free_shipping_bar',
				'type'  => 'title',
				'title' => __( 'Free shipping bar', 'okuricart' ),
			),
			array(
				'id'       => Settings::FREE_SHIPPING_BAR,
				'type'     => 'checkbox',
				'title'    => __( 'Display', 'okuricart' ),
				'desc'     => __( 'Show "¥○ more for free shipping" on the cart and checkout', 'okuricart' ),
				'desc_tip' => __( 'The threshold is the minimum order amount of the "Free shipping" method in your WooCommerce shipping zones. Nothing is shown for zones without a free shipping method.', 'okuricart' ),
				'default'  => $defaults[ Settings::FREE_SHIPPING_BAR ],
			),
			array(
				'id'   => 'okuricart_free_shipping_bar',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_noshi',
				'type'  => 'title',
				'title' => __( 'Noshi requests', 'okuricart' ),
			),
			array(
				'id'       => Settings::NOSHI_ENABLED,
				'type'     => 'checkbox',
				'title'    => __( 'Noshi fields', 'okuricart' ),
				'desc'     => __( 'Show "Request noshi" and the noshi details (inscription, name) at checkout', 'okuricart' ),
				'desc_tip' => __( 'Stores that do not sell gifts can turn this off. Noshi requests saved in past orders are still shown in the admin, emails, and order details.', 'okuricart' ),
				'default'  => $defaults[ Settings::NOSHI_ENABLED ],
			),
			array(
				'id'   => 'okuricart_noshi',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_delivery',
				'type'  => 'title',
				'title' => __( 'Preferred delivery date and time', 'okuricart' ),
				'desc'  => __( 'Lets customers choose a preferred delivery date and time slot at checkout. Available dates are generated from the settings below (lead days, selectable period, closing days), and closed days are not offered. Advanced options such as calculating the earliest delivery date from an origin-to-destination lead-time table are available in Okuricart Pro (paid).', 'okuricart' ),
			),
			array(
				'id'      => Settings::DELIVERY_ENABLED,
				'type'    => 'checkbox',
				'title'   => __( 'Delivery date and time fields', 'okuricart' ),
				'desc'    => __( 'Show "Preferred delivery date" and "Preferred delivery time" at checkout', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_ENABLED ],
			),
			array(
				'id'                => Settings::DELIVERY_LEAD_DAYS,
				'type'              => 'number',
				'title'             => __( 'Lead days', 'okuricart' ),
				'desc'              => __( 'Number of days from today until the first selectable date (e.g. 2 starts from the day after tomorrow)', 'okuricart' ),
				'default'           => $defaults[ Settings::DELIVERY_LEAD_DAYS ],
				'css'               => 'width: 6em;',
				'custom_attributes' => array(
					'min'  => Settings::DELIVERY_LEAD_MIN,
					'max'  => Settings::DELIVERY_LEAD_MAX,
					'step' => 1,
				),
			),
			array(
				'id'                => Settings::DELIVERY_WINDOW_DAYS,
				'type'              => 'number',
				'title'             => __( 'Selectable period (days)', 'okuricart' ),
				'desc'              => __( 'Number of days after the first selectable date that customers can choose', 'okuricart' ),
				'default'           => $defaults[ Settings::DELIVERY_WINDOW_DAYS ],
				'css'               => 'width: 6em;',
				'custom_attributes' => array(
					'min'  => Settings::DELIVERY_WINDOW_MIN,
					'max'  => Settings::DELIVERY_WINDOW_MAX,
					'step' => 1,
				),
			),
			array(
				'id'      => Settings::DELIVERY_CLOSED_WDAY,
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'title'   => __( 'Regular closing days', 'okuricart' ),
				'desc'    => __( 'Selected weekdays are not offered as delivery dates', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_CLOSED_WDAY ],
				'options' => self::weekday_options(),
			),
			array(
				'id'          => Settings::DELIVERY_CLOSED_DATE,
				'type'        => 'textarea',
				'title'       => __( 'Closed dates', 'okuricart' ),
				'desc'        => __( 'One date per line in YYYY-MM-DD format (e.g. 2026-12-31). Use this to exclude year-end holidays, temporary closures, and so on.', 'okuricart' ),
				'default'     => $defaults[ Settings::DELIVERY_CLOSED_DATE ],
				'css'         => 'width: 20em; height: 8em;',
				'placeholder' => "2026-12-31\n2027-01-01",
			),
			array(
				'id'      => Settings::DELIVERY_TIME_SLOTS,
				'type'    => 'textarea',
				'title'   => __( 'Time slot options', 'okuricart' ),
				'desc'    => __( 'One per line. Leave empty to hide the time slot field.', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_TIME_SLOTS ],
				'css'     => 'width: 20em; height: 8em;',
			),
			array(
				'id'   => 'okuricart_delivery',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_legal',
				'type'  => 'title',
				'title' => __( 'Legal notice and required pages', 'okuricart' ),
				'desc'  => __( 'Generates the "Specified Commercial Transactions Act notice" required for mail-order sales in Japan from the fields below. Note: this feature is not legal advice. Please check yourself (with a professional if needed) that the content matches your store\'s actual practices and current law. Return policy and privacy policy texts are not generated.', 'okuricart' ),
			),
			array(
				'id'    => Settings::LEGAL_SELLER_NAME,
				'type'  => 'text',
				'title' => __( 'Seller', 'okuricart' ),
				'desc'  => __( 'Legal name or trade name', 'okuricart' ),
				'css'   => 'min-width: 320px;',
			),
			array(
				'id'    => Settings::LEGAL_SELLER_MANAGER,
				'type'  => 'text',
				'title' => __( 'Responsible manager', 'okuricart' ),
				'css'   => 'min-width: 320px;',
			),
			array(
				'id'    => Settings::LEGAL_SELLER_ADDRESS,
				'type'  => 'textarea',
				'title' => __( 'Address', 'okuricart' ),
				'desc'  => __( 'Postal code and full address', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_SELLER_PHONE,
				'type'  => 'text',
				'title' => __( 'Phone number', 'okuricart' ),
				'desc'  => __( 'A number where you can be reliably reached', 'okuricart' ),
				'css'   => 'min-width: 320px;',
			),
			array(
				'id'    => Settings::LEGAL_SELLER_HOURS,
				'type'  => 'text',
				'title' => __( 'Phone hours', 'okuricart' ),
				'desc'  => __( 'e.g. Weekdays 10:00–17:00 (optional)', 'okuricart' ),
				'css'   => 'min-width: 320px;',
			),
			array(
				'id'    => Settings::LEGAL_SELLER_EMAIL,
				'type'  => 'text',
				'title' => __( 'Email address', 'okuricart' ),
				'css'   => 'min-width: 320px;',
			),
			array(
				'id'      => Settings::LEGAL_PRICE,
				'type'    => 'textarea',
				'title'   => __( 'Price', 'okuricart' ),
				'default' => Settings::LEGAL_PRICE_DEFAULT,
				'css'     => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_EXTRA_FEES,
				'type'  => 'textarea',
				'title' => __( 'Additional fees', 'okuricart' ),
				'desc'  => __( 'Shipping, consumption tax, cash-on-delivery fee, etc.', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_PAYMENT_METHODS,
				'type'  => 'textarea',
				'title' => __( 'Payment methods', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_PAYMENT_TIMING,
				'type'  => 'textarea',
				'title' => __( 'Payment timing', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_DELIVERY_TIMING,
				'type'  => 'textarea',
				'title' => __( 'Delivery timing', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'    => Settings::LEGAL_RETURNS,
				'type'  => 'textarea',
				'title' => __( 'Returns and cancellations', 'okuricart' ),
				'desc'  => __( 'Whether returns are accepted, conditions, who pays return shipping, etc. (also used in the legal notice on the final confirmation screen)', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 6em;',
			),
			array(
				'id'    => Settings::LEGAL_EXTRA,
				'type'  => 'textarea',
				'title' => __( 'Other (optional)', 'okuricart' ),
				'css'   => 'min-width: 320px; height: 4em;',
			),
			array(
				'id'   => 'okuricart_tokushoho_ui',
				'type' => 'okuricart_tokushoho_generate',
			),
			array(
				'id'       => Settings::LEGAL_NOTICE_ENABLED,
				'type'     => 'checkbox',
				'title'    => __( 'Legal notice on final confirmation', 'okuricart' ),
				'desc'     => __( 'Show return/cancellation terms and a link to the legal notice page before the order is placed', 'okuricart' ),
				'desc_tip' => __( 'The 2022 amendment to the Specified Commercial Transactions Act requires the final confirmation screen to show terms for withdrawing or cancelling the order (returns and cancellations). Quantity, amount, payment timing/method, and delivery timing are shown in the WooCommerce order details. Fill in the legal notice details above before enabling this.', 'okuricart' ),
				'default'  => $defaults[ Settings::LEGAL_NOTICE_ENABLED ],
			),
			array(
				'id'      => Settings::LEGAL_NOTICE_TEXT,
				'type'    => 'textarea',
				'title'   => __( 'Final confirmation text', 'okuricart' ),
				'default' => Settings::LEGAL_NOTICE_DEFAULT,
				'css'     => 'min-width: 320px; height: 5em;',
			),
			array(
				'id'   => 'okuricart_legal',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_data',
				'type'  => 'title',
				'title' => __( 'Data', 'okuricart' ),
			),
			array(
				'id'      => Settings::DELETE_DATA,
				'type'    => 'checkbox',
				'title'   => __( 'On uninstall', 'okuricart' ),
				'desc'    => __( 'Delete Okuricart data (postal code data, shipping address data, and settings) when the plugin is deleted', 'okuricart' ),
				'default' => $defaults[ Settings::DELETE_DATA ],
			),
			array(
				'id'   => 'okuricart_data',
				'type' => 'sectionend',
			),
		);

		/**
		 * 設定タブ「Okuricart」（既定セクション）のフィールド定義。有料版がセクションを足す。
		 *
		 * @since 0.3.0
		 * @param array $settings WooCommerce 設定 API のフィールド定義。
		 */
		$settings = (array) apply_filters( 'okuricart_settings_sections', $settings );

		// 有料版の案内は常に末尾（フィルタで足されたセクションより後ろ）。
		return array_merge( $settings, self::pro_notice_fields() );
	}
}
