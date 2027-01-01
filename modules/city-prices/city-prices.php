<?php
/**
 * City Prices Module
 *
 * Swaps the written price table on each city page for prices that trainers post
 * themselves. Each profile's posted prices live in the _dh_price_points post meta
 * (written by `wp directory-helpers city-prices import`); each city page's finished
 * numbers live in its _dh_city_prices post meta (written by `city-prices build`).
 * This class only renders, in the_content: the price table, the heading above it, and one FAQ answer.
 *
 * Off until the dh_city_prices_on option is '1'; ?dh_cp_preview=<key> shows it early.
 *
 * @package Directory_Helpers
 */

if (!defined('ABSPATH')) {
    exit;
}

class DH_City_Prices {

    const PROFILE_META  = '_dh_price_points';
    const CITY_META     = '_dh_city_prices';
    const OPTION        = 'dh_city_prices_on';
    const PREVIEW_PARAM = 'dh_cp_preview';

    /**
     * Services shown, in table order. min/max drop mislabeled prices.
     *
     * @return array
     */
    public static function services() {
        return array(
            'private|session'   => array('label' => 'Private lesson',             'unit' => 'per session',    'faq' => 'a private lesson', 'min' => 25,  'max' => 400),
            'group|total'       => array('label' => 'Group class',                'unit' => 'full course',    'faq' => 'a group class course', 'min' => 50,  'max' => 900),
            'package|total'     => array('label' => 'Private lesson package',     'unit' => 'full package',   'faq' => 'a private lesson package', 'min' => 150, 'max' => 5000),
            'board_train|total' => array('label' => 'Board and train',            'unit' => 'full program',   'faq' => 'a board and train program', 'min' => 500, 'max' => 12000),
            'consult|session'   => array('label' => 'Evaluation or consultation', 'unit' => 'per visit',      'faq' => 'an evaluation', 'min' => 20,  'max' => 400),
        );
    }

    public function __construct() {
        add_filter('the_content', array($this, 'swap_prices'), 12);
        add_action('template_redirect', array($this, 'no_cache_preview'), 0);
        add_action('wp_head', array($this, 'print_style'));
        add_filter('bricks/frontend/render_element', array($this, 'profile_price_link'), 10, 2);
    }

    // The Pricing Summary text element in the live profile template (Profiles - Field Kit 143319).
    const PROFILE_PRICING_ELEMENT = 'gajfvu';

    /**
     * Profiles: a line under the trainer's posted prices to the same state on Dog Training Cost.
     */
    public function profile_price_link($html, $element) {
        if (!isset($element->id) || $element->id !== self::PROFILE_PRICING_ELEMENT || trim((string) $html) === '' || !is_singular('profile')) {
            return $html;
        }
        if ((function_exists('bricks_is_builder') && bricks_is_builder()) || (function_exists('bricks_is_builder_call') && bricks_is_builder_call())) {
            return $html;
        }
        $line = $this->state_link(get_queried_object_id(), 'Compare with dog training prices across %s', 'dh-price-compare');
        $pos  = strrpos($html, '</div>');
        return ($line === '' || $pos === false) ? $html : substr_replace($html, $line, $pos, 0);
    }

    public static function preview_key() {
        return substr(wp_hash('dh_city_prices_preview'), 0, 16);
    }

