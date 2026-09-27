/**
 * Analytics > 注文 の表にフリガナ列（ご注文者/お届け先）を「既定で非表示」の列として追加する。
 *
 * 件数が1ページに収まる場合、WooCommerce はCSVをブラウザ側で表の全列（非表示列を含む）から
 * 生成するため、ここで列を足さないとCSVにフリガナが出ない。表の見た目は変えない（既定非表示）。
 * 値はPHP側で REST 応答（woocommerce_rest_prepare_report_orders）に追加している。
 */
( function () {
	'use strict';

	var CONFIG = window.okuricartAnalyticsKana || {};
	var COLUMNS = CONFIG.columns || {};

	if ( ! window.wp || ! window.wp.hooks ) {
		return;
	}

	window.wp.hooks.addFilter( 'woocommerce_admin_report_table', 'okuricart/kana-columns', function ( table ) {
		if ( ! table || 'orders' !== table.endpoint || ! table.items || ! Array.isArray( table.items.data ) ) {
			return table;
		}

		var keys = Object.keys( COLUMNS );
		var headers = ( table.headers || [] ).concat(
			keys.map( function ( key ) {
				return {
					label: COLUMNS[ key ],
					key: key,
					hiddenByDefault: true,
					isSortable: false,
				};
			} )
		);

		var rows = ( table.rows || [] ).map( function ( row, index ) {
			var item = table.items.data[ index ] || {};
			return row.concat(
				keys.map( function ( key ) {
					var value = item[ key ] ? String( item[ key ] ) : '';
					return {
						display: value,
						value: value,
					};
				} )
			);
		} );

		return Object.assign( {}, table, {
			headers: headers,
			rows: rows,
		} );
	} );
} )();
