<?php
/**
 * Profile Labels Module
 *
 * Words on trainer pages and trainer cards that say nothing to a dog owner stay off the page: the "Other" choice of
 * Certifications ("Credentialed"), Associations ("Accredited") and Methods ("Other"), and "Pet trainer" under Other Services.
 * The stored values stay, so the filters on town pages keep working. Also gives Google's feature names readable labels.
 *
 * @package Directory_Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DH_Profile_Labels {

	const HIDE = array(
		'certifications' => 'Other',
		'associations'   => 'Other',
		'methods'        => 'other',
		'other_services' => 'pet-trainer',
	);

	const FEATURES = array(
		'is_owned_by_veterans'               => 'Veteran-owned',
		'is_owned_by_latinx'                 => 'Latino-owned',
		'is_black_owned'                     => 'Black-owned',
		'is_owned_by_asian'                  => 'Asian-owned',
		'is_owned_by_indigenous'             => 'Indigenous-owned',
		'is_owned_by_disability'             => 'Disabled-owned',
		'is_transgender_safespace'           => 'Transgender safe space',
		'has_onsite_services'                => 'On-site services',
		'has_onsite_parking'                 => 'On-site parking',
		'has_parking_lot_free'               => 'Free parking lot',
		'has_parking_street_free'            => 'Free street parking',
		'has_parking_garage_free'            => 'Free parking garage',
		'has_restroom_unisex'                => 'Gender-neutral restroom',
		'has_restroom_public'                => 'Public restroom',
		'welcomes_children'                  => 'Good for kids',
		'welcomes_dogs'                      => 'Dogs allowed',
	);

	public function __construct() {
		foreach ( array_keys( self::HIDE ) as $field ) {
			add_filter( "acf/load_value/name=$field", array( $this, 'hide_empty_words' ), 20, 3 );
		}
		add_filter( 'acf/format_value/name=attribute', array( $this, 'feature_name' ), 20 );
		add_filter( 'bricks/frontend/render_element', array( $this, 'one_star' ) );
	}

	/** Trainer, town, state and home pages only: the editor, the update form, WP-CLI and REST keep seeing the stored value. */
	private function on_page() {
		return ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && did_action( 'wp' )
			&& ( is_front_page() || is_singular( array( 'profile', 'city-listing', 'state-listing' ) ) );
	}

	public function hide_empty_words( $value, $post_id, $field ) {
		if ( ! is_array( $value ) || ! $this->on_page() ) {
			return $value;
		}
		return array_values( array_diff( $value, array( self::HIDE[ $field['name'] ] ) ) );
	}

	public function feature_name( $value ) {
		return is_string( $value ) && $this->on_page() && isset( self::FEATURES[ $value ] ) ? self::FEATURES[ $value ] : $value;
	}

	public function one_star( $html ) {
		return is_string( $html ) && strpos( $html, '>1 Stars,' ) !== false ? str_replace( '>1 Stars,', '>1 Star,', $html ) : $html;
	}
}
