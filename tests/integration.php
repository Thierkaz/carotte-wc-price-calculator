<?php
/**
 * Run ONLY in local Docker:
 * CAROTTE_INTEGRATION_TEST=1 wp eval-file wp-content/plugins/carotte-wc-price-calculator/tests/integration.php
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'CAROTTE_INTEGRATION_TEST' )
	|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'Integration tests are restricted to explicitly enabled localhost WP-CLI runs.' );
}
if ( ! defined( 'DOING_AJAX' ) ) {
	define( 'DOING_AJAX', true );
}

class CarotteIntegrationDie extends Error {}
function carotte_test_equal( $expected, $actual, string $message ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}
function carotte_test_ajax( string $action, array $data, string $nonce ): string {
	$_POST    = array_merge( $data, array( 'action' => 'woocommerce_' . $action, 'security' => wp_create_nonce( $nonce ) ) );
	$_REQUEST = $_POST;
	$die = static function () {
		return static function () { throw new CarotteIntegrationDie(); };
	};
	add_filter( 'wp_die_ajax_handler', $die );
	ob_start();
	try {
		do_action( 'wp_ajax_woocommerce_' . $action );
	} catch ( CarotteIntegrationDie $e ) {
		// WooCommerce terminates AJAX responses with wp_die().
	} finally {
		$output = ob_get_clean();
		remove_filter( 'wp_die_ajax_handler', $die );
	}
	return $output;
}
function carotte_test_attribute( string $name, array $options, int $id = 0 ): WC_Product_Attribute {
	$attribute = new WC_Product_Attribute();
	$attribute->set_id( $id );
	$attribute->set_name( $name );
	$attribute->set_options( $options );
	$attribute->set_variation( true );
	$attribute->set_visible( true );
	return $attribute;
}

$original_user = get_current_user_id();
$original_post = $_POST;
$original_request = $_REQUEST;
$original_errors = WC_Admin_Meta_Boxes::$meta_box_errors;
$original_error_store = get_option( WC_Admin_Meta_Boxes::ERROR_STORE );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) {
	throw new RuntimeException( 'No local administrator available.' );
}
wp_set_current_user( $admins[0] );
$product_ids = array();
$attribute_id = 0;
$taxonomy = '';
$term_ids = array();
try {
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Carotte integration test — temporary' );
	$parent->set_status( 'draft' );
	$parent->set_attributes( array(
		carotte_test_attribute( 'Poids', array( '250g', '500g', '1,2kg' ) ),
		carotte_test_attribute( 'Couleur', array( 'Rouge', 'Bleu', 'Vert', 'Jaune' ) ),
	) );
	$parent->update_meta_data( '_carotte_price_per_unit', '10 €/kg' );
	$id = $parent->save();
	$product_ids[] = $id;
	$response = carotte_test_ajax( 'link_all_variations', array( 'post_id' => (string) $id, 'carotte_price_per_unit' => '12 €/kg' ), 'link-variations' );
	carotte_test_equal( '12', trim( $response ), 'native AJAX generation creates twelve combinations' );
	$children = wc_get_product( $id )->get_children();
	carotte_test_equal( 12, count( $children ), 'more than one page of variations persisted' );
	$expected = array( '250g' => 3.0, '500g' => 6.0, '1,2kg' => 14.4 );
	foreach ( $children as $child_id ) {
		$child = wc_get_product( $child_id );
		carotte_test_equal( $expected[ $child->get_attributes()['poids'] ], (float) $child->get_regular_price(), 'generated price uses unsaved AJAX tariff' );
	}
	carotte_test_equal( '10 €/kg', wc_get_product( $id )->get_meta( '_carotte_price_per_unit' ), 'AJAX does not silently save parent tariff' );

	// Clear the generation context, exactly as a new request would.
	$_POST = array( 'action' => 'unrelated' );
	foreach ( $GLOBALS['wp_filter']['woocommerce_admin_process_product_object']->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \Carotte\PriceCalculator\Plugin ) {
				$plugin = $callback['function'][0];
			}
		}
	}
	$plugin->begin_ajax();

	// Reprice all children using the classic product save, not only posted rows.
	$_POST = array(
		'product-type' => 'variable', '_carotte_price_per_unit' => '20 €/kg',
		'attribute_names' => array( 'Poids', 'Couleur' ),
		'attribute_values' => array( '250g | 500g | 1,2kg', 'Rouge | Bleu | Vert | Jaune' ),
		'attribute_variation' => array( 1, 1 ), 'attribute_visibility' => array( 1, 1 ),
		'attribute_is_taxonomy' => array( 0, 0 ), 'attribute_position' => array( 0, 1 ),
	);
	WC_Meta_Box_Product_Data::save( $id, get_post( $id ) );
	foreach ( $children as $child_id ) {
		$child = wc_get_product( $child_id );
		carotte_test_equal( $expected[ $child->get_attributes()['poids'] ] * 20 / 12, (float) $child->get_regular_price(), 'parent save reprices every variation' );
	}
	$parent = wc_get_product( $id );
	carotte_test_equal( 5.0, (float) $parent->get_variation_regular_price( 'min' ), 'parent minimum synchronized' );
	carotte_test_equal( 24.0, (float) $parent->get_variation_regular_price( 'max' ), 'parent maximum synchronized' );

	$child_id = $children[0];
	$child = wc_get_product( $child_id );
	$attributes = $child->get_attributes();
	$data = array(
		'product_id' => (string) $id, 'carotte_price_per_unit' => '8 €/kg',
		'variable_post_id' => array( 0 => $child_id ), 'variable_regular_price' => array( 0 => '999' ),
		'variable_sale_price' => array( 0 => '1' ), 'variable_enabled' => array( 0 => 'on' ),
		'attribute_poids' => array( 0 => $attributes['poids'] ), 'attribute_couleur' => array( 0 => $attributes['couleur'] ),
		'variable_sale_price_dates_from' => array( 0 => '' ), 'variable_sale_price_dates_to' => array( 0 => '' ),
	);
	carotte_test_ajax( 'save_variations', $data, 'save-variations' );
	$child = wc_get_product( $child_id );
	carotte_test_equal( $expected[ $attributes['poids'] ] * 8 / 12, (float) $child->get_regular_price(), 'native variation AJAX ignores stale manual regular price' );
	carotte_test_equal( '1', $child->get_sale_price(), 'promotion preserved' );
	carotte_test_equal( '1', $child->get_price(), 'active promotion handled by WooCommerce' );
	$data['variable_sale_price_dates_from'][0] = gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS );
	$data['variable_sale_price_dates_to'][0] = gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS );
	carotte_test_ajax( 'save_variations', $data, 'save-variations' );
	$child = wc_get_product( $child_id );
	carotte_test_equal( (float) $child->get_regular_price(), (float) $child->get_price(), 'future sale does not override active regular price' );
	$data['variable_sale_price_dates_from'][0] = gmdate( 'Y-m-d', time() - 14 * DAY_IN_SECONDS );
	$data['variable_sale_price_dates_to'][0] = gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS );
	carotte_test_ajax( 'save_variations', $data, 'save-variations' );
	$child = wc_get_product( $child_id );
	carotte_test_equal( (float) $child->get_regular_price(), (float) $child->get_price(), 'expired sale follows native WooCommerce regular price' );
	$data['variable_sale_price_dates_from'][0] = '';
	$data['variable_sale_price_dates_to'][0] = '';
	$data['carotte_price_per_unit'] = '';
	$data['variable_regular_price'][0] = '99';
	carotte_test_ajax( 'save_variations', $data, 'save-variations' );
	carotte_test_equal( '99', wc_get_product( $child_id )->get_regular_price(), 'empty current tariff preserves submitted price' );
	$data['carotte_price_per_unit'] = '12';
	$data['attribute_poids'][0] = '';
	carotte_test_ajax( 'save_variations', $data, 'save-variations' );
	carotte_test_equal( '99', wc_get_product( $child_id )->get_regular_price(), 'any weight preserves submitted price' );

	// Global taxonomy with a decimal slug: use the term name, never parse "1-5-kg".
	$attribute_id = wc_create_attribute( array( 'name' => 'Carotte test format', 'slug' => 'carotte-test-' . wp_rand( 10000, 99999 ), 'type' => 'select' ) );
	if ( is_wp_error( $attribute_id ) ) {
		throw new RuntimeException( $attribute_id->get_error_message() );
	}
	$taxonomy = wc_attribute_taxonomy_name_by_id( $attribute_id );
	register_taxonomy( $taxonomy, array( 'product' ) );
	foreach ( array( '250 g', '1,5 kg' ) as $label ) {
		$term = wp_insert_term( $label, $taxonomy );
		if ( is_wp_error( $term ) ) {
			throw new RuntimeException( $term->get_error_message() );
		}
		$term_ids[] = $term['term_id'];
	}
	$global = new WC_Product_Variable();
	$global->set_name( 'Carotte global attribute test — temporary' );
	$global->set_status( 'draft' );
	$global->set_attributes( array( carotte_test_attribute( $taxonomy, $term_ids, $attribute_id ) ) );
	$global->update_meta_data( '_carotte_price_per_unit', '12 €/kg' );
	$global_id = $global->save();
	$product_ids[] = $global_id;
	carotte_test_ajax( 'link_all_variations', array( 'post_id' => (string) $global_id ), 'link-variations' );
	$prices = array();
	foreach ( wc_get_product( $global_id )->get_children() as $variation_id ) {
		$prices[] = (float) wc_get_product( $variation_id )->get_regular_price();
	}
	sort( $prices );
	carotte_test_equal( array( 3.0, 18.0 ), $prices, 'global decimal labels priced correctly' );
	$global_child_id = wc_get_product( $global_id )->get_children()[0];
	ob_start();
	do_action( 'woocommerce_variation_options_pricing', 0, array(), get_post( $global_child_id ) );
	$markup = ob_get_clean();
	carotte_test_equal( true, str_contains( $markup, 'data-carotte-weight-attributes=' ), 'AJAX rows include weight metadata' );
	carotte_test_equal( true, str_contains( $markup, '1,5 kg' ), 'row metadata contains original decimal label' );
	// Also cover the newer "create attributes and variations" editor flow.
	$empty = new WC_Product_Simple();
	$empty->set_name( 'Carotte new attributes test — temporary' );
	$empty->set_status( 'draft' );
	$empty_id = $empty->save();
	$product_ids[] = $empty_id;
	$new_attributes = array(
		'attribute_names' => array( 'Poids' ), 'attribute_values' => array( '250g | 500g' ),
		'attribute_variation' => array( 1 ), 'attribute_visibility' => array( 1 ),
		'attribute_is_taxonomy' => array( 0 ), 'attribute_position' => array( 0 ),
	);
	$response = carotte_test_ajax( 'add_attributes_and_variations', array(
		'post_id' => (string) $empty_id, 'product_type' => 'variable',
		'carotte_price_per_unit' => '16 €/kg', 'data' => http_build_query( $new_attributes ),
	), 'add-attributes-and-variations' );
	carotte_test_equal( true, json_decode( $response, true )['success'] ?? false, 'new attributes AJAX succeeds' );
	$prices = array();
	foreach ( wc_get_product( $empty_id )->get_children() as $variation_id ) {
		$prices[] = (float) wc_get_product( $variation_id )->get_regular_price();
	}
	sort( $prices );
	carotte_test_equal( array( 4.0, 8.0 ), $prices, 'new attribute generation uses unsaved parent tariff' );
	$plugin->sync();
	print "OK: both native generation flows, twelve combinations/pagination, parent save/min/max, variation AJAX, active/future/expired promotions, invalid/any weights, global taxonomy and row metadata.\n";
} finally {
	// Only delete records created by this test; never touch existing products.
	foreach ( array_reverse( $product_ids ) as $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$product->delete( true );
		}
	}
	foreach ( $term_ids as $term_id ) {
		wp_delete_term( $term_id, $taxonomy );
	}
	if ( $attribute_id && ! is_wp_error( $attribute_id ) ) {
		wc_delete_attribute( $attribute_id );
		unregister_taxonomy( $taxonomy );
	}
	wp_set_current_user( $original_user );
	WC_Admin_Meta_Boxes::$meta_box_errors = $original_errors;
	if ( false === $original_error_store ) {
		delete_option( WC_Admin_Meta_Boxes::ERROR_STORE );
	} else {
		update_option( WC_Admin_Meta_Boxes::ERROR_STORE, $original_error_store );
	}
	$_POST = $original_post;
	$_REQUEST = $original_request;
	print "Temporary integration fixtures cleaned up.\n";
}
