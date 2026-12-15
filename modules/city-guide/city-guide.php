<?php
/**
 * City Guide Module
 *
 * The rebuilt city page guide from the city page plan
 * (https://claude.ai/artifact/8H2nzexSuybLhg7dh37zCA): facts from trainer profiles, posted prices,
 * the city's own law and park text, and links to the site's guides in place of general advice.
 * It renders over the written guide at display time; post_content is never changed.
 *
 * Shows only on a preview link (?dh_guide_preview=<key>), which is never cached or indexed.
 *
 * @package Directory_Helpers
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class DH_City_Guide
 */
class DH_City_Guide {

    const PREVIEW_PARAM   = 'dh_guide_preview';
    const INTRO_ID        = 'hpvxyq'; // Intro text on the Cities - Field Kit template (143327)
    const COMPARE_MAX     = 12;       // rows in the comparison table before it links to the full list
    const NAMES_MAX       = 6;        // names in a fact tile before it links to the full list
    const NOT_RANKED      = 99999;

    public function __construct() {
        add_action('template_redirect', array($this, 'guard_preview'), 0);
        add_filter('bricks/element/settings', array($this, 'filter_intro'), 10, 2);
        // After City Prices (12) and the photos and the Lemonade picture (20), which it moves into place.
        add_filter('the_content', array($this, 'replace_guide'), 30);
        add_action('wp_head', array($this, 'print_style'));
    }

    public static function preview_key() {
        return substr(wp_hash('dh_city_guide_preview'), 0, 16);
    }

