<?php
namespace Okuricart\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * jpcart_postal_code への取り込み。
 *
 * 2系統の取り込み元を持つ：
 * - import_from_csv(): 自前フォーマット（zip7,pref,city,town・ヘッダ付き）。
 *   開発環境の初期シード（data/postal-code-sample.csv）用。
 * - import_from_utf_all_csv(): 日本郵便が配布する全国データ「utf_ken_all.csv」
 *   （UTF-8版 KEN_ALL、15列・ヘッダなし）を直接取り込む本番経路。実ファイルは
 *   個人情報を含まないが容量が大きい（約18MB・12万行）ため本リポジトリにはコミットせず
 *   `data/private/`（.gitignore対象）に置いて `wp okuricart postal-code import` で取り込む。
 *   月次更新ジョブ（差分ファイルの自動反映）は別タスク。
 */
class Postal_Code_Importer {

	/**
	 * KEN_ALL の町域名に現れるプレースホルダ。実際の町域名ではないため空文字として扱う。
	 */
	const NO_TOWN_PLACEHOLDER = '以下に掲載がない場合';

	/**
	 * 日本郵便が配布する全国郵便番号データ（UTF-8版・utf_ken_all.zip）。
	 * ダウンロード先はフィルタ `okuricart_postal_utf_zip_url` で差し替え可能。
	 */
	const JAPANPOST_UTF_ZIP_URL = 'https://www.post.japanpost.jp/zipcode/dl/utf/zip/utf_ken_all.zip';

	/**
	 * WP-CLI コマンド `wp okuricart postal-code import <file>` を登録する。
	 * `cli_init` は WP-CLI 実行時にしか発火しないため、通常のWebリクエストでは無害。
	 */
	public static function register_wp_cli_command() {
		\WP_CLI::add_command( 'okuricart postal-code import', array( __CLASS__, 'cli_import' ) );
	}