    public static function is_preview() {
        $given = isset($_GET[self::PREVIEW_PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PREVIEW_PARAM])) : '';
        return $given !== '' && hash_equals(self::preview_key(), $given);
    }

    public static function is_on() {
        return get_option(self::OPTION) === '1' || self::is_preview();
    }

    public function no_cache_preview() {
        if (!self::is_preview()) {
            return;
        }
        do_action('litespeed_control_set_nocache', 'city prices preview');
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    /**
     * "$1,250" style money, no cents unless the price has them.
     */
    public static function money($n) {
        $n = (float) $n;
        return '$' . number_format($n, (floor($n) == $n) ? 0 : 2);
    }

    public static function range_text($lo, $hi) {
        return ((float) $lo === (float) $hi) ? self::money($lo) : self::money($lo) . ' to ' . self::money($hi);
    }

    private static function trainers($n) {
        return (int) $n . ((int) $n === 1 ? ' trainer' : ' trainers');
    }

    /**
     * the_content: replace the one price table, the heading above it, and the one price FAQ answer.
     */
    public function swap_prices($content) {
        if (get_post_type() !== 'city-listing' || !self::is_on()) {
            return $content;
        }
        $post_id = get_the_ID();
        $data    = json_decode((string) get_post_meta($post_id, self::CITY_META, true), true);
        if (empty($data['rows'])) {
            return $content;
        }
        $city = DH_Taxonomy_Helpers::get_city_name($post_id);
        if (!$city) {
            return $content;
        }

        $table = $this->table_html($data, $city);
        $count = 0;
        $content = preg_replace_callback('/<table\b.*?<\/table>/s', function () use ($table) {
            return $table;
        }, $content, 1, $count);
        if (!$count) {
            return $content;
        }
        $content = self::swap_cost_heading($content, self::cost_heading($data, $city));

        $answer = $this->faq_answer($data, $city);
        if ($answer !== '') {
            $content = preg_replace_callback(
                '/(<h3[^>]*>\s*How much does in-home dog training cost[^<]*<\/h3>)(.*?)(?=<h[1-6]\b|\z)/s',
                function ($m) use ($answer) {
                    return $m[1] . "\n<p>" . $answer . "</p>\n";
                },
                $content,
                1
            );
        }
        return $content;
    }

    /**
     * Cost heading that names whose prices the table shows, e.g. "What Dog Training Costs in
     * Leander: Real Prices From 3 Local Trainers".
     */
    public static function cost_heading($data, $city) {
        $n = isset($data['local_n']) ? (int) $data['local_n'] : 0;
        if ($n > 0) {
            return sprintf('What Dog Training Costs in %s: Real Prices From %s', $city, $n === 1 ? '1 Local Trainer' : $n . ' Local Trainers');
        }
        $from = $data['scope'] === 'radius' ? 'Nearby Trainers' : 'Trainers ' . ucfirst($data['region_label']);
        return sprintf('What Dog Training Costs Near %s: Real Prices From %s', $city, $from);
    }

    /**
     * Put $heading in the last h2 to h4 before the price table, when that heading is about cost.
     */
    public static function swap_cost_heading($content, $heading) {
        $table = strpos($content, '<div class="dh-city-prices">');
        if ($table === false || !preg_match_all('/(<h([2-4])\b[^>]*>)(.*?)<\/h\2>/s', substr($content, 0, $table), $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $content;
        }
        $last = end($m);
        $text = wp_strip_all_tags($last[3][0]);
        if (!preg_match('/cost|pric|pay/i', $text) || strpos($text, '?') !== false) {
            return $content;
        }
        return substr_replace($content, esc_html($heading), $last[3][1], strlen($last[3][0]));
    }

    private function table_html($data, $city) {
        $services  = self::services();
        $has_local = !empty($data['local_n']);
        $near      = esc_html($data['region_label']);
        $city_h    = esc_html($city);

        $html  = '<div class="dh-city-prices">';
        $html .= '<table class="dh-city-prices__table"><thead><tr><th>Service</th>';
        if ($has_local) {
            $html .= '<th>' . $city_h . ' trainers</th>';
        }
        $html .= '<th>Trainers ' . $near . '</th></tr></thead><tbody>';
        foreach ($data['rows'] as $row) {
            if (!isset($services[$row['key']])) {
                continue;
            }
            $svc   = $services[$row['key']];
            $html .= '<tr><td>' . esc_html($svc['label']) . ' <span class="dh-city-prices__unit">' . esc_html($svc['unit']) . '</span></td>';
            if ($has_local) {
                $html .= '<td>' . (empty($row['local'])
                    ? '<span class="dh-city-prices__none">None posted</span>'
                    : esc_html(self::range_text($row['local'][0], $row['local'][1])) . ' <span class="dh-city-prices__n">' . esc_html(self::trainers($row['local'][2])) . '</span>') . '</td>';
            }
            $html .= '<td>' . (empty($row['region'])
                ? '<span class="dh-city-prices__none">Too few posted</span>'
                : esc_html(self::range_text($row['region'][0], $row['region'][1])) . ' <span class="dh-city-prices__n">' . esc_html(self::trainers($row['region'][2])) . '</span>') . '</td></tr>';
        }
        $html .= '</tbody></table>';

        if ($has_local) {
            $n    = (int) $data['local_n'];
            $note = 'These prices come from ' . $n . ' real ' . ($n === 1 ? 'trainer' : 'trainers') . ' in ' . $city_h . '. For richer info, we are also showing what most trainers in our directory charge ' . $near . '.';
        } else {
            $note = 'We have not found posted prices from ' . $city_h . ' trainers yet, so this shows what most trainers ' . $near . ' charge, taken from the prices on their own websites.';
        }
        $html .= '<p class="dh-city-prices__note">' . $note . '</p>';

        $html .= $this->state_link(get_the_ID());

        $items_html = '';
        if (!empty($data['examples'])) {
            foreach ($data['examples'] as $ex) {
                $url = get_permalink((int) $ex['id']);
                if (!$url || get_post_status((int) $ex['id']) !== 'publish' || DH_Profile_Status_Notice::is_closed_status(get_post_meta((int) $ex['id'], 'gbp_status', true))) {
                    continue;
                }
                $lines = '';
                foreach ($ex['items'] as $it) {
                    if (isset($services[$it[0]])) {
                        $lines .= '<span class="dh-city-prices__ex">' . esc_html($services[$it[0]]['label'] . ': ' . self::range_text($it[1], $it[2])) . '</span>';
                    }
                }
                if ($lines !== '') {
                    $items_html .= '<li><a href="' . esc_url($url) . '">' . esc_html(get_the_title((int) $ex['id'])) . '</a>' . $lines . '</li>';
                }
            }
        }
        if ($items_html !== '') {
            $html .= '<p class="dh-city-prices__lead"><strong>Prices from ' . $city_h . ' trainers</strong></p>';
            $html .= '<ul class="dh-city-prices__examples">' . $items_html . '</ul>';
        }
        return $html . '</div>';
    }

    /**
     * One line to the Dog Training Cost page, opened on this city's state.
     */
    private function state_link($post_id, $label = 'See dog training prices across %s', $class = 'dh-city-prices__more') {
        $page = get_page_by_path('dog-training-cost');
        if (!$page || $page->post_status !== 'publish') {
            return '';
        }
        $term = DH_Taxonomy_Helpers::get_primary_state_term($post_id);
        if (!$term) {
            // City pages carry only an area term, whose slug ends in the state (bethesda-md).
            $areas = get_the_terms($post_id, 'area');
            if ($areas && !is_wp_error($areas) && preg_match('/-([a-z]{2})$/', $areas[0]->slug, $m)) {
                $term = get_term_by('slug', $m[1], 'state');
            }
        }
        $url  = get_permalink($page);
        if ($term && preg_match('/^[a-z]{2}$/', $term->slug)) {
            return '<p class="' . esc_attr($class) . '"><a href="' . esc_url($url . '#st-' . $term->slug) . '">' . esc_html(sprintf($label, $term->name)) . '</a></p>';
        }
        return '<p class="' . esc_attr($class) . '"><a href="' . esc_url($url) . '">See dog training prices in every state</a></p>';
    }

    private function faq_answer($data, $city) {
        $services = self::services();
        foreach (array('private|session', 'package|total') as $key) {
            foreach ($data['rows'] as $row) {
                if ($row['key'] !== $key) {
                    continue;
                }
                $what = $services[$key]['faq'];
                if (!empty($row['local']) && (int) $row['local'][2] >= 3) {
                    return esc_html($city . ' trainers who post prices charge ' . self::range_text($row['local'][0], $row['local'][1]) . ' for ' . $what . ' (' . self::trainers($row['local'][2]) . '). Ask whether travel to your home changes the price.');
                }
                if (!empty($row['region'])) {
                    return esc_html('Most trainers ' . $data['region_label'] . ' who post prices charge ' . self::range_text($row['region'][0], $row['region'][1]) . ' for ' . $what . ' (' . self::trainers($row['region'][2]) . '). Ask whether travel to your home changes the price.');
                }
            }
        }
        return '';
    }

    public function print_style() {
        if (!is_singular('city-listing') || !self::is_on()) {
            return;
        }
        echo '<style id="dh-city-prices">.dh-city-prices{margin:0 0 1.75em}.dh-city-prices table.dh-city-prices__table{margin-bottom:0}.dh-city-prices__unit,.dh-city-prices__n{display:block;font-size:.82em;opacity:.72;font-weight:400}.dh-city-prices__none{opacity:.6}.dh-city-prices p.dh-city-prices__note{font-size:.9em;margin:1.25em 0 0}.dh-city-prices p.dh-city-prices__lead{margin:1.5em 0 .6em}.dh-city-prices ul.dh-city-prices__examples{margin:0;padding-left:1.25em}.dh-city-prices ul.dh-city-prices__examples li{margin:0 0 .9em}.dh-city-prices ul.dh-city-prices__examples li:last-child{margin-bottom:0}.dh-city-prices__examples a{font-weight:600}.dh-city-prices__ex{display:block}.dh-city-prices p.dh-city-prices__more{margin:.75em 0 0;font-weight:600}</style>' . "\n";
    }
}
