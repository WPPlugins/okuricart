<?php
namespace Okuricart\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 郵便番号→住所。同梱DB（jpcart_postal_code・日本郵便 utf_all.csv 由来）を主経路、
 * zipcloud（https://zipcloud.ibsnet.co.jp/）を fallback（無SLA・主経路にしない）とする。
 *
 * 同梱DBは data/postal-code-sample.csv の開発用サンプルのみを含む。
 * 全国分の utf_all.csv 取り込み・月次更新ジョブは別途実装する（本PoCのスコープ外）。
 */
class Postal_Code_Lookup {

	/**
	 * 見つかった郵便番号→住所のキャッシュ保持期間。jpcart_postal_code は月次更新以外変化せず、
	 * zipcloud の結果も安定しているため長めでよい。未ヒットはキャッシュしない（列挙攻撃で
	 * wp_options を膨張させないため）。
	 */
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * zipcloud（外部）へのフォールバック呼び出しのIP単位レート制限。公開エンドポイントが
	 * 無認証のため、悪用時に自サイトが zipcloud への大量問い合わせ踏み台になるのを防ぐ。
	 * 正規の利用者は1回の注文で数件しか問い合わせないため、この上限で支障はない。
	 *
	 * CDN/リバースプロキシ配下で「配下設定」OFF のままだと全訪問者が同一 REMOTE_ADDR を共有し
	 * この上限を食い合う。無言で補完が止まらないよう余裕を持たせ、踏み台化はサイト全体の上限
	 * （ZIPCLOUD_GLOBAL_MAX_PER_WINDOW）で抑える。プロキシ配下では設定で本来のIPを使える。
	 */
	const ZIPCLOUD_MAX_PER_WINDOW = 120;
	const ZIPCLOUD_WINDOW_SECONDS = 600;

	/**
	 * サイト全体（IP横断）の上限。CDN/リバースプロキシ配下で全訪問者が同一 REMOTE_ADDR に
	 * 見える環境では IP 単位の制限が機能しないため、最後の砦としてサイト全体の上限も設ける。
	 */
	const ZIPCLOUD_GLOBAL_MAX_PER_WINDOW = 600;

	/**
	 * JIS X 0401 都道府県コード順。WooCommerceのJP州コード（JP01〜JP47）と一致する。
	 */
	private static function pref_state_codes() {
		return array(
			'北海道'  => 'JP01',
			'青森県'  => 'JP02',
			'岩手県'  => 'JP03',
			'宮城県'  => 'JP04',
			'秋田県'  => 'JP05',
			'山形県'  => 'JP06',
			'福島県'  => 'JP07',
			'茨城県'  => 'JP08',
			'栃木県'  => 'JP09',
			'群馬県'  => 'JP10',
			'埼玉県'  => 'JP11',
			'千葉県'  => 'JP12',
			'東京都'  => 'JP13',
			'神奈川県' => 'JP14',
			'新潟県'  => 'JP15',
			'富山県'  => 'JP16',
			'石川県'  => 'JP17',
			'福井県'  => 'JP18',
			'山梨県'  => 'JP19',
			'長野県'  => 'JP20',
			'岐阜県'  => 'JP21',
			'静岡県'  => 'JP22',
			'愛知県'  => 'JP23',
			'三重県'  => 'JP24',
			'滋賀県'  => 'JP25',
			'京都府'  => 'JP26',
			'大阪府'  => 'JP27',
			'兵庫県'  => 'JP28',
			'奈良県'  => 'JP29',
			'和歌山県' => 'JP30',
			'鳥取県'  => 'JP31',
			'島根県'  => 'JP32',
			'岡山県'  => 'JP33',
			'広島県'  => 'JP34',
			'山口県'  => 'JP35',
			'徳島県'  => 'JP36',
			'香川県'  => 'JP37',
			'愛媛県'  => 'JP38',
			'高知県'  => 'JP39',
			'福岡県'  => 'JP40',
			'佐賀県'  => 'JP41',
			'長崎県'  => 'JP42',
			'熊本県'  => 'JP43',
			'大分県'  => 'JP44',
			'宮崎県'  => 'JP45',
			'鹿児島県' => 'JP46',
			'沖縄県'  => 'JP47',
		);
	}

