<?php
namespace Carotte\PriceCalculator;

defined( 'ABSPATH' ) || exit;

final class VariationWeights {
	/** Resolve term slugs to their original labels, never guess decimal slugs. */
	public static function definitions( \WC_Product $parent ): array {
		$definitions = array();
		foreach ( $parent->get_attributes() as $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue;
			}
			$name    = $attribute->get_name();
			$options = array();
			if ( $attribute->is_taxonomy() ) {
				foreach ( $attribute->get_terms() as $term ) {
					$options[ $term->slug ] = $term->name;
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$options[ $option ] = $option;
				}
			}
			$label = sanitize_title( wc_attribute_label( $name, $parent ) );
			$definitions[ sanitize_title( $name ) ] = array(
				'named'   => in_array( $label, array( 'poids', 'weight' ), true ),
				'options' => $options,
			);
		}
		return $definitions;
	}

	public static function explicit_weight( string $value ): bool {
		return null !== Calculator::calculate( '1', $value )
			&& (bool) preg_match( '/[a-z]/i', $value );
	}

	public static function candidates( array $definitions ): array {
		return array_filter( $definitions, static function ( $definition ) {
			if ( $definition['named'] ) {
				return true;
			}
			foreach ( $definition['options'] as $label ) {
				if ( self::explicit_weight( (string) $label ) ) {
					return true;
				}
			}
			return false;
		} );
	}

	/** Exactly one weight attribute, a concrete option and an unambiguous weight. */
	public static function resolve( array $attributes, array $definitions ): ?string {
		$candidates = self::candidates( $definitions );
		if ( 1 !== count( $candidates ) ) {
			return null;
		}
		$key        = array_key_first( $candidates );
		$definition = $candidates[ $key ];
		$selected   = $attributes[ $key ] ?? '';
		if ( '' === $selected || ! isset( $definition['options'][ $selected ] ) ) {
			return null;
		}
		$label = (string) $definition['options'][ $selected ];
		if ( ! $definition['named'] && ! self::explicit_weight( $label ) ) {
			return null;
		}
		return null === Calculator::calculate( '1', $label ) ? null : $label;
	}
}
