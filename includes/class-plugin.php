<?php
namespace Carotte\PriceCalculator;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private array $pending_parents = array();
	private ?array $ajax_context = null;
	private array $sync_parents = array();
	private int $skipped = 0;

	public function __construct( private string $file ) {}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ), 20 );
		add_action( 'woocommerce_process_product_meta_variable', array( $this, 'save_parent_variations' ), 20 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 20 );
		add_action( 'woocommerce_before_product_object_save', array( $this, 'before_ajax_variation_save' ), 20 );
		add_action( 'woocommerce_ajax_save_product_variations', array( $this, 'finish_ajax_save' ), 20 );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'variation_notice' ), 20, 3 );
		foreach ( array( 'link_all_variations', 'add_variation', 'add_attributes_and_variations', 'save_variations' ) as $action ) {
			add_action( 'wp_ajax_woocommerce_' . $action, array( $this, 'begin_ajax' ), 0 );
		}
		add_action( 'shutdown', array( $this, 'sync' ), 5 );
	}

	public function enqueue(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		wp_enqueue_script( 'carotte-price-calculator', plugins_url( 'assets/admin.js', $this->file ), array( 'jquery', 'wc-admin-product-meta-boxes' ), '0.2.0', true );
		wp_localize_script( 'carotte-price-calculator', 'carottePriceCalculator', array(
			'decimals'  => wc_get_price_decimals(),
			'separator' => wc_get_price_decimal_separator(),
			'invalid'   => __( 'Calcul Carotte : renseignez un prix au kg (ex. 12,50 €/kg) et un poids (ex. 3,6 kg ou 250 g). Sans unité, le poids est en kg. Prix normal inchangé.', 'carotte-wc-price-calculator' ),
			'updated'   => __( 'Calcul Carotte : prix normal calculé depuis le prix au kg et le conditionnement.', 'carotte-wc-price-calculator' ),
			'variationInvalid' => __( 'Calcul Carotte : prix inchangé. Vérifiez le prix au kg du parent et sélectionnez un poids précis dans un seul attribut pondéral.', 'carotte-wc-price-calculator' ),
			'variationUpdated' => __( 'Calcul Carotte : prix normal calculé depuis le prix au kg du parent et le poids de cette variation.', 'carotte-wc-price-calculator' ),
		) );
	}

	/**
	 * Called only by the classic WooCommerce product save, after its nonce and
	 * capability checks. Do not hook generic saves, imports or the REST API.
	 */
	public function save( \WC_Product $product ): void {
		if ( $product->is_type( 'variable' ) ) {
			$price = self::posted_price( '_carotte_price_per_unit' );
			if ( null !== $price ) {
				$product->update_meta_data( '_carotte_price_per_unit', $price );
				$this->pending_parents[ $product->get_id() ] = $price;
			}
			return;
		}
		if ( ! $product->is_type( 'simple' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$price  = $_POST['_carotte_price_per_unit'] ?? null;
		$weight = $_POST['_carotte_unit'] ?? null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! is_string( $price ) || ! is_string( $weight ) ) {
			return;
		}
		$price  = sanitize_text_field( wp_unslash( $price ) );
		$weight = sanitize_text_field( wp_unslash( $weight ) );
		$total  = Calculator::calculate( $price, $weight, wc_get_price_decimals() );
		if ( null !== $total ) {
			$product->set_regular_price( $total );
		} elseif ( '' !== trim( $price ) || '' !== trim( $weight ) ) {
			\WC_Admin_Meta_Boxes::add_error( __( 'Calcul Carotte impossible : vérifiez le prix au kg et le poids du conditionnement. Le prix normal saisi a été conservé.', 'carotte-wc-price-calculator' ) );
		}
	}

	private static function posted_price( string $key ): ?string {
		// Nonces and permissions are checked by the WooCommerce caller.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] )
			? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : null;
	}

	/** Establish a narrowly scoped context only after verifying WooCommerce's AJAX nonce. */
	public function begin_ajax(): void {
		$this->ajax_context = null;
		$actions = array(
			'woocommerce_link_all_variations'           => array( 'link-variations', 'post_id' ),
			'woocommerce_add_variation'                 => array( 'add-variation', 'post_id' ),
			'woocommerce_add_attributes_and_variations' => array( 'add-attributes-and-variations', 'post_id' ),
			'woocommerce_save_variations'               => array( 'save-variations', 'product_id' ),
		);
		$action = self::posted_price( 'action' );
		if ( ! isset( $actions[ $action ?? '' ] ) ) {
			return;
		}
		[ $nonce_action, $id_key ] = $actions[ $action ];
		$id = absint( self::posted_price( $id_key ) ?? '0' );
		if ( ! $id || ! current_user_can( 'edit_product', $id ) || ! check_ajax_referer( $nonce_action, 'security', false ) ) {
			return;
		}
		$parent = wc_get_product( $id );
		if ( ! $parent ) {
			return;
		}
		$price = self::posted_price( 'carotte_price_per_unit' );
		if ( array_key_exists( 'carotte_price_per_unit', $_POST ) && null === $price ) {
			return;
		}
		// An explicitly empty/invalid tariff must not fall back to the old one.
		$this->ajax_context = array(
			'id'    => $id,
			'price' => $price ?? (string) $parent->get_meta( '_carotte_price_per_unit' ),
		);
	}

	public function before_ajax_variation_save( \WC_Product $product ): void {
		if ( $this->ajax_context && $product->is_type( 'variation' )
			&& $product->get_parent_id() === $this->ajax_context['id'] ) {
			$this->apply_variation_price( $product, $this->ajax_context['price'] );
		}
	}

	public function save_variation( \WC_Product_Variation $variation ): void {
		$id = $variation->get_parent_id();
		// AJAX saves are exclusively handled by the verified, parent-scoped context.
		if ( wp_doing_ajax() ) {
			return;
		}
		$parent = wc_get_product( $id );
		if ( $parent && isset( $this->pending_parents[ $id ] ) ) {
			$this->apply_variation_price( $variation, $this->pending_parents[ $id ] );
		} elseif ( $parent ) {
			$this->apply_variation_price( $variation, (string) $parent->get_meta( '_carotte_price_per_unit' ) );
		}
	}

	private function apply_variation_price( \WC_Product_Variation $variation, string $price ): bool {
		$parent = wc_get_product( $variation->get_parent_id() );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			return false;
		}
		$weight = VariationWeights::resolve( $variation->get_attributes(), VariationWeights::definitions( $parent ) );
		$total  = null === $weight ? null : Calculator::calculate( $price, $weight, wc_get_price_decimals() );
		if ( null === $total ) {
			++$this->skipped;
			return false;
		}
		$variation->set_regular_price( $total );
		$this->sync_parents[ $parent->get_id() ] = true;
		return true;
	}

	/** Called after the parent's attributes and fresh tariff have been persisted. */
	public function save_parent_variations( int $id ): void {
		if ( ! array_key_exists( $id, $this->pending_parents ) ) {
			return;
		}
		$price = $this->pending_parents[ $id ];
		unset( $this->pending_parents[ $id ] );
		$parent = wc_get_product( $id );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			return;
		}
		$this->skipped = 0;
		foreach ( $parent->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation instanceof \WC_Product_Variation && $this->apply_variation_price( $variation, $price ) ) {
				$variation->save();
			}
		}
		$this->report_skipped();
		$this->sync();
	}

	public function finish_ajax_save(): void {
		$this->report_skipped();
		$this->sync();
	}

	private function report_skipped(): void {
		if ( $this->skipped ) {
			\WC_Admin_Meta_Boxes::add_error( __( 'Calcul Carotte : certaines variations ont conservé leur prix saisi. Vérifiez le prix au kg du parent et un attribut de poids unique avec une valeur précise pour chaque variation.', 'carotte-wc-price-calculator' ) );
		}
		$this->skipped = 0;
	}

	public function sync(): void {
		$ids = array_keys( $this->sync_parents );
		$this->sync_parents = array();
		foreach ( $ids as $id ) {
			\WC_Product_Variable::sync( $id );
			wc_delete_product_transients( $id );
		}
	}

	/** Embed fresh attribute labels in each row, including rows loaded via AJAX. */
	public function variation_notice( $loop, $variation_data, $post ): void {
		$parent = wc_get_product( $post->post_parent );
		if ( ! $parent ) {
			return;
		}
		echo '<p class="form-row form-row-full carotte-variation-price-status" role="status" aria-live="polite" data-carotte-weight-attributes="' .
			esc_attr( wp_json_encode( VariationWeights::definitions( $parent ) ) ) . '">' .
			esc_html__( 'Calcul Carotte : le prix normal est calculé depuis le prix au kg du parent si un poids précis et unique est sélectionné.', 'carotte-wc-price-calculator' ) . '</p>';
	}
}
