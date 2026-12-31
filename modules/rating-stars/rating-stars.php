<?php
/**
 * Rating Stars
 *
 * Fills the five star icons on trainer cards and profiles to match the rating.
 * The Bricks templates print five full stars beside a span with data-rating="4.6";
 * the CSS reads that number and clips the gold, leaving gray stars behind it.
 * Printed inline so no page needs another request and no optimiser can delay it.
 */

if (!defined('ABSPATH')) {
    exit;
}

class DH_Rating_Stars {

    public function __construct() {
        add_action('wp_head', array($this, 'print_css'), 99);
    }

    public function print_css() {
        echo '<style id="dh-rating-stars">' . file_get_contents(DIRECTORY_HELPERS_PATH . 'modules/rating-stars/rating-stars.css') . "</style>\n"; // phpcs:ignore
    }
}
