<?php
/**
 * Standalone tests. Run with PHP 8.1+, without loading WordPress.
 */
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../includes/class-calculator.php';
require_once __DIR__ . '/../includes/class-variation-weights.php';
require_once __DIR__ . '/../includes/class-plugin.php';

function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wc_get_price_decimals() { return 2; }
function __( $text, $domain ) { return $text; }
function sanitize_title( $value ) { return strtolower( str_replace( ' ', '-', $value ) ); }
function wc_attribute_label( $name, $parent = null ) { return 'pa_format' === $name ? 'Format' : $name; }
function wp_doing_ajax() { return false; }
function wc_get_product( $id ) { return $GLOBALS['products'][ $id ] ?? false; }
function absint( $value ) { return abs( (int) $value ); }
function current_user_can( ...$args ) { return $GLOBALS['can_edit'] ?? true; }
function check_ajax_referer( ...$args ) { return $GLOBALS['valid_nonce'] ?? true; }
function wc_delete_product_transients( $id ) {}

class WC_Product {
	public string $regular = '99.00';
	public string $sale = '2.00';
	public array $meta = array();
	public array $attributes = array();
	public array $children = array();
	public int $id = 1;
	public function __construct( private string $type = 'simple' ) {}
	public function is_type( $type ) { return $type === $this->type; }
	public function set_regular_price( $value ) { $this->regular = $value; }
	public function get_id() { return $this->id; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_attributes() { return $this->attributes; }
	public function get_children() { return $this->children; }
	public function save() {}
}
class WC_Product_Variation extends WC_Product {
	public function __construct( public int $parent_id = 1 ) { parent::__construct( 'variation' ); }
	public function get_parent_id() { return $this->parent_id; }
}
class WC_Product_Variable extends WC_Product {
	public static function sync( $id ) {}
}
class TestAttribute {
	public function __construct( private string $name, private array $options, private bool $taxonomy = false ) {}
	public function get_name() { return $this->name; }
	public function get_options() { return $this->options; }
	public function get_terms() { return $this->options; }
	public function get_variation() { return true; }
	public function is_taxonomy() { return $this->taxonomy; }
}
class WC_Admin_Meta_Boxes {
	public static array $errors = array();
	public static function add_error( $message ) { self::$errors[] = $message; }
}
function same( $expected, $actual, $label ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $label . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

$cases = json_decode( file_get_contents( __DIR__ . '/cases.json' ), true, 512, JSON_THROW_ON_ERROR );
foreach ( $cases as [ $price, $weight, $decimals, $expected ] ) {
	same( $expected, \Carotte\PriceCalculator\Calculator::calculate( $price, $weight, $decimals ), $price . ' x ' . $weight );
}

$plugin = new \Carotte\PriceCalculator\Plugin( __FILE__ );
$_POST = array( '_carotte_price_per_unit' => '12,50 €/kg', '_carotte_unit' => '250gr' );
$product = new WC_Product();
$plugin->save( $product );
same( '3.13', $product->regular, 'server-side calculation' );
same( '2.00', $product->sale, 'sale untouched' );

foreach ( array( 'variable', 'variation', 'grouped', 'external' ) as $type ) {
	$product = new WC_Product( $type );
	$plugin->save( $product );
	same( '99.00', $product->regular, $type . ' untouched' );
}
foreach ( array(
	array(),
	array( '_carotte_unit' => '1 kg' ),
	array( '_carotte_price_per_unit' => array( '10' ), '_carotte_unit' => '1 kg' ),
	array( '_carotte_price_per_unit' => '10', '_carotte_unit' => array( '1 kg' ) ),
	array( '_carotte_price_per_unit' => '10', '_carotte_unit' => 'panier' ),
	array( '_carotte_price_per_unit' => '', '_carotte_unit' => '' ),
) as $post ) {
	$_POST = $post;
	$product = new WC_Product();
	$plugin->save( $product );
	same( '99.00', $product->regular, 'invalid or missing input preserved' );
}
same( 1, count( WC_Admin_Meta_Boxes::$errors ), 'only nonempty invalid input reports error' );
print "OK: " . count( $cases ) . " calculation cases and product save tests.\n";

$cases = json_decode( file_get_contents( __DIR__ . '/variation-cases.json' ), true, 512, JSON_THROW_ON_ERROR );
foreach ( $cases as [ $attributes, $definitions, $expected ] ) {
	same( $expected, \Carotte\PriceCalculator\VariationWeights::resolve( $attributes, $definitions ), 'variation weight resolution' );
}
$parent = new WC_Product( 'variable' );
$parent->attributes = array( new TestAttribute( 'Poids', array( '250g', '1,2kg' ) ) );
$GLOBALS['products'][1] = $parent;
$variation = new WC_Product_Variation();
$variation->id = 2;
$variation->attributes = array( 'poids' => '250g' );
$GLOBALS['products'][2] = $variation;
$parent->children = array( 2 );
$_POST = array( '_carotte_price_per_unit' => '12 €/kg' );
$plugin->save( $parent );
$plugin->save_parent_variations( 1 );
same( '3.00', $variation->regular, 'parent update recalculates children' );
same( '2.00', $variation->sale, 'variation sale unchanged' );

$parent->attributes = array( new TestAttribute( 'pa_format', array( (object) array( 'slug' => '1-5-kg', 'name' => '1,5 kg' ) ), true ) );
$variation->attributes = array( 'pa_format' => '1-5-kg' );
$plugin->save_variation( $variation );
same( '18.00', $variation->regular, 'global term label, not decimal slug' );

$_POST = array( 'action' => 'woocommerce_link_all_variations', 'post_id' => '1', 'carotte_price_per_unit' => '20 €/kg' );
$plugin->begin_ajax();
$plugin->before_ajax_variation_save( $variation );
same( '30.00', $variation->regular, 'unsaved AJAX tariff' );
same( '12 €/kg', $parent->get_meta( '_carotte_price_per_unit' ), 'AJAX tariff does not silently persist parent' );
$_POST['carotte_price_per_unit'] = '';
$plugin->begin_ajax();
$plugin->before_ajax_variation_save( $variation );
same( '30.00', $variation->regular, 'empty AJAX tariff does not use old parent price' );
$_POST['carotte_price_per_unit'] = array( '50' );
$plugin->begin_ajax();
$plugin->before_ajax_variation_save( $variation );
same( '30.00', $variation->regular, 'malformed AJAX tariff does not fall back to old price' );
$_POST['carotte_price_per_unit'] = '50';
$GLOBALS['valid_nonce'] = false;
$plugin->begin_ajax();
$plugin->before_ajax_variation_save( $variation );
same( '30.00', $variation->regular, 'invalid nonce does not enable pricing' );
$GLOBALS['valid_nonce'] = true;
$GLOBALS['can_edit'] = false;
$plugin->begin_ajax();
$plugin->before_ajax_variation_save( $variation );
same( '30.00', $variation->regular, 'no edit permission does not enable pricing' );
$GLOBALS['can_edit'] = true;
$plugin->begin_ajax();
$other = new WC_Product_Variation( 123 );
$plugin->before_ajax_variation_save( $other );
same( '99.00', $other->regular, 'AJAX context scoped to parent' );
$plugin->sync();
print "OK: " . count( $cases ) . " variation cases, parent/AJAX/term-label and security tests.\n";
