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
			'idle'    => __( '未実行', 'okuricart' ),
			'queued'  => __( '実行待ち', 'okuricart' ),
			'running' => __( '取り込み中…', 'okuricart' ),
			'done'    => __( '完了', 'okuricart' ),
			'error'   => __( 'エラー', 'okuricart' ),
		);
		$status_text   = isset( $status_labels[ $status ] ) ? $status_labels[ $status ] : $status;

		$count_line = sprintf(
			/* translators: %s: 取り込み済みの件数。 */
			__( '現在の取り込み件数: %s 件', 'okuricart' ),
			number_format_i18n( $count )
		);
		$status_line = sprintf(
			/* translators: %s: 取り込み状態のラベル。 */
			__( '状態: %s', 'okuricart' ),
			$status_text
		);

		// 表示用フラグ（状態変更を伴わないため nonce 不要）。
		$queued = isset( $_GET['okuricart_postal_queued'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( '全国データの取り込み', 'okuricart' ); ?></th>
			<td class="forminp">
				<?php if ( $queued ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( '取り込みを開始しました。バックグラウンドで実行されます。数分後にこのページを再読み込みして状態をご確認ください。', 'okuricart' ); ?></p></div>
				<?php endif; ?>
				<p>
					<?php echo esc_html( $count_line ); ?><br>
					<?php if ( $last_at > 0 ) : ?>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: 最終取り込み日時。 */
								__( '最終取り込み: %s', 'okuricart' ),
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
					<button type="submit" class="button" <?php disabled( $busy ); ?>><?php esc_html_e( '全国データを取り込む', 'okuricart' ); ?></button>
				</form>
				<p class="description"><?php esc_html_e( '日本郵便の全国郵便番号データ（約12万件）をダウンロードして取り込みます。バックグラウンドで実行され、取り込み中も既存データ＋外部APIで補完は続きます。取り込み後は「外部APIでの補完」をOFFにできます。', 'okuricart' ); ?></p>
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
		$sections = (array) apply_filters( 'okuricart_settings_tabs', array( '' => __( '全般', 'okuricart' ) ) );
		if ( ! isset( $sections[''] ) ) {
			$sections = array( '' => __( '全般', 'okuricart' ) ) + $sections;
		}
		return $sections;
	}

	/**
	 * 定休曜日の選択肢（PHP の date('N') と同じ 1=月〜7=日）。
	 * 0 を含まないのは、WooCommerce の multiselect 保存が array_filter で偽値（'0'）を落とすため。
	 *
	 * @return array<int, string>
	 */
	protected static function weekday_options() {
		return array(
			1 => __( '月曜日', 'okuricart' ),
			2 => __( '火曜日', 'okuricart' ),
			3 => __( '水曜日', 'okuricart' ),
			4 => __( '木曜日', 'okuricart' ),
			5 => __( '金曜日', 'okuricart' ),
			6 => __( '土曜日', 'okuricart' ),
			7 => __( '日曜日', 'okuricart' ),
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
			esc_html__( 'Okuricart Pro の詳細を見る', 'okuricart' )
		);

		return array(
			array(
				'id'    => 'okuricart_pro',
				'type'  => 'title',
				'title' => __( 'Okuricart Pro（有料版）', 'okuricart' ),
				'desc'  => esc_html__( '送料エンジン（運賃表・リードタイム・配達日時指定）、送り状CSV（ヤマトB2クラウド等）、決済ブリッジ（KOMOJU／Amazon Pay）、のしフル機能、複数配送先、帳票、リピート注文は、別プラグイン「Okuricart Pro」で提供します。無料版はこのまま全機能を使えます。', 'okuricart' ) . ' ' . $link,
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
				'title' => __( '郵便番号→住所 自動入力', 'okuricart' ),
			),
			array(
				'id'      => Settings::POSTAL_CODE_AUTOFILL,
				'type'    => 'checkbox',
				'title'   => __( '自動入力', 'okuricart' ),
				'desc'    => __( '郵便番号の入力から都道府県・市区町村・町域を自動入力する', 'okuricart' ),
				'default' => $defaults[ Settings::POSTAL_CODE_AUTOFILL ],
			),
			array(
				'id'       => Settings::POSTAL_CODE_ZIPCLOUD,
				'type'     => 'checkbox',
				'title'    => __( '外部APIでの補完', 'okuricart' ),
				'desc'     => __( 'サイト内の郵便番号データに見つからない場合、zipcloud（外部サービス）に問い合わせる', 'okuricart' ),
				'desc_tip' => __( '有効にすると、入力された郵便番号（7桁の数字のみ）が zipcloud に送信されます。日本郵便の全国データを取り込み済みなら無効にできます。', 'okuricart' ),
				'default'  => $defaults[ Settings::POSTAL_CODE_ZIPCLOUD ],
			),
			array(
				'id'       => Settings::BEHIND_PROXY,
				'type'     => 'checkbox',
				'title'    => __( 'CDN／プロキシ配下', 'okuricart' ),
				'desc'     => __( 'CDN／リバースプロキシ（Cloudflare 等）の配下で運用している', 'okuricart' ),
				'desc_tip' => __( '外部API（zipcloud）補完の回数制限に使う訪問者の判別を、サーバのIPではなく CF-Connecting-IP／X-Forwarded-For の値で行います。CDN配下では全訪問者が同じIPに見え、補完が途中で止まることがあるため、その場合にONにしてください。信頼できるプロキシ構成でのみ有効化してください（ヘッダは偽装され得ます）。', 'okuricart' ),
				'default'  => $defaults[ Settings::BEHIND_PROXY ],
			),
			array(
				'id'   => 'okuricart_postal_import_ui',
				'type' => 'okuricart_postal_import',
			),
			array(
				'id'       => Settings::POSTAL_MONTHLY,
				'type'     => 'checkbox',
				'title'    => __( '月次自動更新', 'okuricart' ),
				'desc'     => __( '全国データを毎月自動で再取り込みする', 'okuricart' ),
				'desc_tip' => __( '日本郵便が毎月更新する全国データを、月次のバックグラウンドジョブで自動的に取り込み直します。手動で「全国データを取り込む」ボタンを押すこともできます。', 'okuricart' ),
				'default'  => $defaults[ Settings::POSTAL_MONTHLY ],
			),
			array(
				'id'   => 'okuricart_postal_code',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_input_memory',
				'type'  => 'title',
				'title' => __( '入力記憶', 'okuricart' ),
				'desc'  => __( 'お客様が同意した場合のみ、お名前・住所・電話番号をその端末のブラウザに保存し、次回の入力を省略します。同意チェックボックスは常に未チェックで表示されます（変更不可）。決済情報は保存しません。', 'okuricart' ),
			),
			array(
				'id'      => Settings::INPUT_MEMORY,
				'type'    => 'checkbox',
				'title'   => __( '入力記憶', 'okuricart' ),
				'desc'    => __( 'チェックアウトに「この端末に入力内容を記憶する」を表示する', 'okuricart' ),
				'default' => $defaults[ Settings::INPUT_MEMORY ],
			),
			array(
				'id'                => Settings::INPUT_MEMORY_TTL,
				'type'              => 'number',
				'title'             => __( '保存期間（日）', 'okuricart' ),
				/* translators: 1: minimum days, 2: maximum days. */
				'desc'              => sprintf( __( '%1$d〜%2$d日', 'okuricart' ), Settings::TTL_MIN, Settings::TTL_MAX ),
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
				'title' => __( 'フリガナ', 'okuricart' ),
			),
			array(
				'id'       => Settings::KANA_ENABLED,
				'type'     => 'checkbox',
				'title'    => __( 'フリガナ欄', 'okuricart' ),
				'desc'     => __( 'チェックアウトにフリガナ欄（セイ・メイ）を表示する', 'okuricart' ),
				'desc_tip' => __( '他のプラグイン（Japanized for WooCommerce 等）が既にフリガナ欄を追加している場合は、欄の二重表示を避けるためにOFFにできます。', 'okuricart' ),
				'default'  => $defaults[ Settings::KANA_ENABLED ],
			),
			array(
				'id'      => Settings::KANA_REQUIRED,
				'type'    => 'checkbox',
				'title'   => __( '必須入力', 'okuricart' ),
				'desc'    => __( 'セイ・メイ（フリガナ）を必須項目にする', 'okuricart' ),
				'default' => $defaults[ Settings::KANA_REQUIRED ],
			),
			array(
				'id'       => Settings::KANA_AUTO,
				'type'     => 'checkbox',
				'title'    => __( '自動生成', 'okuricart' ),
				'desc'     => __( '氏名（漢字）の入力に合わせてフリガナを自動で入力する', 'okuricart' ),
				'desc_tip' => __( 'お客様が漢字の氏名を入力する際の読み（IME変換前のかな）からフリガナ欄を自動入力します。お客様はフリガナを手で修正できます。スマートフォンの予測変換では読みが不完全になることがあるため、自動入力後は確認を促す表示を出します。', 'okuricart' ),
				'default'  => $defaults[ Settings::KANA_AUTO ],
			),
			array(
				'id'   => 'okuricart_kana',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_free_shipping_bar',
				'type'  => 'title',
				'title' => __( '送料無料バー', 'okuricart' ),
			),
			array(
				'id'       => Settings::FREE_SHIPPING_BAR,
				'type'     => 'checkbox',
				'title'    => __( '表示', 'okuricart' ),
				'desc'     => __( 'カート・チェックアウトに「あと ¥○ で送料無料」を表示する', 'okuricart' ),
				'desc_tip' => __( 'しきい値は WooCommerce の配送ゾーンの「送料無料」メソッドの最小注文金額を使います。送料無料メソッドが無いゾーンでは何も表示されません。', 'okuricart' ),
				'default'  => $defaults[ Settings::FREE_SHIPPING_BAR ],
			),
			array(
				'id'   => 'okuricart_free_shipping_bar',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_noshi',
				'type'  => 'title',
				'title' => __( 'のし受付', 'okuricart' ),
			),
			array(
				'id'       => Settings::NOSHI_ENABLED,
				'type'     => 'checkbox',
				'title'    => __( 'のし欄', 'okuricart' ),
				'desc'     => __( 'チェックアウトに「のしを希望する」と「のしのご希望（表書き・名入れなど）」を表示する', 'okuricart' ),
				'desc_tip' => __( 'ギフト用途でない店舗はOFFにできます。OFFにしても、過去の注文に保存されたのしの希望は管理画面・メール・注文詳細に表示されます。', 'okuricart' ),
				'default'  => $defaults[ Settings::NOSHI_ENABLED ],
			),
			array(
				'id'   => 'okuricart_noshi',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_delivery',
				'type'  => 'title',
				'title' => __( '配達希望日・時間帯', 'okuricart' ),
				'desc'  => __( 'チェックアウトで、お客様が配達希望日と時間帯を選べるようにします。選べる日付は下の設定（受付までの日数・選択できる期間・定休日）から自動で作られ、休業日は選択肢に出ません。発地→着地のリードタイム表から「最短お届け日」を自動算出する高度な指定は Okuricart Pro（有料版）で提供します。', 'okuricart' ),
			),
			array(
				'id'      => Settings::DELIVERY_ENABLED,
				'type'    => 'checkbox',
				'title'   => __( '配達希望日・時間帯欄', 'okuricart' ),
				'desc'    => __( 'チェックアウトに「配達希望日」と「配達希望時間帯」を表示する', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_ENABLED ],
			),
			array(
				'id'                => Settings::DELIVERY_LEAD_DAYS,
				'type'              => 'number',
				'title'             => __( '受付までの日数', 'okuricart' ),
				'desc'              => __( '今日から何日後を最初に選べるようにするか（例: 2 なら明後日から）', 'okuricart' ),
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
				'title'             => __( '選択できる期間（日）', 'okuricart' ),
				'desc'              => __( '受付開始日から何日先まで選べるようにするか', 'okuricart' ),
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
				'title'   => __( '定休の曜日', 'okuricart' ),
				'desc'    => __( '選んだ曜日は配達希望日に出しません', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_CLOSED_WDAY ],
				'options' => self::weekday_options(),
			),
			array(
				'id'          => Settings::DELIVERY_CLOSED_DATE,
				'type'        => 'textarea',
				'title'       => __( '店休日（個別指定）', 'okuricart' ),
				'desc'        => __( '1行に1日、YYYY-MM-DD 形式で入力します（例: 2026-12-31）。年末年始・臨時休業などをここで除外します。', 'okuricart' ),
				'default'     => $defaults[ Settings::DELIVERY_CLOSED_DATE ],
				'css'         => 'width: 20em; height: 8em;',
				'placeholder' => "2026-12-31\n2027-01-01",
			),
			array(
				'id'      => Settings::DELIVERY_TIME_SLOTS,
				'type'    => 'textarea',
				'title'   => __( '時間帯の候補', 'okuricart' ),
				'desc'    => __( '1行に1件。空にすると時間帯の欄を表示しません。', 'okuricart' ),
				'default' => $defaults[ Settings::DELIVERY_TIME_SLOTS ],
				'css'     => 'width: 20em; height: 8em;',
			),
			array(
				'id'   => 'okuricart_delivery',
				'type' => 'sectionend',
			),

			array(
				'id'    => 'okuricart_data',
				'type'  => 'title',
				'title' => __( 'データ', 'okuricart' ),
			),
			array(
				'id'      => Settings::DELETE_DATA,
				'type'    => 'checkbox',
				'title'   => __( 'アンインストール時', 'okuricart' ),
				'desc'    => __( 'プラグイン削除時に Okuricart のデータ（郵便番号データ・配送先データ・設定）を削除する', 'okuricart' ),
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
