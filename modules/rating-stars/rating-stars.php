<?php
/**
 * Rating Stars
 *
 * Fills the five star icons on trainer cards and profiles to match the rating.
 * The Bricks templates print five full stars beside a span with data-rating="4.6";
 * the CSS reads that number and clips the gold, leaving gray stars behind it.
 * Printed inline so no page needs another request and no optimiser can delay it.
 * Also writes "1 Review" where the templates print the count and the word "Reviews".
 */

if (!defined('ABSPATH')) {
    exit;
}

class DH_Rating_Stars {

    public function __construct() {
        add_action('wp_head', array($this, 'print_css'), 99);
        add_filter('bricks/frontend/render_element', array($this, 'one_review'), 12, 2);
    }

    /** @param object $element Bricks element being rendered. */
    public function one_review($html, $element) {
        if (!is_string($html) || strpos($html, '1 Reviews') === false || ($element->name ?? '') !== 'text-basic') {
            return $html;
        }
        return preg_replace('/(?<![\d,.])1 Reviews\b/', '1 Review', $html);
    }

    public function print_css() {
        echo '<style id="dh-rating-stars">' . file_get_contents(DIRECTORY_HELPERS_PATH . 'modules/rating-stars/rating-stars.css') . "</style>\n"; // phpcs:ignore
    }
}
