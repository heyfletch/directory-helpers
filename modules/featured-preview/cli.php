<?php
/**
 * WP-CLI: wp directory-helpers featured-preview <issue|recipients|stats>
 *
 * The interface the Mac email builder calls over ssh. Every command prints one JSON value.
 */

if ( ! defined( 'WP_CLI' ) ) {
	return;
}

class DH_Featured_Preview_CLI extends WP_CLI_Command {

	const REQUEST_FORMS = array( 5, 7, 8 );

	/**
	 * Store the trainer's contact details on the profile and print the preview record.
	 *
	 * ## OPTIONS
	 *
	 * <pid>
	 * : Published profile post id.
	 *
	 * [--first=<first>]
	 * : Trainer's first name.
	 *
	 * [--last=<last>]
	 * : Trainer's last name.
	 *
	 * [--email=<email>]
	 * : Stored on the profile only to prefill the payment page when the token is valid.
	 *
	 * ## EXAMPLES
	 *
	 *     wp directory-helpers featured-preview issue 142204 --first=Ana --last=Ruiz --email=ana@example.com
	 */
	public function issue( $args, $assoc_args ) {
		$pid  = (int) $args[0];
		$post = get_post( $pid );
		if ( ! $post || 'profile' !== $post->post_type || 'publish' !== $post->post_status ) {
			WP_CLI::error( "{$pid} is not a published profile." );
		}
		$contact = get_post_meta( $pid, DH_Featured_Preview::META_CONTACT, true );
		$contact = is_array( $contact ) ? $contact : array();
		$changed = false;
		foreach ( array( 'first', 'last' ) as $k ) {
			if ( isset( $assoc_args[ $k ] ) ) {
				$contact[ $k ] = sanitize_text_field( (string) $assoc_args[ $k ] );
				$changed       = true;
			}
		}
		if ( isset( $assoc_args['email'] ) ) {
			$email = strtolower( trim( (string) $assoc_args['email'] ) );
			if ( ! is_email( $email ) ) {
				WP_CLI::error( 'Not an email address: --email' );
			}
			$contact['email'] = $email;
			$changed          = true;
		}
		if ( $changed ) {
			$contact['at'] = current_time( 'mysql' );
			update_post_meta( $pid, DH_Featured_Preview::META_CONTACT, $contact );
		}
		WP_CLI::line( wp_json_encode( DH_Featured_Preview::describe( $pid ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Every trainer who sent a profile request (Fluent Forms 5, 7, 8) and has a published profile,
	 * one row per email address, newest request wins.
	 *
	 * ## EXAMPLES
	 *
	 *     wp directory-helpers featured-preview recipients
	 */
	public function recipients( $args, $assoc_args ) {
		global $wpdb;
		$forms   = implode( ',', array_map( 'intval', self::REQUEST_FORMS ) );
		$entries = $wpdb->get_results( "SELECT id, form_id, response, created_at FROM {$wpdb->prefix}fluentform_submissions WHERE form_id IN ({$forms}) AND status <> 'trashed' ORDER BY created_at DESC, id DESC" );
		$index   = $this->profile_index();
		$out     = array();
		$seen    = array();
		foreach ( (array) $entries as $e ) {
			$data  = json_decode( (string) $e->response, true );
			$data  = is_array( $data ) ? $data : array();
			$email = isset( $data['email'] ) && is_scalar( $data['email'] ) ? strtolower( trim( (string) $data['email'] ) ) : '';
			if ( ! is_email( $email ) || isset( $seen[ $email ] ) ) {
				continue;
			}
			$pid = $this->match( (int) $e->form_id, $data, $email, $index );
			if ( ! $pid ) {
				continue;
			}
			$seen[ $email ] = true;
			$names = isset( $data['names'] ) && is_array( $data['names'] ) ? $data['names'] : array();
			$pages = DH_Featured_Preview::pages( $pid );
			$out[] = array(
				'pid'              => $pid,
				'email'            => $email,
				'first'            => isset( $names['first_name'] ) ? trim( (string) $names['first_name'] ) : '',
				'last'             => isset( $names['last_name'] ) ? trim( (string) $names['last_name'] ) : '',
				'business'         => html_entity_decode( get_the_title( $pid ), ENT_QUOTES ),
				'town'             => $pages['town'],
				'last_request'     => (string) $e->created_at,
				'town_available'   => $pages['town_id'] ? ! DH_Featured_Preview::town_taken( $pid, $pages ) : false,
				'already_featured' => DH_Featured_Preview::real_featured( $pid ) > 0,
				'unsubscribed'     => DH_Featured_Preview::is_unsubscribed( $pid ),
			);
		}
		WP_CLI::line( wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Views and payments per email tag.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<n>]
	 * : Only the last n days. Default: all time.
	 *
	 * ## EXAMPLES
	 *
	 *     wp directory-helpers featured-preview stats --days=7
	 */
	public function stats( $args, $assoc_args ) {
		$days = isset( $assoc_args['days'] ) ? max( 0, (int) $assoc_args['days'] ) : 0;
		WP_CLI::line( wp_json_encode( DH_Featured_Preview::stats( $days ), JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Request entry -> published profile: form 8's profile_id, then the profile's stored contact
	 * email, then a single published profile with the website domain, phone, or business name.
	 */
	private function match( $form_id, array $data, $email, array $index ) {
		$pid = isset( $data['profile_id'] ) ? (int) $data['profile_id'] : 0;
		if ( $pid && isset( $index['published'][ $pid ] ) ) {
			return $pid;
		}
		if ( isset( $index['email'][ $email ] ) && 1 === count( $index['email'][ $email ] ) ) {
			return $index['email'][ $email ][0];
		}
		$website  = 5 === $form_id ? ( isset( $data['input_text_2'] ) ? $data['input_text_2'] : '' ) : ( isset( $data['website'] ) ? $data['website'] : '' );
		$business = 5 === $form_id ? ( isset( $data['input_text'] ) ? $data['input_text'] : '' ) : ( isset( $data['organization'] ) ? $data['organization'] : '' );
		$phone    = isset( $data['phone'] ) ? $data['phone'] : '';

		$domain = $this->domain( is_scalar( $website ) ? (string) $website : '' );
		if ( $domain && isset( $index['domain'][ $domain ] ) && 1 === count( $index['domain'][ $domain ] ) ) {
			return $index['domain'][ $domain ][0];
		}
		$pk = $this->phone_key( is_scalar( $phone ) ? (string) $phone : '' );
		if ( $pk && isset( $index['phone'][ $pk ] ) && 1 === count( $index['phone'][ $pk ] ) ) {
			return $index['phone'][ $pk ][0];
		}
		$nk = $this->name_key( is_scalar( $business ) ? (string) $business : '' );
		if ( strlen( $nk ) >= 4 && isset( $index['name'][ $nk ] ) && 1 === count( $index['name'][ $nk ] ) ) {
			return $index['name'][ $nk ][0];
		}
		return 0;
	}

	/** Published profiles keyed by contact email, website domain, phone and business name. */
	private function profile_index() {
		global $wpdb;
		$idx  = array( 'published' => array(), 'email' => array(), 'domain' => array(), 'phone' => array(), 'name' => array() );
		$rows = $wpdb->get_results( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'profile' AND post_status = 'publish'" );
		foreach ( (array) $rows as $r ) {
			$id                      = (int) $r->ID;
			$idx['published'][ $id ] = true;
			$nk                      = $this->name_key( $r->post_title );
			if ( $nk ) {
				$idx['name'][ $nk ][] = $id;
			}
		}
		$meta = $wpdb->get_results(
			"SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'profile' AND p.post_status = 'publish'
			 WHERE pm.meta_key IN ('contact_email','url','phone') AND pm.meta_value <> ''"
		);
		foreach ( (array) $meta as $m ) {
			$id = (int) $m->post_id;
			if ( 'contact_email' === $m->meta_key ) {
				$k = strtolower( trim( (string) $m->meta_value ) );
				if ( is_email( $k ) ) {
					$idx['email'][ $k ][] = $id;
				}
			} elseif ( 'url' === $m->meta_key ) {
				$k = $this->domain( (string) $m->meta_value );
				if ( $k ) {
					$idx['domain'][ $k ][] = $id;
				}
			} else {
				$k = $this->phone_key( (string) $m->meta_value );
				if ( $k ) {
					$idx['phone'][ $k ][] = $id;
				}
			}
		}
		foreach ( array( 'email', 'domain', 'phone', 'name' ) as $g ) {
			foreach ( $idx[ $g ] as $k => $ids ) {
				$idx[ $g ][ $k ] = array_values( array_unique( $ids ) );
			}
		}
		return $idx;
	}

	// Same normalisation as DH_Featured_Billing::domain / phone_key / name_key.
	private function domain( $url ) {
		$url = strtolower( trim( str_replace( '\\', '', (string) $url ) ) );
		$url = preg_replace( '#^[a-z]+://#', '', $url );
		$url = preg_replace( '#^www\.#', '', $url );
		$url = trim( explode( '?', explode( '/', $url )[0] )[0] );
		if ( '' === $url || false === strpos( $url, '.' ) || preg_match( '/[\s@]/', $url ) ) {
			return '';
		}
		// Shared hosts say nothing about which business it is.
		if ( preg_match( '/(^|\.)(facebook\.com|fb\.com|instagram\.com|google\.com|goo\.gl|business\.site|linktr\.ee|yelp\.com|wixsite\.com|squarespace\.com|godaddysites\.com|square\.site|tiktok\.com|youtube\.com|linkedin\.com|x\.com|twitter\.com)$/', $url ) ) {
			return '';
		}
		return $url;
	}

	private function phone_key( $phone ) {
		$digits = preg_replace( '/\D/', '', (string) $phone );
		return strlen( $digits ) >= 10 ? substr( $digits, -10 ) : '';
	}

	private function name_key( $name ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( html_entity_decode( (string) $name, ENT_QUOTES ) ) );
	}
}