	public static function state_code_for_pref( $pref_name ) {
		$codes = self::pref_state_codes();
		return isset( $codes[ $pref_name ] ) ? $codes[ $pref_name ] : '';
	}

	/**
	 * 全角数字→半角に変換し、数字以外を除去して7桁の郵便番号文字列を得る。
	 * 全角「１２３４５６７」やハイフン付き「100-0005」も同じ結果に正規化する
	 * （フロントJS側の正規化と揃える）。
	 *
	 * @param mixed $zip 入力値。
	 * @return string 数字のみの文字列（桁数は呼び出し側で確認する）。
	 */
	public static function normalize_zip( $zip ) {
		$zip = mb_convert_kana( (string) $zip, 'n', 'UTF-8' );
		return preg_replace( '/[^0-9]/', '', $zip );
	}

	/**
	 * 郵便番号の全角数字・全角ハイフン類を半角に正規化する（例: １５０－０００１ → 150-0001）。
	 * 桁区切りのハイフンは残す（表示・保存形式の判断は WooCommerce に任せる）。
	 *
	 * @param string $postcode 入力値。
	 * @return string
	 */
	public static function normalize_postcode( $postcode ) {
		$postcode = mb_convert_kana( (string) $postcode, 'a', 'UTF-8' );
		$postcode = str_replace( array( 'ー', '‐', '−', '―' ), '-', $postcode );
		return trim( $postcode );
	}

	/**
	 * @param string $zip7 郵便番号（全角/ハイフン込みでも可・内部で正規化）。
	 * @return array<int, array{pref:string, pref_code:string, city:string, town:string}>
	 */
	public static function resolve( $zip7 ) {
		$zip7 = self::normalize_zip( $zip7 );

		if ( 7 !== strlen( $zip7 ) ) {
			return array();
		}

		// 見つかった結果はtransientでキャッシュし、同一zipへの繰り返し問い合わせで
		// DB照会や外部通信（zipcloud）が毎回起きないようにする（公開エンドポイントの負荷対策）。
		$cache_key = 'okuricart_pc_' . $zip7;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$candidates = self::lookup_local( $zip7 );

		// 外部サービス（zipcloud）への問い合わせは設定で無効化でき、かつIP単位のレート制限内のときのみ行う
		// （郵便番号が外部へ送信されるため／無認証の公開エンドポイントの踏み台化を防ぐため）。
		if ( empty( $candidates )
			&& \Okuricart\Admin\Settings::zipcloud_fallback_enabled()
			&& self::zipcloud_rate_ok()
		) {
			$candidates = self::lookup_zipcloud( $zip7 );
		}

		// 見つかったものだけキャッシュする。未ヒットをキャッシュすると、存在しない郵便番号を
		// 大量に叩かれたとき wp_options にゴミtransientが無数に作られるため保存しない。
		if ( ! empty( $candidates ) ) {
			set_transient( $cache_key, $candidates, self::CACHE_TTL );
		}

		return $candidates;
	}

	/**
	 * zipcloud 呼び出しがレート制限内か判定し、範囲内なら回数を1つ進める。
	 * サイト全体の上限とIP単位の上限の両方を満たす場合のみ true。
	 *
	 * @return bool 呼び出してよければ true。
	 */
	private static function zipcloud_rate_ok() {
		// サイト全体の上限（IP判定が効かないCDN配下でも踏み台化を防ぐ最後の砦）。
		if ( ! self::rate_bump( 'okuricart_pc_rl_all', self::ZIPCLOUD_GLOBAL_MAX_PER_WINDOW ) ) {
			return false;
		}

		return self::rate_bump( 'okuricart_pc_rl_' . md5( self::client_ip() ), self::ZIPCLOUD_MAX_PER_WINDOW );
	}

