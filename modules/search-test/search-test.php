<?php
/**
 * Search Test Module
 *
 * The Search Plan title test (https://claude.ai/artifact/9SqcmACY6uQobSqq3oX6ZX) ran on half the
 * cities, picked by crc32(salt|area slug), from 2026-11-02 to 2026-12-15 and did not win. What
 * stays, per the city page plan (https://claude.ai/artifact/8H2nzexSuybLhg7dh37zCA):
 * - every city page gets the heading "Dog Trainers in [City], [ST]"
 * - every city page drops "(Updated for YYYY)" from its headings at display time (dh_cost_year_cleanup)
 * - non-Featured profiles of the former test cities get the "[Name] Reviews & Ratings - [City], [ST]"
 *   title (DH_SEO_Listing_Titles), so the salt option must stay
 * - every non-Featured profile gets a "Comparing trainers?" line after the profile's own sections,
 *   linking to its city page
 *
 * @package Directory_Helpers
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class DH_Search_Test
 */
class DH_Search_Test {

    const OPTION             = 'dh_search_test';       // array: status (ended), salt, started, stopped (Y-m-d)
    const CLEANUP_OPTION     = 'dh_cost_year_cleanup'; // '1' strips "(Updated for YYYY)" from city pages
    const QUEUE_OPTION       = 'dh_search_test_queue'; // array: mode, ids, pos, built
    const CITY_H1_ID         = 'kgojdx'; // H1 on the Cities - Field Kit template (143327)
    const PROFILE_SECTION_ID = 'kyyxrz'; // Profile Section on the Profiles - Field Kit template (143319)

    /**
     * Constructor
     */
    public function __construct() {
        add_filter('bricks/element/settings', array($this, 'filter_city_heading'), 10, 2);
        add_filter('bricks/frontend/render_element', array($this, 'append_city_link'), 10, 2);
        add_action('wp_head', array($this, 'print_city_link_style'));
        add_filter('the_content', array($this, 'strip_cost_year'), 20);
    }

    /**
     * 'test' or 'control' for an area slug, '' before a salt is set.
     *
     * @param string $slug Area term slug, e.g. leander-tx
     * @return string
     */
    public static function group_for_area($slug) {
        $opt = get_option(self::OPTION, array());
        if (empty($opt['salt']) || $slug === '') {
            return '';
        }
        return (crc32($opt['salt'] . '|' . $slug) % 2) ? 'test' : 'control';
    }

    /**
     * Area slug of a city-listing, or of a profile's primary area.
     *
     * @param WP_Post $post
     * @return string
     */
    public static function area_slug($post) {
        if ($post->post_type === 'city-listing') {
            $terms = get_the_terms($post->ID, 'area');
            return (!empty($terms) && !is_wp_error($terms)) ? $terms[0]->slug : '';
        }
        if ($post->post_type === 'profile') {
            $area = DH_Taxonomy_Helpers::get_primary_area_term($post->ID);
            return $area ? $area->slug : '';
        }
        return '';
    }

    /**
     * Featured Placement profiles set the ACF featured field above 0.
     *
     * @param int $post_id
     * @return bool
     */
    public static function is_featured($post_id) {
        return (int) get_post_meta($post_id, 'featured', true) > 0;
    }

    /**
     * Whether a profile was in the test: non-Featured, with its primary area in a test city.
     *
     * @param WP_Post $post
     * @return bool
     */
    public static function was_test_profile($post) {
        return $post->post_type === 'profile' && !self::is_featured($post->ID) && self::group_for_area(self::area_slug($post)) === 'test';
    }

    /**
     * Whether a profile shows the "Comparing trainers?" line: every profile but Featured
     * Placement profiles.
     *
     * @param int|WP_Post $post
     * @return bool
     */
    public static function shows_city_link($post) {
        $post = get_post($post);
        return $post && $post->post_type === 'profile' && !self::is_featured($post->ID);
    }

    /**
     * Published city-listing for an area term.
     *
     * @param int $term_id
     * @return int Post ID or 0
     */
    public static function city_for_area($term_id) {
        $ids = get_posts(array(
            'post_type'      => 'city-listing',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'tax_query'      => array(array('taxonomy' => 'area', 'field' => 'term_id', 'terms' => (int) $term_id)),
        ));
        return $ids ? (int) $ids[0] : 0;
    }

    /**
     * City pages: heading "Dog Trainers in [City], [ST]".
     *
     * @param array  $settings
     * @param object $element Bricks element instance
     * @return array
     */
    public function filter_city_heading($settings, $element) {
        if (!isset($element->id) || $element->id !== self::CITY_H1_ID || !is_singular('city-listing')) {
            return $settings;
        }
        $settings['text'] = 'Dog Trainers in ' . get_queried_object()->post_title;
        return $settings;
    }

    /**
     * Non-Featured profiles: the "Comparing trainers?" line after the Profile Section.
     *
     * @param string $html
     * @param object $element Bricks element instance
     * @return string
     */
    public function append_city_link($html, $element) {
        if (!isset($element->id) || $element->id !== self::PROFILE_SECTION_ID || !is_singular('profile')) {
            return $html;
        }
        if ((function_exists('bricks_is_builder') && bricks_is_builder()) || (function_exists('bricks_is_builder_call') && bricks_is_builder_call())) {
            return $html;
        }
        $post = get_queried_object();
        if (!self::shows_city_link($post)) {
            return $html;
        }
        $area    = DH_Taxonomy_Helpers::get_primary_area_term($post->ID);
        $city_id = $area ? self::city_for_area($area->term_id) : 0;
        if (!$city_id) {
            return $html;
        }
        $city  = get_post_field('post_title', $city_id);
        $count = (int) get_post_meta($city_id, '_profile_count', true);
        $label = $count >= 2
            ? sprintf('See all %d dog trainers in %s', $count, $city)
            : sprintf('See dog trainers in and near %s', $city);
        // brxe-text gives the link the site's in-text link style.
        return $html . sprintf(
            '<div class="gd2-root gd2-city-link"><div class="gd2-container brxe-text"><p>Comparing trainers? <a href="%s" data-gd-track="profile_to_city">%s</a></p></div></div>',
            esc_url(get_permalink($city_id)),
            esc_html($label)
        );
    }

    /**
     * Keep the line centered between the profile and the Owner's Box: a sidebar ad that ends
     * the Profile Section drops its own bottom margin, and the text rises 2px so the link's
     * underline does not make the space below look smaller.
     */
    public function print_city_link_style() {
        if (!is_singular('profile') || !self::shows_city_link(get_queried_object())) {
            return;
        }
        echo '<style id="dh-search-test">.brx-body .gd2-profile-section:has(+ .gd2-city-link) .gd2-profile-side > .gd2-sponsor:last-child{margin-bottom:0}.brx-body .gd2-city-link p{transform:translateY(-2px)}</style>' . "\n";
    }

    /**
     * Every city page: drop "(Updated for YYYY)", since the cost figures were never re-checked.
     *
     * @param string $content
     * @return string
     */
    public function strip_cost_year($content) {
        if (get_post_type() !== 'city-listing' || !get_option(self::CLEANUP_OPTION)) {
            return $content;
        }
        return preg_replace('/\s*\(Updated for \d{4}\)/', '', $content);
    }
}