	/**
	 * 日本郵便の郵便番号マスタ（utf_ken_all.csv）を取り込む。
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : utf_ken_all.csv のパス（https://www.post.japanpost.jp/zipcode/download.html
	 *   の「utf_ken_all.zip」を解凍したもの）。
	 *
	 * [--no-truncate]
	 * : 既存データを消さずに追記する（既定は全件洗い替え）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp okuricart postal-code import data/private/utf_ken_all.csv
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public static function cli_import( $args, $assoc_args ) {
		$file     = isset( $args[0] ) ? $args[0] : '';
		$truncate = empty( $assoc_args['no-truncate'] );

		if ( '' === $file || ! is_readable( $file ) ) {
			\WP_CLI::error( "ファイルが読み込めません: {$file}" );
			return;
		}

		$count = self::import_from_utf_all_csv( $file, $truncate );

		if ( false === $count ) {
			\WP_CLI::error( 'インポートに失敗しました。' );
			return;
		}

		\WP_CLI::success( "{$count} 件を取り込みました。" );
	}

	/**
	 * @param string $csv_path utf_ken_all.csv（日本郵便配布・UTF-8・ヘッダなし・15列）のパス。
	 * @param bool   $truncate true の場合、取り込み前に既存データを全削除する（既定）。
	 * @return int|false 取り込んだ行数。ファイルが読めない場合は false。
	 */
	public static function import_from_utf_all_csv( $csv_path, $truncate = true, $target_table = '' ) {
		if ( ! is_readable( $csv_path ) ) {
			return false;
		}

		global $wpdb;
		// $target_table は内部生成のテーブル名（本番 or 一時テーブル）のみを渡す。
		$table = '' !== $target_table ? $target_table : $wpdb->prefix . 'jpcart_postal_code';

		$handle = fopen( $csv_path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return false;
		}

		if ( $truncate ) {
			// jpcart_postal_code は自社スキーマの独自テーブル。全件洗い替えの管理者/CLI操作のため
			// 直接クエリが必須でキャッシュ対象でもない。
			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}

		$imported = 0;
		$batch    = array();
		$flush    = function () use ( &$batch, &$imported, $wpdb, $table ) {
			if ( empty( $batch ) ) {
				return;
			}

			$placeholders = array_fill( 0, count( $batch ), '(%s, %s, %s, %s)' );
			$values       = array();
			foreach ( $batch as $row ) {
				array_push( $values, $row['zip7'], $row['pref'], $row['city'], $row['town'] );
			}

			$sql = "INSERT INTO {$table} (zip7, pref, city, town) VALUES " . implode( ', ', $placeholders );
			// 一括バッチINSERT（500件単位）。テーブル名・プレースホルダ数は内部生成の固定文字列で、
			// 値は $wpdb->prepare() 経由。CLIからの全件取り込みのみで使うため直接クエリが必須。
			$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

			$imported += count( $batch );
			$batch     = array();
		};

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$seen    = array();
		$pending = null;
		$emit    = function ( $row ) use ( &$batch, &$seen, $flush ) {
			$row['town'] = self::normalize_town( $row['town'] );

			// 注記除去で同一郵便番号内に同名町域が生じる（例: 幾寅（岐阜）/幾寅（久住）→幾寅）ため重複排除。
			$key = $row['zip7'] . "\t" . $row['pref'] . "\t" . $row['city'] . "\t" . $row['town'];
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;

			$batch[] = $row;
			if ( count( $batch ) >= 500 ) {
				$flush();
			}
		};

		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			// KEN_ALL列: 0全国地方公共団体コード,1旧郵便番号,2郵便番号(7桁),3-5カナ,
			// 6都道府県名,7市区町村名,8町域名,9-14各種フラグ。
			if ( count( $line ) < 9 ) {
				continue;
			}

			$zip7 = preg_replace( '/[^0-9]/', '', (string) $line[2] );
			if ( 7 !== strlen( $zip7 ) ) {
				continue;
			}

			$town = trim( (string) $line[8] );

			// 旧形式KEN_ALLは長い町域名を同一郵便番号の連続行に分割する（括弧が閉じるまで続く）。
			// 括弧が開いたままの行があれば、後続行の町域を連結して1行に戻す。
			if ( null !== $pending && $pending['zip7'] === $zip7 && self::has_unclosed_paren( $pending['town'] ) ) {
				$pending['town'] .= $town;
				continue;
			}

			if ( null !== $pending ) {
				$emit( $pending );
			}

			$pending = array(
				'zip7' => $zip7,
				'pref' => trim( (string) $line[6] ),
				'city' => trim( (string) $line[7] ),
				'town' => $town,
			);
		}
		if ( null !== $pending ) {
			$emit( $pending );
		}
		$flush();

		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $imported;
	}

	/**
	 * 日本郵便の全国郵便番号データ（utf_ken_all.zip）をダウンロード・展開して取り込む。
	 * ダウンロード〜取り込み中も既存データで補完が続くよう、一時テーブルに入れてから
	 * RENAME で本番テーブルと入れ替える（補完が一瞬でも全滅しないようにする）。
	 * 管理画面のインポートボタン／月次ジョブから非同期に呼ばれる想定（重い処理）。
	 *
	 * @return int|\WP_Error 取り込み件数、または失敗時 WP_Error。
	 */
	public static function import_from_japanpost() {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$url     = apply_filters( 'okuricart_postal_utf_zip_url', self::JAPANPOST_UTF_ZIP_URL );
		$tmp_zip = download_url( $url, 300 );
		if ( is_wp_error( $tmp_zip ) ) {
			return $tmp_zip;
		}

		$unzip_dir = trailingslashit( get_temp_dir() ) . 'okuricart-postal-' . wp_generate_password( 12, false );
		$result    = self::extract_and_swap( $tmp_zip, $unzip_dir );

		wp_delete_file( $tmp_zip );
		WP_Filesystem();
		global $wp_filesystem;
		if ( $wp_filesystem && is_dir( $unzip_dir ) ) {
			$wp_filesystem->delete( $unzip_dir, true );
		}

		return $result;
	}

	/**
	 * ダウンロード済み ZIP を展開し、中の CSV を一時テーブル経由で取り込む。
	 *
	 * @param string $zip_path  ダウンロード済み ZIP のパス。
	 * @param string $unzip_dir 展開先ディレクトリ。
	 * @return int|\WP_Error
	 */
	private static function extract_and_swap( $zip_path, $unzip_dir ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();

		$unzipped = unzip_file( $zip_path, $unzip_dir );
		if ( is_wp_error( $unzipped ) ) {
			return $unzipped;
		}

		$csv = '';
		foreach ( (array) glob( trailingslashit( $unzip_dir ) . '*' ) as $file ) {
			if ( is_string( $file ) && preg_match( '/\.csv$/i', $file ) ) {
				$csv = $file;
				break;
			}
		}
		if ( '' === $csv ) {
			return new \WP_Error( 'okuricart_no_csv', __( 'No CSV file was found in the downloaded ZIP.', 'okuricart' ) );
		}

		return self::import_into_live_table_via_swap( $csv );
	}

	/**
	 * 一時テーブルへ取り込み → RENAME で本番テーブルと無停止で入れ替える。
	 *
	 * @param string $csv_path utf_ken_all.csv のパス。
	 * @return int|\WP_Error 取り込み件数、または失敗時 WP_Error。
	 */
	private static function import_into_live_table_via_swap( $csv_path ) {
		global $wpdb;

		$live = $wpdb->prefix . 'jpcart_postal_code';
		$new  = $live . '_new';
		$old  = $live . '_old';

		// 取り込み用の一時テーブルを本番と同じスキーマで作り直す。以下いずれも自社スキーマの
		// 独自テーブルに対する管理者操作のため直接クエリが必須（CRUD API 対象外・キャッシュ無し）。
		$wpdb->query( "DROP TABLE IF EXISTS `{$new}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$created = $wpdb->query( "CREATE TABLE `{$new}` LIKE `{$live}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $created ) {
			return new \WP_Error( 'okuricart_create_temp_failed', __( 'Failed to create the temporary table.', 'okuricart' ) );
		}

		$count = self::import_from_utf_all_csv( $csv_path, true, $new );
		if ( false === $count || $count <= 0 ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$new}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return new \WP_Error( 'okuricart_import_failed', __( 'Failed to import the CSV.', 'okuricart' ) );
		}

		// 1文の RENAME で原子的に入れ替える（補完が途切れない）。失敗時は新テーブルを破棄。
		$wpdb->query( "DROP TABLE IF EXISTS `{$old}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$swapped = $wpdb->query( "RENAME TABLE `{$live}` TO `{$old}`, `{$new}` TO `{$live}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $swapped ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$new}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return new \WP_Error( 'okuricart_swap_failed', __( 'Failed to swap the tables.', 'okuricart' ) );
		}
		$wpdb->query( "DROP TABLE IF EXISTS `{$old}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return (int) $count;
	}

	/**
	 * 取り込み済み件数（本番テーブルの行数）。
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		$table = $wpdb->prefix . 'jpcart_postal_code';
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * KEN_ALL の町域名を住所入力用に正規化する。
	 *
	 * - 「以下に掲載がない場合」「○○の次に番地がくる場合」「○○村一円」は町域ではないため空文字にする。
	 * - 括弧書きの注記（例: 丸の内（次のビルを除く）、大通西（１〜１９丁目））を除去する。
	 *   閉じ括弧のない注記（分割行の連結に失敗した場合）は開き括弧以降を除去する。
	 *
	 * @param string $town KEN_ALL の町域名。
	 * @return string 正規化後の町域名。
	 */
	public static function normalize_town( $town ) {
		$town = trim( (string) $town );

		$is_placeholder = self::NO_TOWN_PLACEHOLDER === $town
			|| false !== strpos( $town, 'の次に番地がくる場合' )
			|| ( '一円' !== $town && '一円' === substr( $town, -strlen( '一円' ) ) );
		if ( $is_placeholder ) {
			return '';
		}

		$town = preg_replace( '/（[^（）]*）/u', '', $town );
		$town = preg_replace( '/（.*$/u', '', $town );

		return trim( (string) $town );
	}

	/**
	 * @param string $town 町域名。
	 * @return bool 全角の開き括弧が閉じ括弧より多い場合 true。
	 */
	private static function has_unclosed_paren( $town ) {
		return substr_count( $town, '（' ) > substr_count( $town, '）' );
	}

	/**
	 * @param string $csv_path zip7,pref,city,town のヘッダ付きCSV。
	 * @return int 取り込んだ行数。
	 */
	public static function import_from_csv( $csv_path ) {
		if ( ! is_readable( $csv_path ) ) {
			return 0;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'jpcart_postal_code';

		$handle = fopen( $csv_path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return 0;
		}

		$header    = fgetcsv( $handle, 0, ',', '"', '\\' );
		$col_index = is_array( $header ) ? array_flip( $header ) : array();
		$required  = array( 'zip7', 'pref', 'city', 'town' );

		foreach ( $required as $col ) {
			if ( ! isset( $col_index[ $col ] ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return 0;
			}
		}

		$imported = 0;

		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$zip7 = preg_replace( '/[^0-9]/', '', (string) $line[ $col_index['zip7'] ] );

			if ( 7 !== strlen( $zip7 ) ) {
				continue;
			}

			// 開発用サンプルデータの初期シード投入のみで使用する経路。
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$table,
				array(
					'zip7' => $zip7,
					'pref' => $line[ $col_index['pref'] ],
					'city' => $line[ $col_index['city'] ],
					'town' => $line[ $col_index['town'] ],
				),
				array( '%s', '%s', '%s', '%s' )
			);

			++$imported;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $imported;
	}

	public static function is_empty() {
		global $wpdb;
		$table = $wpdb->prefix . 'jpcart_postal_code';

		return ! (bool) $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
