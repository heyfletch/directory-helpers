<?php
/**
 * Featured Preview module
 *
 * A private, render-time preview of a trainer's pages as if their profile were Featured,
 * opened from the Featured Placement emails. Nothing is ever written to the profile's
 * Featured state: the preview lives in this one request only.
 *
 *   ?fp=<pid>-<key>   key = first 16 hex chars of wp_hash( 'dh_featured_preview|<pid>' )
 *
 * Works on four pages: a town page (the trainer's own, or any other city-listing), the
 * home page, the trainer's state page (state-listing of the primary state term) and the profile.
 * On those pages, for this request only:
 *   - get_post_metadata answers `featured` = 500 for the profile, so every Featured check
 *     (ACF {acf_featured}, badges, ad removal, sponsored link, search test) sees Featured;
 *   - the Featured band query loops (town yvrjjk, state hbeecz, home gxadtc) show the profile
 *     first, and the town page's regular list (onimid) drops it;
 *   - the dh_badges and bricks object cache groups are request-only, so nothing computed
 *     for the preview is written to the shared cache;
 *   - the response is uncached (LiteSpeed nocache + DONOTCACHEPAGE + no-store) and noindex.
 * A wrong or missing key leaves the page untouched. Any error falls back to the normal page.
 *
 * Also: the payment page (Fluent Form 9 on /featured-checkout/) prefill and one-screen summary
 * with a valid token, one Featured trainer per town page, view tracking per email tag (v=),
 * the one-click unsubscribe (?fp_unsub=<pid>-<key>) and
 * WP-CLI: wp directory-helpers featured-preview issue|recipients|stats (cli.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DH_Featured_Preview {

	const FEATURED_VALUE   = 500;
	const CHECKOUT_PAGE_ID = 143391;
	const FORM_ID          = 9;
	const PRICE_LABEL      = 'Make it live · $19 a month';

	// Bricks element ids (templates: Listing Pages - Cities 104691, Listing Pages - States 104642, Home page 2).
	const TOWN_BAND_LOOP  = 'yvrjjk'; // Featured Card loop on the town page
	const STATE_BAND_LOOP = 'hbeecz'; // Featured Card loop on the state page
	const HOME_BAND_LOOP  = 'gxadtc'; // Featured Card loop on the home page (6 cards)
	const TOWN_LIST_LOOP  = 'onimid'; // town page regular trainer list (DH_Bricks_Query_Helpers::CITY_LIST_ELEMENT_ID)
	const TOWN_BAND_BLOCK = 'hahcma'; // Featured Block wrapping the town band (heading + grid)
	const STATE_BAND_BLOCK = 'kzbrfp';
	const HOME_BAND_BLOCK  = 'tvdybl';
	const OFFER_POPUP      = 'oobksx'; // footer sponsor popup + phone offer bar (DH_Course_Box::OFFER_POPUP)

	const BAND_CLASS     = 'dh-fp-band';
	const SHOT_SELECTOR  = '.dh-fp-band';

	const META_CONTACT = '_dh_fp_contact'; // array( first, last, email, at ) stored by `issue`, used only to prefill the payment page
	const META_UNSUB   = '_dh_fp_unsub';   // datetime the trainer unsubscribed from these emails

	const DB_VERSION   = '1';
	const DB_OPTION    = 'dh_fp_db_version';

	const BOT_UA = '/bot|crawl|spider|slurp|scan|preview|fetch|curl|wget|python|java\/|httpclient|headless|lighthouse|phantom|monitor|proofpoint|mimecast|barracuda|safelinks|facebookexternalhit|embedly|whatsapp|slack|discord|telegram|skype/i';

	/** Valid preview pid for this request, 0 when none. */
	private static $pid = 0;
	/** town | home | state | profile | checkout | '' */
	private static $context = '';
	private static $tag = '';
	private static $shot = false;
	private static $pages = null;
	private static $checkout_taken = false;
	private static $checkout_summary = null;
	private static $in_meta_filter = false;

	public function __construct() {
		add_action( 'init', array( $this, 'maybe_unsubscribe' ), 20 );
		add_action( 'wp', array( $this, 'detect' ), 0 );
		add_action( 'template_redirect', array( $this, 'no_cache' ), 0 );
		add_filter( 'wp_robots', array( $this, 'wp_robots' ), 999 );
		add_filter( 'rank_math/frontend/robots', array( $this, 'rank_math_robots' ), 999 );
		add_filter( 'bricks/posts/query_vars', array( $this, 'band_query' ), 30, 4 );
		add_filter( 'bricks/frontend/render_element', array( $this, 'render_element' ), 20, 2 );
		add_filter( 'do_shortcode_tag', array( $this, 'checkout_shortcode' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'dequeue_ads' ), 30 );
		add_action( 'wp_footer', array( $this, 'footer' ), 50 );
		add_filter( 'fluentform/rendering_form', array( $this, 'checkout_prefill' ), 20, 1 );
		add_action( 'wp_ajax_dh_fp_view', array( $this, 'ajax_view' ) );
		add_action( 'wp_ajax_nopriv_dh_fp_view', array( $this, 'ajax_view' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once __DIR__ . '/cli.php';
			WP_CLI::add_command( 'directory-helpers featured-preview', 'DH_Featured_Preview_CLI' );
		}
	}

	/* ------------------------------------------------------------------
	 * Token, pages, town rule
	 * ---------------------------------------------------------------- */

	public static function key( $pid ) {
		return substr( wp_hash( 'dh_featured_preview|' . (int) $pid ), 0, 16 );
	}

	public static function token( $pid ) {
		return (int) $pid . '-' . self::key( $pid );
	}

	/** "<pid>-<key>" -> pid of a published profile, or 0. */
	public static function pid_from_token( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( ! preg_match( '/^(\d{1,10})-([0-9a-f]{16})$/', $raw, $m ) ) {
			return 0;
		}
		$pid = (int) $m[1];
		if ( ! hash_equals( self::key( $pid ), $m[2] ) ) {
			return 0;
		}
		$post = get_post( $pid );
		return ( $post && 'profile' === $post->post_type && 'publish' === $post->post_status ) ? $pid : 0;
	}

	/** v=<tag>: lowercase letters only, else ''. */
	public static function tag_from( $raw ) {
		$raw = is_string( $raw ) ? $raw : '';
		return preg_match( '/^[a-z]{1,16}$/', $raw ) ? $raw : '';
	}

	/** Featured as stored in the database, never the preview's answer. */
	public static function real_featured( $pid ) {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'featured' LIMIT 1", (int) $pid ) );
	}

	/**
	 * The published, not permanently closed, Featured profile on a town page (the profiles carrying
	 * that area term with featured > 0), highest featured value first; 0 when the spot is open.
	 * $exclude leaves one profile out, so "is the town taken by someone else" is
	 * town_featured_pid( $term_id, $pid ) > 0.
	 */
	public static function town_featured_pid( $term_id, $exclude = 0 ) {
		global $wpdb;
		$term_id = (int) $term_id;
		if ( ! $term_id ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = 'featured'
			 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'area' AND tt.term_id = %d
			 LEFT JOIN {$wpdb->postmeta} g ON g.post_id = p.ID AND g.meta_key = 'gbp_status'
			 WHERE p.post_type = 'profile' AND p.post_status = 'publish'
			   AND CAST(f.meta_value AS DECIMAL(10,2)) > 0
			   AND ( g.meta_value IS NULL OR g.meta_value <> 'closed_forever' )
			   AND p.ID <> %d
			 ORDER BY CAST(f.meta_value AS DECIMAL(10,2)) DESC, p.ID ASC
			 LIMIT 1",
			$term_id,
			(int) $exclude
		) );
	}

	/** Town name without the state suffix: "Sherman - TX", "Leonard (TX)", "McKinney" -> the city. */
	public static function town_name( $term ) {
		return $term ? trim( preg_replace( '/\s*(?:[-,]\s*[A-Za-z]{2}|\([A-Za-z]{2,}\))$/', '', html_entity_decode( $term->name, ENT_QUOTES ) ) ) : '';
	}

	/**
	 * Everything about a profile's four preview pages.
	 *
	 * @return array term, town, town_id, state_term, state_name, state_abbr, state_id, front_id, profile_url
	 */
	public static function pages( $pid ) {
		$pid  = (int) $pid;
		$term = class_exists( 'DH_Taxonomy_Helpers' ) ? DH_Taxonomy_Helpers::get_primary_area_term( $pid ) : false;
		$town_id = 0;
		if ( $term ) {
			$ids     = get_posts( array( 'post_type' => 'city-listing', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'tax_query' => array( array( 'taxonomy' => 'area', 'field' => 'term_id', 'terms' => (int) $term->term_id ) ) ) );
			$town_id = $ids ? (int) $ids[0] : 0;
		}
		$state    = class_exists( 'DH_Taxonomy_Helpers' ) ? DH_Taxonomy_Helpers::get_primary_state_term( $pid ) : false;
		$state_id = 0;
		if ( $state ) {
			$ids      = get_posts( array( 'post_type' => 'state-listing', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'tax_query' => array( array( 'taxonomy' => 'state', 'field' => 'term_id', 'terms' => (int) $state->term_id ) ) ) );
			$state_id = $ids ? (int) $ids[0] : 0;
		}
		$abbr = '';
		if ( $state && preg_match( '/^[a-z]{2}$/i', $state->slug ) ) {
			$abbr = strtoupper( $state->slug );
		} elseif ( $term && preg_match( '/-([a-z]{2})$/', $term->slug, $m ) ) {
			$abbr = strtoupper( $m[1] );
		}
		return array(
			'term'        => $term ? $term : null,
			'town'        => self::town_name( $term ),
			'town_id'     => $town_id,
			'state_term'  => $state ? $state : null,
			'state_name'  => $state ? ( $state->description ? $state->description : $state->name ) : '',
			'state_abbr'  => $abbr,
			'state_id'    => $state_id,
			'front_id'    => (int) get_option( 'page_on_front' ),
			'profile_url' => get_permalink( $pid ),
		);
	}

	/** The same pages with another town page in place of the trainer's own, for a plan with several cities. */
	private static function pages_for_town( $pages, $town_id ) {
		if ( $town_id === $pages['town_id'] ) {
			return $pages;
		}
		$terms = get_the_terms( $town_id, 'area' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return $pages;
		}
		$pages['term']    = $terms[0];
		$pages['town']    = self::town_name( $terms[0] );
		$pages['town_id'] = $town_id;
		if ( preg_match( '/-([a-z]{2})$/', $terms[0]->slug, $m ) ) {
			$pages['state_abbr'] = strtoupper( $m[1] );
		}
		return $pages;
	}

	/** Token-carrying urls (no v) for the four pages, the payment page and the unsubscribe link. */
	public static function urls( $pid, $pages = null ) {
		$pages = $pages ? $pages : self::pages( $pid );
		$fp    = self::token( $pid );
		$add   = function ( $url ) use ( $fp ) {
			return $url ? add_query_arg( 'fp', $fp, $url ) : null;
		};
		return array(
			'town'        => $pages['town_id'] ? $add( get_permalink( $pages['town_id'] ) ) : null,
			'home'        => $add( home_url( '/' ) ),
			'state'       => $pages['state_id'] ? $add( get_permalink( $pages['state_id'] ) ) : null,
			'profile'     => $add( get_permalink( $pid ) ),
			'checkout'    => add_query_arg( array( 'pid' => (int) $pid, 'plan' => 'plus', 'billing' => 'month', 'fp' => $fp ), get_permalink( self::CHECKOUT_PAGE_ID ) ),
			'unsubscribe' => add_query_arg( 'fp_unsub', $fp, home_url( '/' ) ),
		);
	}

	public static function is_unsubscribed( $pid ) {
		if ( get_post_meta( (int) $pid, self::META_UNSUB, true ) ) {
			return true;
		}
		// An opt-out or bounce on the owner-requests list means the same address: do not email it.
		if ( class_exists( 'DH_OR_Store' ) && method_exists( 'DH_OR_Store', 'suppressed_ids' ) ) {
			try {
				$ids = (array) DH_OR_Store::suppressed_ids( array( (int) $pid ) );
				return in_array( (int) $pid, array_map( 'intval', $ids ), true );
			} catch ( \Throwable $e ) {
				return false;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Request detection
	 * ---------------------------------------------------------------- */

	public function detect() {
		try {
			if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || empty( $_GET['fp'] ) ) {
				return;
			}
			$pid = self::pid_from_token( sanitize_text_field( wp_unslash( $_GET['fp'] ) ) );
			if ( ! $pid ) {
				return;
			}
			self::$tag  = isset( $_GET['v'] ) ? self::tag_from( wp_unslash( $_GET['v'] ) ) : '';
			self::$shot = isset( $_GET['fpshot'] ) && '1' === $_GET['fpshot'];

			$qid   = (int) get_queried_object_id();
			$pages = self::pages( $pid );
			$ctx   = '';
			if ( is_front_page() ) {
				$ctx = 'home';
			} elseif ( is_singular( 'city-listing' ) ) {
				$pages = self::pages_for_town( $pages, $qid );
				$ctx   = $pages['town_id'] === $qid ? 'town' : '';
			} elseif ( is_singular( 'state-listing' ) && $pages['state_id'] && $qid === $pages['state_id'] ) {
				$ctx = 'state';
			} elseif ( is_singular( 'profile' ) && $qid === $pid ) {
				$ctx = 'profile';
			} elseif ( is_page( self::CHECKOUT_PAGE_ID ) && isset( $_GET['pid'] ) && (int) $_GET['pid'] === $pid ) {
				$ctx = 'checkout';
			}
			if ( ! $ctx ) {
				return;
			}
			self::$pid     = $pid;
			self::$context = $ctx;
			self::$pages   = $pages;

			if ( 'checkout' !== $ctx ) {
				// Computed for the preview, never stored: badges and Bricks query results stay in this request.
				if ( function_exists( 'wp_cache_add_non_persistent_groups' ) ) {
					wp_cache_add_non_persistent_groups( array( 'dh_badges', 'bricks' ) );
				}
				add_filter( 'get_post_metadata', array( $this, 'featured_meta' ), 1, 4 );
			}
		} catch ( \Throwable $e ) {
			self::reset();
			error_log( '[DH Featured Preview] detect: ' . $e->getMessage() );
		}
	}

	private static function reset() {
		self::$pid     = 0;
		self::$context = '';
	}

	public static function is_preview_page() {
		return self::$pid && in_array( self::$context, array( 'town', 'home', 'state', 'profile' ), true );
	}

	/** True when the trainer's town page already has a different Featured trainer. */
	public static function town_taken( $pid, $pages = null ) {
		$pages = $pages ? $pages : self::pages( $pid );
		return $pages['term'] ? self::town_featured_pid( $pages['term']->term_id, $pid ) > 0 : false;
	}

	/* ------------------------------------------------------------------
	 * Render-time Featured
	 * ---------------------------------------------------------------- */

	/** town_taken() for the previewed profile, once per request. */
	private static function preview_town_taken() {
		static $taken = null;
		if ( null === $taken ) {
			$taken = self::town_taken( self::$pid, self::$pages );
		}
		return $taken;
	}

	/** get_post_metadata: the preview profile reads as Featured for this request. */
	public function featured_meta( $value, $object_id, $meta_key, $single ) {
		if ( (int) $object_id !== self::$pid || self::$in_meta_filter ) {
			return $value;
		}
		if ( 'featured' === $meta_key ) {
			$real = self::real_featured( $object_id );
			$v    = (string) ( $real > 0 ? $real + 0 : self::FEATURED_VALUE );
			return $single ? $v : array( $v );
		}
		if ( '' === $meta_key ) {
			self::$in_meta_filter = true;
			try {
				$all = get_post_meta( $object_id );
			} finally {
				self::$in_meta_filter = false;
			}
			if ( is_array( $all ) ) {
				$real            = self::real_featured( $object_id );
				$all['featured'] = array( (string) ( $real > 0 ? $real + 0 : self::FEATURED_VALUE ) );
				return $all;
			}
		}
		return $value;
	}

	/** Bricks query loops: the profile first in the Featured band, and out of the town page's regular list. */
	public function band_query( $query_vars, $settings, $element_id, $element_name = '' ) {
		if ( ! self::is_preview_page() ) {
			return $query_vars;
		}
		try {
			$bands = array( 'town' => self::TOWN_BAND_LOOP, 'state' => self::STATE_BAND_LOOP, 'home' => self::HOME_BAND_LOOP );
			$pid   = self::$pid;
			if ( 'town' === self::$context && self::preview_town_taken() ) {
				return $query_vars; // The town already has its one Featured trainer: show the town page as it is.
			}
			if ( isset( $bands[ self::$context ] ) && $bands[ self::$context ] === $element_id ) {
				$probe                  = $query_vars;
				$probe['fields']        = 'ids';
				$probe['no_found_rows'] = true;
				$ids  = ( new WP_Query( $probe ) )->posts;
				$ids  = array_values( array_diff( array_map( 'intval', (array) $ids ), array( $pid ) ) );
				array_unshift( $ids, $pid );
				$ppp = isset( $query_vars['posts_per_page'] ) ? (int) $query_vars['posts_per_page'] : 0;
				if ( $ppp > 0 && count( $ids ) > $ppp ) {
					$ids = array_slice( $ids, 0, $ppp );
				}
				foreach ( array( 'meta_query', 'tax_query', 'meta_key', 'meta_value', 'meta_compare', 'order', 'offset', 'paged', 'post__not_in' ) as $k ) {
					unset( $query_vars[ $k ] );
				}
				$query_vars['post_type']           = 'profile';
				$query_vars['post_status']         = 'publish';
				$query_vars['post__in']            = $ids;
				$query_vars['orderby']             = 'post__in';
				$query_vars['posts_per_page']      = count( $ids );
				$query_vars['ignore_sticky_posts'] = true;
				return $query_vars;
			}
			if ( 'town' === self::$context && self::TOWN_LIST_LOOP === $element_id && ! empty( $query_vars['post__in'] ) && is_array( $query_vars['post__in'] ) ) {
				$rest = array_values( array_diff( array_map( 'intval', $query_vars['post__in'] ), array( $pid ) ) );
				$query_vars['post__in'] = $rest ? $rest : array( 0 );
			}
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] band_query: ' . $e->getMessage() );
		}
		return $query_vars;
	}

	/** Stable band selector, no sponsor popup on preview pages, the taken line on the payment page. */
	public function render_element( $html, $element ) {
		try {
			if ( ! isset( $element->id ) || ! is_string( $html ) || '' === $html ) {
				return $html;
			}
			if ( is_page( self::CHECKOUT_PAGE_ID ) ) {
				return ( self::checkout_is_taken() && self::has_form9( $html ) ) ? self::taken_html() : $html;
			}
			if ( ! self::is_preview_page() ) {
				return $html;
			}
			if ( self::OFFER_POPUP === $element->id ) {
				return '';
			}
			$blocks = array( 'town' => self::TOWN_BAND_BLOCK, 'state' => self::STATE_BAND_BLOCK, 'home' => self::HOME_BAND_BLOCK );
			if ( isset( $blocks[ self::$context ] ) && $blocks[ self::$context ] === $element->id ) {
				$count = 0;
				$out   = preg_replace( '/^(\s*<[a-z0-9-]+\b[^>]*?\bclass=")/i', '$1' . self::BAND_CLASS . ' ', $html, 1, $count );
				if ( ! $count ) {
					$out = preg_replace( '/^(\s*<[a-z0-9-]+\b)/i', '$1 class="' . self::BAND_CLASS . '"', $html, 1, $count );
				}
				return $count ? $out : $html;
			}
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] render_element: ' . $e->getMessage() );
		}
		return $html;
	}

	/** Preview pages carry no ad script: no ad views or clicks from a private page, and no sticky ad over the bar. */
	public function dequeue_ads() {
		if ( self::is_preview_page() ) {
			wp_dequeue_script( 'mv-script-wrapper' );
			wp_deregister_script( 'mv-script-wrapper' );
		}
	}

	/* ------------------------------------------------------------------
	 * Cache and robots
	 * ---------------------------------------------------------------- */

	public function no_cache() {
		if ( ! self::$pid ) {
			return;
		}
		do_action( 'litespeed_control_set_nocache', 'dh featured preview' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', true );
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	}

	public function wp_robots( $robots ) {
		if ( ! self::$pid ) {
			return $robots;
		}
		unset( $robots['index'], $robots['follow'] );
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		return $robots;
	}

	public function rank_math_robots( $robots ) {
		if ( ! self::$pid ) {
			return $robots;
		}
		$robots = is_array( $robots ) ? $robots : array();
		$robots['index']  = 'noindex';
		$robots['follow'] = 'nofollow';
		return $robots;
	}

	/* ------------------------------------------------------------------
	 * Payment page (Fluent Form 9 on page 143391)
	 * ---------------------------------------------------------------- */

	/** ?pid=<profile> whose town page already has another Featured trainer. Cached for the request. */
	private static function checkout_is_taken() {
		static $done = false;
		if ( $done ) {
			return self::$checkout_taken;
		}
		$done = true;
		try {
			if ( is_admin() || empty( $_GET['pid'] ) || ! is_page( self::CHECKOUT_PAGE_ID ) ) {
				return false;
			}
			$pid  = (int) wp_unslash( $_GET['pid'] );
			$post = get_post( $pid );
			if ( ! $post || 'profile' !== $post->post_type || 'publish' !== $post->post_status ) {
				return false;
			}
			self::$checkout_taken = self::town_taken( $pid );
		} catch ( \Throwable $e ) {
			self::$checkout_taken = false;
		}
		return self::$checkout_taken;
	}

	private static function has_form9( $html ) {
		return false !== strpos( $html, 'fluentform_wrapper_' . self::FORM_ID ) || false !== strpos( $html, 'data-form_id="' . self::FORM_ID . '"' ) || false !== strpos( $html, 'fluent_form_' . self::FORM_ID . '"' ) || false !== strpos( $html, 'fluent_form_' . self::FORM_ID . ' ' );
	}

	private static function taken_html() {
		return '<style id="dh-fp-taken-css">.gd2-gl-rail,.gd2-gl-form-head,.gd2-gl-form-foot{display:none!important}</style><p class="dh-fp-taken" style="margin:1.5rem 0;font-size:1.25rem;font-weight:600;color:var(--gd-blue-deep,#034c7c);">That Featured spot was just taken.</p>';
	}

	/** [fluentform id="9"] rendered as a shortcode (in case the page ever uses one). */
	public function checkout_shortcode( $output, $tag, $attr ) {
		if ( 'fluentform' !== $tag || ! is_array( $attr ) || ! isset( $attr['id'] ) || (int) $attr['id'] !== self::FORM_ID ) {
			return $output;
		}
		return self::checkout_is_taken() ? self::taken_html() : $output;
	}

	/**
	 * With a valid fp token for the pid: fill all six contact fields (featured-billing has already
	 * filled business name, website and phone from pid at priority 10) and mark the filled ones
	 * for the one-line summary. Without a valid token nothing changes.
	 */
	public function checkout_prefill( $form ) {
		try {
			if ( ! is_object( $form ) || (int) $form->id !== self::FORM_ID || 'checkout' !== self::$context || ! self::$pid ) {
				return $form;
			}
			if ( ! isset( $form->fields['fields'] ) || ! is_array( $form->fields['fields'] ) ) {
				return $form;
			}
			$pid     = self::$pid;
			$contact = get_post_meta( $pid, self::META_CONTACT, true );
			$contact = is_array( $contact ) ? $contact : array();
			$email   = isset( $contact['email'] ) ? (string) $contact['email'] : '';
			if ( ! is_email( $email ) ) {
				$email = (string) get_post_meta( $pid, 'contact_email', true );
				$email = is_email( $email ) ? $email : '';
			}
			$values = array(
				'first_name'    => isset( $contact['first'] ) ? (string) $contact['first'] : '',
				'last_name'     => isset( $contact['last'] ) ? (string) $contact['last'] : '',
				'email'         => $email,
				'phone'         => (string) get_post_meta( $pid, 'phone', true ),
				'business_name' => html_entity_decode( get_the_title( $pid ), ENT_QUOTES ),
				'website'       => (string) get_post_meta( $pid, 'url', true ),
				'profile_id'    => (string) $pid,
			);
			$town = self::$pages && self::$pages['town'] ? self::$pages['town'] . ( self::$pages['state_abbr'] ? ', ' . self::$pages['state_abbr'] : '' ) : '';
			if ( $town ) {
				$values['city_1'] = $town;
			}
			$collapse = '' !== $values['business_name'] && '' !== $values['email'];
			$hidden   = 0;
			$walk     = function ( &$fields ) use ( &$walk, $values, $collapse, &$hidden ) {
				foreach ( $fields as &$field ) {
					if ( isset( $field['columns'] ) && is_array( $field['columns'] ) ) {
						foreach ( $field['columns'] as &$col ) {
							if ( isset( $col['fields'] ) && is_array( $col['fields'] ) ) {
								$walk( $col['fields'] );
							}
						}
						unset( $col );
					}
					$element = isset( $field['element'] ) ? $field['element'] : '';
					if ( 'input_name' === $element && isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
						$filled = true;
						foreach ( array( 'first_name', 'last_name' ) as $sub ) {
							if ( isset( $field['fields'][ $sub ] ) ) {
								if ( '' !== $values[ $sub ] ) {
									$field['fields'][ $sub ]['attributes']['value'] = $values[ $sub ];
								} else {
									$filled = false;
								}
							}
						}
						if ( $collapse && $filled ) {
							self::add_container_class( $field, 'dh-fp-collapse' );
							$hidden++;
						}
						continue;
					}
					$name = isset( $field['attributes']['name'] ) ? $field['attributes']['name'] : '';
					if ( $name && isset( $values[ $name ] ) && '' !== $values[ $name ] ) {
						$field['attributes']['value'] = $values[ $name ];
						if ( $collapse && in_array( $name, array( 'email', 'phone', 'business_name', 'website' ), true ) ) {
							self::add_container_class( $field, 'dh-fp-collapse' );
							$hidden++;
						}
					}
				}
				unset( $field );
			};
			$walk( $form->fields['fields'] );
			if ( $collapse && $hidden ) {
				self::$checkout_summary = array( 'business' => $values['business_name'], 'email' => $values['email'] );
			}
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] checkout_prefill: ' . $e->getMessage() );
		}
		return $form;
	}

	private static function add_container_class( array &$field, $class ) {
		$current = isset( $field['settings']['container_class'] ) ? trim( (string) $field['settings']['container_class'] ) : '';
		$field['settings']['container_class'] = trim( $current . ' ' . $class );
	}

	/* ------------------------------------------------------------------
	 * Footer: preview bar, picture mode, payment page summary, tracking
	 * ---------------------------------------------------------------- */

	public function footer() {
		try {
			if ( ! self::$pid ) {
				return;
			}
			if ( self::is_preview_page() ) {
				if ( self::$shot ) {
					echo '<style id="dh-fp-shot">#chewyPopup,.brxe-' . esc_attr( self::OFFER_POPUP ) . ',[id^="mv-"],[class*="mv-ad"],.adhesion,#wpadminbar{display:none!important}html{margin-top:0!important}</style>' . "\n";
					return;
				}
				$this->print_bar();
			}
			if ( 'checkout' === self::$context && self::$checkout_summary ) {
				$this->print_summary();
			}
			$this->print_beacon();
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] footer: ' . $e->getMessage() );
		}
	}

	private function print_bar() {
		$pid   = self::$pid;
		$pages = self::$pages;
		$urls  = self::urls( $pid, $pages );
		$v     = self::$tag;
		$with  = function ( $url ) use ( $v ) {
			return $v ? add_query_arg( 'v', $v, $url ) : $url;
		};
		$links = array();
		if ( $urls['town'] ) {
			$links['town'] = array( $pages['town'] . ' page', $urls['town'] );
		}
		$links['home'] = array( 'Home page', $urls['home'] );
		if ( $urls['state'] ) {
			$links['state'] = array( $pages['state_name'] . ' page', $urls['state'] );
		}
		$links['profile'] = array( 'Your profile', $urls['profile'] );
		$taken = self::town_taken( $pid, $pages );

		$nav = '';
		foreach ( $links as $key => $link ) {
			$current = $key === self::$context;
			$nav    .= '<a class="dh-fp-link' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( $with( $link[1] ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $link[0] ) . '</a>';
		}
		$cta = $taken
			? '<p class="dh-fp-taken-note">That Featured spot was just taken.</p>'
			: '<a class="dh-fp-cta" href="' . esc_url( $with( $urls['checkout'] ) ) . '">' . esc_html( self::PRICE_LABEL ) . '</a>';
		?>
<style id="dh-fp-bar-css">
body.brx-body{padding-bottom:var(--dh-fp-h,96px)!important}
.dh-fp-bar{position:fixed;left:0;right:0;bottom:0;z-index:2147483600;background:var(--gd-blue-deep,#034c7c);color:#fff;font-family:var(--gd-font-body,Lexend,system-ui,sans-serif);box-shadow:0 -10px 28px -12px rgba(1,30,50,.55);border-top:3px solid var(--gd-yellow,#ffd64f)}
.dh-fp-bar *{box-sizing:border-box}
.dh-fp-bar__in{display:grid;grid-template-columns:minmax(0,1fr) auto;grid-template-areas:"left cta";align-items:center;gap:12px 24px;width:min(var(--gd-content,1360px),100% - 2 * var(--gd-gutter,1.25rem));margin:0 auto;padding:14px 0 calc(14px + env(safe-area-inset-bottom,0px))}
.dh-fp-bar__left{grid-area:left;display:flex;align-items:center;gap:24px;min-width:0}
.dh-fp-say{flex:0 0 auto;margin:0;font-size:1rem;font-weight:600;line-height:1.3;white-space:nowrap;color:#fff}
.dh-fp-nav{flex:1 1 auto;display:flex;gap:6px;min-width:0;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch}
.dh-fp-nav::-webkit-scrollbar{display:none}
.dh-fp-bar a.dh-fp-link{flex:0 0 auto;display:inline-flex;align-items:center;min-height:44px;padding:0 16px;border-radius:999px;color:#fff;font-size:.9375rem;font-weight:500;line-height:1;text-decoration:none;white-space:nowrap;box-shadow:inset 0 0 0 1.5px rgba(255,255,255,.35)}
.dh-fp-bar a.dh-fp-link:hover{background:rgba(255,255,255,.12)}
.dh-fp-bar a.dh-fp-link.is-current{background:#fff;color:var(--gd-blue-deep,#034c7c);font-weight:700;box-shadow:none}
.dh-fp-bar a.dh-fp-cta{grid-area:cta;display:inline-flex;align-items:center;justify-content:center;min-height:52px;margin-bottom:3px;padding:0 28px;border-radius:999px;background:var(--gd-yellow,#ffd64f);color:var(--gd-ink,#011e32);font-size:1.0625rem;font-weight:700;line-height:1.1;text-decoration:none;white-space:nowrap;box-shadow:0 3px 0 var(--gd-brass,#b38900);transition:transform .16s,box-shadow .16s,background-color .16s}
.dh-fp-bar a.dh-fp-cta:hover{background:var(--gd-yellow-light,#ffe180)}
.dh-fp-bar a.dh-fp-cta:active{transform:translateY(3px);box-shadow:0 0 0 transparent}
.dh-fp-bar a:focus-visible{outline:3px solid var(--gd-yellow,#ffd64f);outline-offset:2px}
.dh-fp-taken-note{grid-area:cta;margin:0;font-size:1rem;font-weight:600;color:var(--gd-yellow,#ffd64f);white-space:nowrap}
@media (max-width:1180px){.dh-fp-bar__left{flex-direction:column;align-items:stretch;gap:10px}}
@media (max-width:767px){
body.brx-body{padding-bottom:var(--dh-fp-h,176px)!important}
.dh-fp-bar__left{gap:12px}
.dh-fp-bar__in{grid-template-columns:minmax(0,1fr);grid-template-areas:"left" "cta";gap:12px;width:100%;padding:12px 0 calc(12px + env(safe-area-inset-bottom,0px))}
.dh-fp-say{padding:0 16px;font-size:.9375rem}
.dh-fp-nav{padding:0 16px;scroll-padding:0 16px}
.dh-fp-bar a.dh-fp-link{min-height:40px;padding:0 14px;font-size:.875rem}
.dh-fp-bar a.dh-fp-cta,.dh-fp-taken-note{margin:0 16px 3px;width:calc(100% - 32px)}
.dh-fp-taken-note{margin-bottom:0;white-space:normal}
}
</style>
<div class="dh-fp-bar" id="dh-fp-bar" role="region" aria-label="Private preview">
	<div class="dh-fp-bar__in">
		<div class="dh-fp-bar__left">
			<p class="dh-fp-say">Private preview. Only you can see it.</p>
			<nav class="dh-fp-nav" aria-label="Preview pages"><?php echo $nav; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url/esc_html above ?></nav>
		</div>
		<?php echo $cta; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url/esc_html above ?>
	</div>
</div>
<script id="dh-fp-bar-js">
(function(){
	try{
		var bar=document.getElementById('dh-fp-bar');if(!bar)return;
		function pad(){document.documentElement.style.setProperty('--dh-fp-h',(bar.offsetHeight+16)+'px');}
		pad();
		if(window.ResizeObserver){new ResizeObserver(pad).observe(bar);}else{window.addEventListener('resize',pad);}
		var cur=bar.querySelector('.dh-fp-link.is-current');
		if(cur&&cur.scrollIntoView){var nav=cur.parentNode;nav.scrollLeft=Math.max(0,cur.offsetLeft-nav.offsetLeft-16);}
		// The site's own links to the four preview pages (logo, breadcrumb, the trainer's card) keep the preview.
		var keep=<?php echo wp_json_encode( array_values( array_map( $with, array_filter( array( $urls['town'], $urls['home'], $urls['state'], $urls['profile'] ) ) ) ) ); ?>,map={};
		function key(u){var p=u.pathname.replace(/\/+$/,'');return u.host+(p||'/');}
		keep.forEach(function(s){try{map[key(new URL(s))]=s;}catch(e){}});
		function relink(){
			var as=document.querySelectorAll('a[href]');
			for(var i=0;i<as.length;i++){
				var a=as[i];if(bar.contains(a))continue;
				try{var u=new URL(a.getAttribute('href'),location.href);}catch(e){continue;}
				if(u.searchParams.has('fp'))continue;
				var to=map[key(u)];if(!to)continue;
				var n=new URL(to);n.hash=u.hash;a.setAttribute('href',n.toString());
			}
		}
		relink();document.addEventListener('DOMContentLoaded',relink);window.addEventListener('load',relink);
		<?php if ( in_array( self::$context, array( 'town', 'home', 'state' ), true ) ) : ?>
		window.addEventListener('load',function(){
			var band=document.querySelector('<?php echo esc_js( self::SHOT_SELECTOR ); ?>');if(!band)return;
			var head=document.getElementById('brx-header'),hp=head?getComputedStyle(head).position:'',top=(head&&(hp==='sticky'||hp==='fixed')?head.offsetHeight:0)+16;
			var r=band.getBoundingClientRect(),bottom=window.innerHeight-bar.offsetHeight-16,by=0;
			if(r.top<top){by=r.top-top;}else if(r.bottom>bottom){by=Math.min(r.bottom-bottom,r.top-top);}
			if(by){window.scrollTo({top:Math.max(0,window.pageYOffset+by),behavior:'instant'});}
		});
		<?php endif; ?>
	}catch(e){}
})();
</script>
		<?php
	}

	private function print_summary() {
		$s = self::$checkout_summary;
		?>
<style id="dh-fp-summary-css">
html.dh-fp-fold .dh-fp-collapse{display:none!important}
html.dh-fp-js.dh-fp-plus .gd2-cityfields{display:none!important}
html.dh-fp-js .gd2-gl-hero,html.dh-fp-js .gd2-gl-form-head{display:none!important}
html.dh-fp-js #checkout{padding-top:32px!important}
html.dh-fp-js .gd2-gl-form{margin-top:0!important}
html.dh-fp-js .gd2-gl-form::before{display:none!important}
@media (min-width:1101px){html.dh-fp-js .gd2-gl-form-grid{row-gap:0!important}}
@media (max-width:1100px){html.dh-fp-js .gd2-gl-panel--quiet{display:none!important}html.dh-fp-js .gd2-gl-rail{order:1!important}html.dh-fp-js #checkout{padding-top:20px!important}}
html.dh-fp-oneplan .gd2-planfield .ff-el-form-check:not(.dh-fp-chosen){display:none!important}
html.dh-fp-oneplan .gd2-planfield .ff-el-input--content{grid-template-columns:minmax(0,1fr)!important}
.dh-fp-allplans{display:none;margin:10px 0 0;padding:6px 0;border:0;background:none;color:var(--gd-blue,#0572bd);font:inherit;font-size:.9375rem;font-weight:600;text-decoration:underline;cursor:pointer}
html.dh-fp-oneplan .dh-fp-allplans{display:inline-block}
.dh-fp-summary{position:relative;display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 20px;padding:14px 16px;border:1px solid var(--gd-line,#dce0e5);border-radius:12px;background:var(--gd-mist,#ebf7fe);font-size:1rem;line-height:1.4;color:var(--gd-ink,#011e32)}
.dh-fp-summary__who{min-width:0}
.dh-fp-summary__biz{font-weight:700}
.dh-fp-summary__mail{white-space:nowrap}
.dh-fp-summary__edit{flex:0 0 auto;padding:6px 4px;border:0;background:none;color:var(--gd-blue,#0572bd);font:inherit;font-weight:600;text-decoration:underline;cursor:pointer}
.dh-fp-summary.is-stacked{display:block}
.dh-fp-summary.is-stacked .dh-fp-summary__biz{display:block;padding-right:44px}
.dh-fp-summary.is-stacked .dh-fp-summary__sep{display:none}
.dh-fp-summary.is-stacked .dh-fp-summary__mail{display:block;margin-top:2px;overflow-x:auto;scrollbar-width:none}
.dh-fp-summary__mail::-webkit-scrollbar{display:none}
.dh-fp-summary.is-stacked .dh-fp-summary__edit{position:absolute;top:8px;right:12px}
@media (max-width:599px){
.dh-fp-summary{padding:12px 14px}
.dh-fp-summary.is-stacked .dh-fp-summary__mail{font-size:.8125rem}
.dh-fp-summary.is-stacked .dh-fp-summary__edit{top:6px;right:10px}
}
</style>
<script id="dh-fp-summary-js">
(function(){
	try{
		var form=document.querySelector('form[data-form_id="<?php echo (int) self::FORM_ID; ?>"],form.fluent_form_<?php echo (int) self::FORM_ID; ?>');
		if(!form)return;
		var groups=form.querySelectorAll('.dh-fp-collapse');if(!groups.length)return;
		var root=document.documentElement;root.classList.add('dh-fp-js','dh-fp-fold');
		var box=document.createElement('div');box.className='dh-fp-summary';
		var who=document.createElement('div');who.className='dh-fp-summary__who';
		function span(c,t){var e=document.createElement('span');e.className=c;e.textContent=t;return e;}
		who.appendChild(span('dh-fp-summary__biz',<?php echo wp_json_encode( $s['business'] ); ?>));
		who.appendChild(span('dh-fp-summary__sep',' · '));
		who.appendChild(span('dh-fp-summary__mail',<?php echo wp_json_encode( $s['email'] ); ?>));
		var edit=document.createElement('button');edit.type='button';edit.className='dh-fp-summary__edit';edit.textContent='Edit';
		box.appendChild(who);box.appendChild(edit);
		groups[0].parentNode.insertBefore(box,groups[0]);
		function fit(){box.classList.remove('is-stacked');var lh=parseFloat(getComputedStyle(who).lineHeight)||22;if(window.innerWidth<600||who.offsetHeight>lh*1.5)box.classList.add('is-stacked');}
		fit();window.addEventListener('resize',fit);
		function expand(){root.classList.remove('dh-fp-fold');if(box.parentNode)box.parentNode.removeChild(box);}
		edit.addEventListener('click',function(){expand();var f=form.querySelector('input[name="names[first_name]"],input[name="email"]');if(f)f.focus();});
		var mo=new MutationObserver(function(){for(var i=0;i<groups.length;i++){if(groups[i].classList.contains('ff-el-is-error')||groups[i].querySelector('.error,.text-danger')){expand();mo.disconnect();return;}}});
		for(var i=0;i<groups.length;i++){mo.observe(groups[i],{attributes:true,childList:true,subtree:true});}
		if(window.jQuery){window.jQuery(form).on('fluentform_submission_failed',expand);}
		function plan(){var r=form.querySelector('input[name="plan"]:checked');var v=r?String(r.value):'';root.classList.toggle('dh-fp-plus',v==='0'||v==='1');}
		plan();form.addEventListener('change',function(e){if(e.target&&e.target.name==='plan')plan();});
		var picked=form.querySelector('.gd2-planfield input[name="plan"]:checked'),list=form.querySelector('.gd2-planfield .ff-el-input--content');
		var item=picked&&picked.closest?picked.closest('.ff-el-form-check'):null;
		if(item&&list){
			item.classList.add('dh-fp-chosen');
			var all=document.createElement('button');all.type='button';all.className='dh-fp-allplans';all.textContent='See all plans';
			list.parentNode.insertBefore(all,list.nextSibling);
			all.addEventListener('click',function(){root.classList.remove('dh-fp-oneplan');all.parentNode.removeChild(all);});
			root.classList.add('dh-fp-oneplan');
		}
	}catch(e){document.documentElement.classList.remove('dh-fp-js','dh-fp-fold','dh-fp-oneplan');}
})();
</script>
		<?php
	}

	/** View beacon + GA4 / AnalyticsWP events, only with a v tag, never for admins or picture mode. */
	private function print_beacon() {
		// The tag never names the analytics plugin in one word: Perfmatters holds any script that does until the visitor taps or scrolls.
		if ( ! self::$tag || self::$shot || current_user_can( 'manage_options' ) ) {
			return;
		}
		$event = 'checkout' === self::$context ? 'featured_checkout_view' : 'featured_preview_view';
		$data  = array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'fp'    => self::token( self::$pid ),
			'v'     => self::$tag,
			'page'  => self::$context,
			'event' => $event,
		);
		?>
<script id="dh-fp-beacon">
(function(){
	var d=<?php echo wp_json_encode( $data ); ?>,sent=false;
	function send(){
		if(sent||document.visibilityState!=='visible'||navigator.webdriver)return;sent=true;
		try{var f=new FormData();f.append('action','dh_fp_view');f.append('fp',d.fp);f.append('v',d.v);f.append('page',d.page);
			if(navigator.sendBeacon){navigator.sendBeacon(d.ajax,f);}else{fetch(d.ajax,{method:'POST',body:f,credentials:'same-origin',keepalive:true});}}catch(e){}
		var props={tag:d.v,page_type:d.page};
		try{window.dataLayer=window.dataLayer||[];var g=window.gtag||function(){window.dataLayer.push(arguments);};g('event',d.event,props);}catch(e){}
		try{var aw=window['Analytics'+'WP'];if(aw&&typeof aw.event==='function'){aw.event(d.event,props);}}catch(e){}
	}
	function later(){setTimeout(send,1200);}
	if(document.readyState==='complete'){later();}else{window.addEventListener('load',later);}
	document.addEventListener('visibilitychange',function(){if(document.visibilityState==='visible')later();});
})();
</script>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Tracking
	 * ---------------------------------------------------------------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'dh_featured_preview_views';
	}

	public static function maybe_install() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			at datetime NOT NULL,
			pid bigint(20) unsigned NOT NULL,
			tag varchar(16) NOT NULL,
			page varchar(16) NOT NULL,
			PRIMARY KEY  (id),
			KEY tag_at (tag,at),
			KEY pid (pid)
		) {$charset};" );
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	public static function is_bot( $ua = null ) {
		$ua = null === $ua ? ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '' ) : (string) $ua;
		return '' === trim( $ua ) || (bool) preg_match( self::BOT_UA, $ua );
	}

	public function ajax_view() {
		try {
			$pid  = self::pid_from_token( isset( $_POST['fp'] ) ? sanitize_text_field( wp_unslash( $_POST['fp'] ) ) : '' );
			$tag  = self::tag_from( isset( $_POST['v'] ) ? wp_unslash( $_POST['v'] ) : '' );
			$page = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : '';
			if ( $pid && $tag && in_array( $page, array( 'town', 'home', 'state', 'profile', 'checkout' ), true ) && ! self::is_bot() && ! current_user_can( 'manage_options' ) ) {
				self::log_view( $pid, $tag, $page );
			}
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] ajax_view: ' . $e->getMessage() );
		}
		status_header( 204 );
		exit;
	}

	public static function log_view( $pid, $tag, $page ) {
		global $wpdb;
		self::maybe_install();
		$now   = current_time( 'mysql', true );
		$table = self::table();
		// The same page reported twice within 30 seconds is one view.
		$dupe = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE pid = %d AND tag = %s AND page = %s AND at > DATE_SUB(%s, INTERVAL 30 SECOND) LIMIT 1", (int) $pid, $tag, $page, $now ) );
		if ( $dupe ) {
			return false;
		}
		return (bool) $wpdb->insert( $table, array( 'at' => $now, 'pid' => (int) $pid, 'tag' => $tag, 'page' => $page ), array( '%s', '%d', '%s', '%s' ) );
	}

	/**
	 * Per tag: trainers who opened a preview page, preview page views, payment page views, and
	 * paid Form 9 entries whose source URL carries v=<tag>.
	 */
	public static function stats( $days = 0 ) {
		global $wpdb;
		self::maybe_install();
		$table = self::table();
		$since = $days > 0 ? gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS ) : '1970-01-01 00:00:00';
		$out   = array();
		foreach ( array( 'a', 'b', 'jan', 'num' ) as $t ) {
			$out[ $t ] = array( 'trainers_opened_preview' => 0, 'preview_views' => 0, 'payment_page_views' => 0, 'paid' => 0 );
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT tag,
			        COUNT(DISTINCT CASE WHEN page <> 'checkout' THEN pid END) AS trainers,
			        SUM(page <> 'checkout') AS views,
			        SUM(page = 'checkout') AS checkout
			 FROM {$table} WHERE at >= %s GROUP BY tag",
			$since
		) );
		foreach ( (array) $rows as $r ) {
			$out[ $r->tag ] = array( 'trainers_opened_preview' => (int) $r->trainers, 'preview_views' => (int) $r->views, 'payment_page_views' => (int) $r->checkout, 'paid' => 0 );
		}
		$local_since = $days > 0 ? get_date_from_gmt( $since ) : '1970-01-01 00:00:00';
		$subs = $wpdb->get_results( $wpdb->prepare(
			"SELECT source_url FROM {$wpdb->prefix}fluentform_submissions WHERE form_id = %d AND payment_status = 'paid' AND created_at >= %s",
			self::FORM_ID,
			$local_since
		) );
		foreach ( (array) $subs as $s ) {
			$q = wp_parse_url( (string) $s->source_url, PHP_URL_QUERY );
			if ( ! $q ) {
				continue;
			}
			parse_str( $q, $args );
			$t = isset( $args['v'] ) ? self::tag_from( $args['v'] ) : '';
			if ( ! $t ) {
				continue;
			}
			if ( ! isset( $out[ $t ] ) ) {
				$out[ $t ] = array( 'trainers_opened_preview' => 0, 'preview_views' => 0, 'payment_page_views' => 0, 'paid' => 0 );
			}
			$out[ $t ]['paid']++;
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Unsubscribe: /?fp_unsub=<pid>-<key>
	 * ---------------------------------------------------------------- */

	public function maybe_unsubscribe() {
		if ( is_admin() || empty( $_REQUEST['fp_unsub'] ) ) {
			return;
		}
		try {
			$pid = self::pid_from_token( sanitize_text_field( wp_unslash( $_REQUEST['fp_unsub'] ) ) );
			if ( ! $pid ) {
				return;
			}
			do_action( 'litespeed_control_set_nocache', 'dh featured unsubscribe' );
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			// Link scanners in mail systems open every link; only a person or a one-click POST unsubscribes.
			$post = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' );
			if ( ( $post || ! self::is_bot() ) && ! get_post_meta( $pid, self::META_UNSUB, true ) ) {
				update_post_meta( $pid, self::META_UNSUB, current_time( 'mysql' ) );
			}
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Content-Type: text/html; charset=UTF-8' );
			status_header( 200 );
			echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Goody Doggy</title></head>'
				. '<body style="margin:0;font-family:Lexend,system-ui,sans-serif;background:#ebf7fe;color:#011e32">'
				. '<p style="margin:0;padding:48px 20px;text-align:center;font-size:1.25rem;font-weight:600;color:#034c7c">You are unsubscribed.</p>'
				. '</body></html>';
			exit;
		} catch ( \Throwable $e ) {
			error_log( '[DH Featured Preview] unsubscribe: ' . $e->getMessage() );
		}
	}

	/* ------------------------------------------------------------------
	 * Badge for the emails
	 * ---------------------------------------------------------------- */

	/**
	 * The best badge the profile earned (goodydoggy-profile followup-email rule): labels rank
	 * #1 Ranked, Top 3, Top 5, Top 10, Top 25, Featured, Recognized; state beats city on a tie.
	 * City and state count only when the profile is eligible for them, the same badges the
	 * profile page offers to copy. Null when badges are hidden.
	 */
	public static function badge( $pid, $pages = null ) {
		if ( ! class_exists( 'DH_Profile_Badges' ) || DH_Profile_Badges::badges_hidden( $pid ) ) {
			return null;
		}
		$b = DH_Profile_Badges::instance();
		if ( ! $b ) {
			return null;
		}
		$pages    = $pages ? $pages : self::pages( $pid );
		$order    = array( '#1 Ranked', 'Top 3', 'Top 5', 'Top 10', 'Top 25', 'Featured', 'Recognized' );
		$eligible = $b->get_eligible_badges( $pid );
		$best     = null;
		foreach ( array( 'state', 'city', 'profile' ) as $type ) {
			if ( empty( $eligible[ $type ] ) ) {
				continue;
			}
			$d     = $b->get_badge_data( $pid, $type );
			$label = ( $d && ! empty( $d['rank_label'] ) ) ? $d['rank_label'] : '';
			$rank  = array_search( $label, $order, true );
			if ( false === $rank ) {
				continue;
			}
			if ( null === $best || $rank < $best['rank'] ) {
				$best = array( 'rank' => $rank, 'label' => $label, 'type' => $type );
			}
		}
		if ( ! $best ) {
			return null;
		}
		if ( 'state' === $best['type'] ) {
			$place      = $pages['state_name'];
			$place_line = $pages['state_name'];
		} else {
			$place      = $pages['town'];
			$place_line = $pages['town'] . ( $pages['state_abbr'] ? ', ' . $pages['state_abbr'] : '' );
		}
		return array(
			'label'      => $best['label'],
			'place'      => $place,
			'place_line' => $place_line,
			'image_url'  => null, // The badges module serves SVG only, and Gmail does not show SVG.
			'svg_url'    => home_url( '/badge/' . (int) $pid . '/' . $best['type'] . '.svg' ),
			'code_url'   => get_permalink( $pid ),
		);
	}

	/** Whether anyone but an admin or a bot ever opened this trainer's preview or its payment page. */
	public static function preview_opened( $pid ) {
		global $wpdb;
		self::maybe_install();
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::table() . ' WHERE pid = %d LIMIT 1', (int) $pid ) );
	}

	/** One JSON-ready record for `issue`. */
	public static function describe( $pid ) {
		$pages   = self::pages( $pid );
		$contact = get_post_meta( $pid, self::META_CONTACT, true );
		$contact = is_array( $contact ) ? $contact : array();
		return array(
			'pid'              => (int) $pid,
			'business'         => html_entity_decode( get_the_title( $pid ), ENT_QUOTES ),
			'first'            => isset( $contact['first'] ) ? (string) $contact['first'] : '',
			'town'             => $pages['town'],
			'town_term_id'     => $pages['term'] ? (int) $pages['term']->term_id : 0,
			'state_name'       => $pages['state_name'],
			'state_abbr'       => $pages['state_abbr'],
			'town_available'   => $pages['town_id'] ? ! self::town_taken( $pid, $pages ) : false,
			'already_featured' => self::real_featured( $pid ) > 0,
			'unsubscribed'     => self::is_unsubscribed( $pid ),
			'profile_url'      => $pages['profile_url'],
			'urls'             => self::urls( $pid, $pages ),
			'shot_selector'    => self::SHOT_SELECTOR,
			'badge'            => self::badge( $pid, $pages ),
			'preview_opened'   => self::preview_opened( $pid ),
		);
	}
}