    public static function is_on() {
        $given = isset($_GET[self::PREVIEW_PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PREVIEW_PARAM])) : '';
        return $given !== '' && hash_equals(self::preview_key(), $given);
    }

    /**
     * Preview pages stay out of every cache and every search engine.
     */
    public function guard_preview() {
        if (!self::is_on()) {
            return;
        }
        do_action('litespeed_control_set_nocache', 'city guide preview');
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
    }

    /**
     * Open, published trainers in the city, best ranked first.
     *
     * @param int $post_id City listing ID
     * @return array
     */
    private static function trainers($post_id) {
        static $cache = array();
        if (isset($cache[$post_id])) {
            return $cache[$post_id];
        }
        $terms = get_the_terms($post_id, 'area');
        if (empty($terms) || is_wp_error($terms)) {
            return $cache[$post_id] = array();
        }
        $posts = get_posts(array(
            'post_type'      => 'profile',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
            'tax_query'      => array(array('taxonomy' => 'area', 'field' => 'term_id', 'terms' => $terms[0]->term_id)),
        ));
        $out = array();
        foreach ($posts as $p) {
            if (get_post_meta($p->ID, 'gbp_status', true) === 'closed_forever') {
                continue;
            }
            $certs = array();
            foreach ((array) get_post_meta($p->ID, 'certifications', true) as $c) {
                if ($c !== '' && $c !== 'Other') {
                    $certs[] = $c;
                }
            }
            $rank  = (int) get_post_meta($p->ID, 'city_rank', true);
            $out[] = array(
                'name'    => get_the_title($p),
                'url'     => get_permalink($p),
                'rating'  => (float) get_post_meta($p->ID, 'rating_value', true),
                'votes'   => (int) get_post_meta($p->ID, 'rating_votes_count', true),
                'rank'    => $rank > 0 ? $rank : self::NOT_RANKED,
                'types'   => array_filter((array) get_post_meta($p->ID, 'service_types', true)),
                'certs'   => $certs,
                'insured' => (bool) get_post_meta($p->ID, 'insurance', true),
                'consult' => (bool) get_post_meta($p->ID, 'free_consult', true),
            );
        }
        usort($out, function ($a, $b) {
            return array($a['rank'], $a['name']) <=> array($b['rank'], $b['name']);
        });
        return $cache[$post_id] = $out;
    }

    private static function totals($trainers) {
        $rated = array_filter($trainers, function ($t) {
            return $t['votes'] > 0 && $t['rating'] > 0;
        });
        return array(count($rated), array_sum(array_column($rated, 'votes')));
    }

    private static function link($t) {
        return '<a href="' . esc_url($t['url']) . '">' . esc_html($t['name']) . '</a>';
    }

    private static function reviews($n) {
        return number_format_i18n($n) . ($n === 1 ? ' review' : ' reviews');
    }

    /**
     * The line under the page heading: the answer first.
     */
    public function filter_intro($settings, $element) {
        if (!isset($element->id) || $element->id !== self::INTRO_ID || !is_singular('city-listing') || !self::is_on()) {
            return $settings;
        }
        $post     = get_queried_object();
        $trainers = self::trainers($post->ID);
        list($rated, $votes) = self::totals($trainers);
        if (count($trainers) < 2 || !$rated) {
            return $settings;
        }
        $settings['text'] = sprintf(
            '<p>%d dog trainers in %s, ranked by Google rating and number of reviews. Compare %s, what each trainer offers, and the prices they post.</p>',
            count($trainers),
            esc_html($post->post_title),
            esc_html(self::reviews($votes))
        );
        return $settings;
    }

    public function replace_guide($content) {
        if (get_post_type() !== 'city-listing' || !is_singular('city-listing') || !self::is_on()) {
            return $content;
        }
        $post_id  = get_the_ID();
        $city     = DH_Taxonomy_Helpers::get_city_name($post_id);
        $trainers = self::trainers($post_id);
        if (!$city || !$trainers) {
            return $content;
        }
        $photos = array();
        $written = preg_replace_callback('/<img\b[^>]*\bwp-image-\d+[^>]*>/', function ($m) use (&$photos) {
            $photos[] = '<figure class="dh-cg__photo">' . $m[0] . '</figure>';
            return '';
        }, $content);
        $ad = '';
        $written = preg_replace_callback('/<figure class="gd2-guide-lemonade".*?<\/figure>/s', function ($m) use (&$ad) {
            $ad = '<div class="dh-cg__ad">' . $m[0] . '<p>Sponsored</p></div>';
            return '';
        }, $written);
        $written = preg_replace('/<p>\s*<\/p>/', '', $written);
        $cost    = preg_match('/<div class="dh-city-prices">.*?<\/div>/s', $written, $m) ? $m[0] : '';
        $prices  = $cost === '' ? array() : json_decode((string) get_post_meta($post_id, DH_City_Prices::CITY_META, true), true);

        // The sections after the sidebar ends use its space too; a long trainer table clears it sooner.
        $wide = count($trainers) >= 8 ? 'dh-cg--wide-cost' : 'dh-cg--wide-local';

        return '<div class="dh-cg ' . $wide . '">'
            . $this->compare($trainers, $city)
            . $this->facts($trainers, $city)
            . ($cost === '' ? '' : '<div id="cost" class="dh-cg__sec is-cost"><div class="dh-cg__cost"><h2>' . esc_html(DH_City_Prices::cost_heading($prices, $city)) . '</h2>' . $cost . '</div></div>')
            . $this->local($written, $city, array($ad, (string) array_shift($photos)))
            . $this->guides()
            . $this->questions($trainers, $written, $prices, $city, (string) array_shift($photos))
            . '</div>';
    }

    private function compare($trainers, $city) {
        $types = array(
            'private' => 'Private lessons',
            'group'   => 'Group classes',
            'home'    => 'In-home',
            'board'   => 'Board and train',
            'day'     => 'Day training',
            'video'   => 'Video calls',
        );
        $n = count($trainers);
        list($rated, $votes) = self::totals($trainers);
        $yes = '<svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true"><path d="M4 10.5l4 4 8-9" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

        $html  = '<div class="dh-cg__sec is-compare"><div class="dh-cg__compare"><h2>' . esc_html($n === 1 ? 'The Dog Trainer in ' . $city : sprintf('Compare %d Dog Trainers in %s', $n, $city)) . '</h2>';
        $first = $trainers[0];
        if ($rated > 1) {
            $html .= '<p>' . esc_html($rated === $n ? 'All ' . $n . ' have Google reviews' : sprintf('%d of the %d have Google reviews', $rated, $n))
                . esc_html(sprintf(', %s in all. ', number_format_i18n($votes)))
                . self::link($first) . esc_html(sprintf(' ranks first with %s stars from %s.', number_format($first['rating'], 1), self::reviews($first['votes'])))
                . ' <a href="' . esc_url(home_url('/how-we-rank/')) . '">See how we rank trainers</a>.</p>';
        }
        $html .= '<table class="dh-cg__table"><thead><tr><th scope="col">Trainer</th>';
        foreach ($types as $label) {
            $html .= '<th scope="col">' . esc_html($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach (array_slice($trainers, 0, self::COMPARE_MAX) as $t) {
            $html .= '<tr><th scope="row">' . self::link($t) . '<span class="dh-cg__rating">'
                . ($t['votes'] > 0 && $t['rating'] > 0
                    ? '<b>' . number_format($t['rating'], 1) . ' stars</b> ' . esc_html(self::reviews($t['votes']))
                    : 'Not rated yet')
                . '</span></th>';
            foreach ($types as $key => $label) {
                $html .= in_array($key, $t['types'], true)
                    ? '<td class="is-yes">' . $yes . '<span>' . esc_html($label) . '</span></td>'
                    : '<td class="is-no"><i aria-hidden="true"></i><span>Not listed</span></td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        if ($n > self::COMPARE_MAX) {
            $html .= '<p><a href="#directory">' . esc_html(sprintf('See all %d dog trainers in %s', $n, $city)) . '</a></p>';
        }
        return $html . '</div></div>';
    }

    /**
     * How many trainers are certified, insured, or offer a free consultation, by name.
     */
    private function facts($trainers, $city) {
        $n     = count($trainers);
        $tiles = array(
            array('certs', 'name a certification'),
            array('insured', 'say they are insured'),
            array('consult', 'offer a free consultation'),
        );
        $html = '';
        foreach ($tiles as $tile) {
            $has = array_values(array_filter($trainers, function ($t) use ($tile) {
                return !empty($t[$tile[0]]);
            }));
            $html .= '<div class="dh-cg__tile"><h3><b>' . esc_html(sprintf('%d of %d', count($has), $n)) . '</b> ' . esc_html($tile[1]) . '</h3>';
            if ($has) {
                $html .= '<ul>';
                foreach (array_slice($has, 0, self::NAMES_MAX) as $t) {
                    $html .= '<li>' . self::link($t) . ($tile[0] === 'certs' ? '<span>' . esc_html(implode(', ', $t['certs'])) . '</span>' : '') . '</li>';
                }
                $html .= '</ul>';
                if (count($has) > self::NAMES_MAX) {
                    $html .= '<p><a href="#directory">See the full list</a></p>';
                }
            }
            $html .= '</div>';
        }
        return '<div class="dh-cg__sec"><div><h2>' . esc_html('Certified and Insured Dog Trainers in ' . $city) . '</h2><div class="dh-cg__tiles">' . $html . '</div>'
            . '<p class="dh-cg__note">These come from each trainer’s Goody Doggy profile. Ask to see proof before you book.</p></div></div>';
    }

    /**
     * One section of the written guide, by a pattern its h2 matches.
     */
    private static function written_section($written, $pattern) {
        foreach (preg_split('/(?=<h2\b)/', $written) as $part) {
            if (preg_match('/^<h2\b[^>]*>(.*?)<\/h2>(.*)$/s', $part, $m) && preg_match($pattern, wp_strip_all_tags($m[1]))) {
                return trim($m[2]);
            }
        }
        return '';
    }

    /**
     * The city's own law and park text, word for word, without the section's opening line, with a
     * picture beside each.
     *
     * @param string[] $beside Picture HTML for the law and park sections
     */
    private function local($written, $city, $beside) {
        $html = '';
        foreach (array(
            array('/\blaws?\b|permit|leash|ordinance/i', 'Leash, License, and Vaccine Rules in ' . $city),
            array('/resource|\bparks?\b/i', 'Dog Parks and Local Help Near ' . $city),
        ) as $i => $s) {
            $text = self::written_section($written, $s[0]);
            if ($text === '') {
                continue;
            }
            $text = preg_replace('/^<p>(?!\s*<strong>).*?<\/p>\s*(?=<p>\s*<strong>)/s', '', $text);
            $html .= '<div class="dh-cg__sec is-local"><div class="dh-cg__local"><h2>' . esc_html($s[1]) . '</h2><div class="' . ($beside[$i] !== '' ? 'dh-cg__beside' : 'dh-cg__cols') . '"><div>' . $text . '</div>' . $beside[$i] . '</div></div></div>';
        }
        return $html;
    }

    private function guides() {
        $rows = array(
            array('/dog-trainer-questions/how-to-choose-a-dog-trainer/', 'How to choose a dog trainer', 'What to look for, and what should make you walk away.'),
            array('/dog-trainer-questions/questions-to-ask-a-dog-trainer/', 'Questions to ask before you hire', 'What to ask on the first call, and what a good answer sounds like.'),
            array('/dog-trainer-certifications/', 'What the certification letters mean', 'CPDT-KA, KPA-CTP, and the rest, in plain words.'),
            array('/dog-training-cost/', 'What dog training costs in every state', 'Prices that trainers post themselves.'),
        );
        $html = '';
        foreach ($rows as $r) {
            $html .= '<li><a href="' . esc_url(home_url($r[0])) . '"><b>' . esc_html($r[1]) . '</b><span>' . esc_html($r[2]) . '</span></a>'
                . '<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><path d="M4 10h12M11 5l5 5-5 5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></li>';
        }
        return '<div class="dh-cg__sec is-split"><div class="dh-cg__split"><h2>Before You Hire a Trainer</h2><ul class="dh-cg__guides">' . $html . '</ul></div></div>';
    }

    private function questions($trainers, $written, $prices, $city, $photo) {
        $qa    = array();
        $first = $trainers[0];
        if ($first['votes'] > 0 && count($trainers) > 1) {
            $qa[] = array(
                'Who is the top-ranked dog trainer in ' . $city . '?',
                self::link($first) . esc_html(sprintf(' ranks first on Goody Doggy, with %s stars from %s on Google.', number_format($first['rating'], 1), self::reviews($first['votes']))),
            );
        }
        $cost = self::cost_answer($prices);
        if ($cost !== '') {
            $qa[] = array('How much do dog trainers charge near ' . $city . '?', $cost);
        }
        foreach (array('home' => 'Who offers in-home dog training in %s?', 'board' => 'Who offers board and train in %s?') as $type => $q) {
            $has = array_values(array_filter($trainers, function ($t) use ($type) {
                return in_array($type, $t['types'], true);
            }));
            if ($has) {
                $names = array_map(array(__CLASS__, 'link'), array_slice($has, 0, self::NAMES_MAX));
                $more  = count($has) - count($names);
                if ($more > 0) {
                    $names[] = '<a href="#directory">' . $more . ' more</a>';
                }
                $qa[] = array(sprintf($q, $city), self::sentence_list($names) . '.');
            }
        }
        foreach (array('/leash law/i', '/dog license/i') as $pattern) {
            if (preg_match_all('/<h3\b[^>]*>(.*?)<\/h3>(.*?)(?=<h[1-6]\b|<hr|\z)/s', $written, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    if (preg_match($pattern, $x[1])) {
                        $qa[] = array(wp_strip_all_tags($x[1]), trim($x[2]));
                        break;
                    }
                }
            }
        }
        $html = '';
        foreach ($qa as $i => $x) {
            $answer = strpos($x[1], '<p>') === 0 ? $x[1] : '<p>' . $x[1] . '</p>';
            $html  .= '<details' . ($i === 0 ? ' open' : '') . '><summary><h3>' . wptexturize(html_entity_decode($x[0], ENT_QUOTES)) . '</h3><i aria-hidden="true"></i></summary>' . $answer . '</details>';
        }
        return '<div id="faqs" class="dh-cg__sec is-split"><div class="dh-cg__split dh-cg__split--photo"><h2>' . esc_html('Questions About Dog Training in ' . $city) . '</h2>' . $photo . '<div class="dh-cg__faq">' . $html . '</div></div></div>';
    }

    private static function sentence_list($items) {
        $last = array_pop($items);
        return !$items ? $last : (count($items) === 1 ? $items[0] . ' and ' . $last : implode(', ', $items) . ', and ' . $last);
    }

    /**
     * "Most trainers within 50 miles of Leander who post prices charge $125 to $155 for a private
     * lesson and $200 to $275 for a group class course."
     */
    private static function cost_answer($prices) {
        if (empty($prices['rows'])) {
            return '';
        }
        $services = DH_City_Prices::services();
        $parts    = array();
        foreach ($prices['rows'] as $row) {
            if (in_array($row['key'], array('private|session', 'group|total', 'board_train|total'), true) && !empty($row['region'])) {
                $parts[] = DH_City_Prices::range_text($row['region'][0], $row['region'][1]) . ' for ' . $services[$row['key']]['faq'];
            }
        }
        return $parts ? esc_html('Most trainers ' . $prices['region_label'] . ' who post prices charge ' . self::sentence_list($parts) . '.') : '';
    }

    public function print_style() {
        if (!is_singular('city-listing') || !self::is_on()) {
            return;
        }
        echo '<style id="dh-city-guide">' . file_get_contents(__DIR__ . '/assets/city-guide.css') . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
}