	/**
	 * transient のカウンタを1つ進める。上限未満なら true。
	 *
	 * @param string $key transientキー。
	 * @param int    $max 上限。
	 * @return bool 上限未満なら true。
	 */
	private static function rate_bump( $key, $max ) {
		$count = get_transient( $key );

		if ( false === $count ) {
			set_transient( $key, 1, self::ZIPCLOUD_WINDOW_SECONDS );
			return true;
		}

		if ( (int) $count >= $max ) {
			return false;
		}

		set_transient( $key, (int) $count + 1, self::ZIPCLOUD_WINDOW_SECONDS );
		return true;
	}

	/**
	 * レート制限に使うクライアントIP。既定は REMOTE_ADDR のみを信頼する。
	 * CDN/プロキシ配下で本来のクライアントIPを使いたい場合は、設定「CDN／リバースプロキシ配下で
	 * 運用している」（Settings::behind_proxy）をONにする。コードからは `okuricart_trust_proxy_headers`
	 * フィルタでも上書きできる（プロキシヘッダは偽装できるため、信頼できる構成でのみ有効化すること）。
	 *
	 * @return string
	 */
	private static function client_ip() {
		if ( apply_filters( 'okuricart_trust_proxy_headers', \Okuricart\Admin\Settings::behind_proxy() ) ) {
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
				return sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
			}
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$forwarded = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
				$parts     = explode( ',', $forwarded );
				return trim( $parts[0] );
			}
		}

		return isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: 'unknown';
	}

	/**
	 * 郵便番号→住所は同一zip7への問い合わせが多数のリクエストで繰り返されるため、
	 * オブジェクトキャッシュを挟む（jpcart_postal_codeは日本郵便データの月次更新以外
	 * 変化しないため、キャッシュの無効化タイミングを気にする必要がない）。
	 */
	private static function lookup_local( $zip7 ) {
		$cache_key = 'okuricart_postal_code_' . $zip7;
		$cached    = wp_cache_get( $cache_key, 'okuricart' );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;

		// jpcart_postal_code は自社スキーマの独自テーブルでありWP core APIが存在しないため、
		// 直接クエリが必須（CRUD APIの対象はWC注文データのみ）。$table はプレフィックス連結の
		// 内部生成文字列でユーザー入力を含まない。
		$table = $wpdb->prefix . 'jpcart_postal_code';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare( "SELECT pref, city, town FROM {$table} WHERE zip7 = %s", $zip7 ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$candidates = empty( $rows ) ? array() : array_map(
			function ( $row ) {
				return array(
					'pref'      => $row['pref'],
					'pref_code' => self::state_code_for_pref( $row['pref'] ),
					'city'      => $row['city'],
					'town'      => $row['town'],
				);
			},
			$rows
		);

		wp_cache_set( $cache_key, $candidates, 'okuricart', HOUR_IN_SECONDS );

		return $candidates;
	}

	private static function lookup_zipcloud( $zip7 ) {
		$response = wp_remote_get(
			add_query_arg( 'zipcode', $zip7, 'https://zipcloud.ibsnet.co.jp/api/search' ),
			array( 'timeout' => 5 )
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['results'] ) || ! is_array( $body['results'] ) ) {
			return array();
		}

		return array_map(
			function ( $result ) {
				// zipcloud のレスポンス仕様変更やエラー形に備え、各キーの欠落を許容する（PHP警告を出さない）。
				$pref = isset( $result['address1'] ) ? (string) $result['address1'] : '';
				return array(
					'pref'      => $pref,
					'pref_code' => self::state_code_for_pref( $pref ),
					'city'      => isset( $result['address2'] ) ? (string) $result['address2'] : '',
					'town'      => isset( $result['address3'] ) ? (string) $result['address3'] : '',
				);
			},
			$body['results']
		);
	}
}
