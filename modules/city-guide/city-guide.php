<?php
/**
 * City Guide Module
 *
 * The rebuilt city page guide from the city page plan
 * (https://claude.ai/artifact/8H2nzexSuybLhg7dh37zCA): facts from trainer profiles, posted prices,
 * the city's own law and park text, and links to the site's guides in place of general advice.
 * It renders over the written guide at display time; post_content is never changed.
 *
 * Shows on every city listing with the post meta _dh_city_guide = 1. A preview link
 * (?dh_guide_preview=<key>) shows it on any other city, never cached or indexed.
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
    const LIVE_META       = '_dh_city_guide';
    const INTRO_ID        = 'hpvxyq'; // Intro text on the Cities - Field Kit template (143327)
    const COMPARE_MAX     = 12;       // rows in the comparison table before it links to the full list
    const NAMES_MAX       = 6;        // names in a fact tile before it links to the full list
    const NOT_RANKED      = 99999;
    const NEAR_BELOW      = 4;        // a city with fewer trainers than this also compares nearby ones
    const NEAR_ROWS       = 6;        // rows the comparison table fills to with nearby trainers
    const NEAR_MILES      = 50;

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

    public static function is_preview() {
        $given = isset($_GET[self::PREVIEW_PARAM]) ? sanitize_text_field(wp_unslash($_GET[self::PREVIEW_PARAM])) : '';
        return $given !== '' && hash_equals(self::preview_key(), $given);
    }

    public static function is_on() {
        return self::is_preview() || get_post_meta(get_queried_object_id(), self::LIVE_META, true) === '1';
    }

    /**
     * Preview pages stay out of every cache and every search engine.
     */
    public function guard_preview() {
        if (!self::is_preview()) {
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
        $term  = DH_Taxonomy_Helpers::get_primary_area_term($post_id);
        $posts = !$term ? array() : get_posts(array(
            'post_type'      => 'profile',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
            'tax_query'      => array(array('taxonomy' => 'area', 'field' => 'term_id', 'terms' => $term->term_id)),
        ));
        $out = array_values(array_filter(array_map(array(__CLASS__, 'row'), $posts)));
        usort($out, function ($a, $b) {
            return array($a['rank'], $a['name']) <=> array($b['rank'], $b['name']);
        });
        return $cache[$post_id] = $out;
    }

    /**
     * The closest trainers outside the city, nearest first, for a city that lists only a few.
     *
     * @param int   $post_id  City listing ID
     * @param array $trainers The city's own trainers
     * @return array
     */
    private static function nearby($post_id, $trainers) {
        static $cache = array();
        if (isset($cache[$post_id])) {
            return $cache[$post_id];
        }
        $term  = DH_Taxonomy_Helpers::get_primary_area_term($post_id);
        $niche = get_the_terms($post_id, 'niche');
        $lat   = $term ? get_term_meta($term->term_id, 'latitude', true) : '';
        $lng   = $term ? get_term_meta($term->term_id, 'longitude', true) : '';
        if (count($trainers) >= self::NEAR_BELOW || !$lat || !$lng || empty($niche) || is_wp_error($niche)) {
            return $cache[$post_id] = array();
        }
        $miles = DH_Bricks_Query_Helpers::nearby_profile_distances($lat, $lng, wp_list_pluck($niche, 'term_id'), self::NEAR_MILES);
        $miles = array_diff_key($miles, array_flip(array_column($trainers, 'id')));
        asort($miles);
        $out = array();
        foreach ($miles as $id => $far) {
            $row   = self::row(get_post($id));
            $place = DH_Taxonomy_Helpers::get_city_name($id);
            if (!$row || !$place || $place === DH_Taxonomy_Helpers::get_city_name($post_id)) {
                continue;
            }
            $n            = max(1, (int) round($far));
            $row['place'] = 'in ' . $place . ', ' . $n . ($n === 1 ? ' mile' : ' miles') . ' away';
            $row['miles'] = $n;
            $out[]        = $row;
            if (count($out) + count($trainers) >= self::NEAR_ROWS) {
                break;
            }
        }
        return $cache[$post_id] = $out;
    }

    /**
     * What the guide shows about one trainer, or null when the business is closed, for good or for now.
     */
    private static function row($p) {
        if (!$p || DH_Profile_Status_Notice::is_closed_status(get_post_meta($p->ID, 'gbp_status', true))) {
            return null;
        }
        $certs = array();
        foreach ((array) get_post_meta($p->ID, 'certifications', true) as $c) {
            if ($c !== '' && $c !== 'Other') {
                $certs[] = $c;
            }
        }
        $rank = (int) get_post_meta($p->ID, 'city_rank', true);
        return array(
            'id'      => $p->ID,
            'name'    => get_the_title($p),
            'url'     => get_permalink($p),
            'place'   => '',
            'rating'  => (float) get_post_meta($p->ID, 'rating_value', true),
            'votes'   => (int) get_post_meta($p->ID, 'rating_votes_count', true),
            'rank'    => $rank > 0 ? $rank : self::NOT_RANKED,
            'types'   => array_filter((array) get_post_meta($p->ID, 'service_types', true)),
            'certs'   => $certs,
            'insured' => (bool) get_post_meta($p->ID, 'insurance', true),
            'consult' => (bool) get_post_meta($p->ID, 'free_consult', true),
        );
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
        $near = self::nearby($post->ID, $trainers);
        if (count($trainers) < 2 && $near) {
            $far   = max(array_column($near, 'miles'));
            $rest  = sprintf(' within %d %s, what each trainer offers, and the prices they post.</p>', $far, $far === 1 ? 'mile' : 'miles');
            $settings['text'] = $trainers
                ? '<p>' . esc_html($trainers[0]['name']) . ' is the one dog trainer listed in ' . esc_html($post->post_title) . '. Compare ' . count($near) . ' more' . $rest
                : '<p>No dog trainer is listed in ' . esc_html($post->post_title) . ' yet. Compare the ' . (count($near) === 1 ? 'closest one' : count($near) . ' closest') . $rest;
            return $settings;
        }
        if (count($trainers) < 2 || !$rated) {
            return $settings;
        }
        $settings['text'] = sprintf(
            '<p>%d dog trainers in %s, ranked by ratings and number of reviews. Compare %s, what each trainer offers, and the prices they post.</p>',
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
        $near     = self::nearby($post_id, $trainers);
        if (!$city) {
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

        $compare = $this->compare($trainers, $near, $city);
        $facts   = $this->facts(array_merge($trainers, $near), $near ? 'in and Near ' . $city : 'in ' . $city);
        // Sections that start below the sidebar's end use its space too. Heights are the least each
        // section measures on a desktop screen, and the sidebar's is the most, with and without its video.
        $sections = array(
            array($compare, 110 + (self::totals($trainers)[0] > 1 ? 67 : 0) + 74 * min(count($trainers), self::COMPARE_MAX) + 94 * count($near)),
            array($facts, 280),
            array($cost === '' ? '' : '<div id="cost" class="dh-cg__sec is-cost"><div class="dh-cg__cost"><h2>' . esc_html(DH_City_Prices::cost_heading($prices, $city)) . '</h2>' . $cost . '</div></div>', 480),
        );
        foreach ($this->local($written, $city, array($ad, (string) array_shift($photos))) as $local) {
            $sections[] = array($local, 240);
        }
        $sections[] = array($this->guides(), 350);
        $sections[] = array($this->questions($trainers, $near, $written, $prices, $city, (string) array_shift($photos)), 400);

        $sidebar = get_post_meta($post_id, 'video_overview', true) ? 1180 : 700;
        $top     = 0;
        $html    = '';
        foreach ($sections as $section) {
            if ($section[0] === '') {
                continue;
            }
            $html .= $top < $sidebar ? $section[0] : preg_replace('/class="dh-cg__sec/', '$0 is-wide', $section[0], 1);
            $top  += $section[1] + 48;
        }
        return '<div class="dh-cg">' . $html . '</div>';
    }

    private function compare($trainers, $near, $city) {
        if (!$trainers && !$near) {
            return '';
        }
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

        $html  = '<div class="dh-cg__sec is-compare"><div class="dh-cg__compare"><h2>' . esc_html(self::compare_heading($n, count($near), $city)) . '</h2>';
        if ($rated > 1) {
            $first = $trainers[0];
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
        foreach (array_merge(array_slice($trainers, 0, self::COMPARE_MAX), $near) as $t) {
            $html .= '<tr><th scope="row">' . self::link($t) . '<span class="dh-cg__rating">'
                . ($t['votes'] > 0 && $t['rating'] > 0
                    ? '<b>' . number_format($t['rating'], 1) . ' stars</b> ' . esc_html(self::reviews($t['votes']))
                    : 'Not rated yet')
                . ($t['place'] !== '' ? '<em>' . esc_html(ucfirst($t['place'])) . '</em>' : '')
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

    private static function compare_heading($n, $near, $city) {
        if ($n === 0) {
            return $near === 1 ? 'The Closest Dog Trainer to ' . $city : sprintf('Compare the %d Closest Dog Trainers to %s', $near, $city);
        }
        $own = $n === 1 ? 'The Dog Trainer in ' . $city : sprintf('Compare %d Dog Trainers in %s', $n, $city);
        return $near ? $own . ' and ' . $near . ' Nearby' : $own;
    }

    /**
     * How many trainers are certified, insured, or offer a free consultation, by name.
     */
    private function facts($trainers, $where) {
        $n     = count($trainers);
        $any   = false;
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
            $any   = $any || $has;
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
        if (!$any) {
            return '';
        }
        return '<div class="dh-cg__sec"><div><h2>' . esc_html('Certified and Insured Dog Trainers ' . $where) . '</h2><div class="dh-cg__tiles">' . $html . '</div>'
            . '<p class="dh-cg__note">These come from each trainer’s Goody Doggy profile. Ask to see proof before you book.</p></div></div>';
    }

    /**
     * One section of the written guide, by a pattern its heading matches. Some guides keep every
     * section under one h2, so their h3s are read next. The city name is left out of the match
     * ("Deer Park" is not a park section).
     */
    private static function written_section($written, $pattern, $city) {
        foreach (array('2', '3') as $level) {
            foreach (preg_split('/(?=<h' . $level . '\b)/', $written) as $part) {
                if (preg_match('/^<h' . $level . '\b[^>]*>(.*?)<\/h' . $level . '>(.*)$/s', $part, $m)
                    && preg_match($pattern, str_ireplace($city, '', html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES)))) {
                    return trim(preg_split('/<hr\b|<h2\b/', $m[2])[0]);
                }
            }
        }
        return '';
    }

    /**
     * Bold lead words for a rules paragraph that has none, so each rule can be found at a glance.
     * The topic a paragraph opens with names it, and a topic is named once.
     */
    private static function label_rules($html) {
        $topics = array(
            'Rabies shots'         => '/rabies|vaccinat/i',
            'Trainer insurance'    => '/\binsur|bonded/i',
            'Trainer licenses'     => '/trainer.{0,90}(licen|certif)|(licen|certif).{0,90}trainer|business licen/is',
            'Barking'              => '/\bbark|nuisance|noise/i',
            'Leash'                => '/leash|at large|restrain|under .{0,25}control/i',
            'Dog license'          => '/\blicen/i',
            'Kennels'              => '/kennel|board and train/i',
            'Lost pets and shelter' => '/lost pets|shelter|microchip|stray/i',
        );
        $used = array();
        return preg_replace_callback('/<p>(.*?)<\/p>/s', function ($m) use ($topics, &$used) {
            if (preg_match('/^\s*<(strong|b)\b/', $m[1])) {
                return $m[0];
            }
            $text = wp_strip_all_tags($m[1]);
            $lead = '';
            $at   = PHP_INT_MAX;
            foreach ($topics as $label => $pattern) {
                if (preg_match($pattern, $text, $hit, PREG_OFFSET_CAPTURE) && $hit[0][1] < $at) {
                    $lead = $label;
                    $at   = $hit[0][1];
                }
            }
            if ($lead === '' || isset($used[$lead])) {
                return $m[0];
            }
            $used[$lead] = true;
            return '<p><strong>' . $lead . ':</strong> ' . $m[1] . '</p>';
        }, $html);
    }

    /**
     * The city's own law and park text, word for word, without the section's opening line, with a
     * picture beside each.
     *
     * @param string[] $beside Picture HTML for the law and park sections
     * @return string[] One entry per section the guide has
     */
    private function local($written, $city, $beside) {
        $html = array();
        foreach (array(
            array('/\blaws?\b|permit|leash|ordinance|\brules?\b|regulation|local.*considerations/i', 'Leash, License, and Vaccine Rules in ' . $city),
            array('/resource|\bparks?\b|places to practice|\bspots\b/i', 'Dog Parks and Local Help Near ' . $city),
        ) as $i => $s) {
            $text = self::written_section($written, $s[0], $city);
            if ($text === '') {
                continue;
            }
            // The opening line goes when it only introduces the section, and stays when it states a rule.
            $states = 'unincorporated|\bdogs? must\b|requires? (?:all )?dogs\b|dogs (?:are|be) required|-foot|\bfeet\b|\bon (?:a )?leash\b|leashed|restrained';
            $open   = '/^<p>(?!\s*<strong>)(?:(?!<\/p>' . ($i === 0 ? '|' . $states : '') . ').)*<\/p>\s*';
            $text   = preg_replace($open . '(?=' . ($i === 0 ? '<p>' : '<p>\s*<strong>') . '|<ul>\s*<li>\s*<strong>)/is', '', $text);
            $text   = preg_replace('/^<p>(?:These|The following)\b[^<]*<\/p>\s*(?=\S)/', '', $text);
            if ($i === 0) {
                $text = self::label_rules($text);
            }
            $html[] = '<div class="dh-cg__sec is-local"><div class="dh-cg__local"><h2>' . esc_html($s[1]) . '</h2><div class="' . ($beside[$i] !== '' ? 'dh-cg__beside' : 'dh-cg__cols') . '"><div>' . $text . '</div>' . $beside[$i] . '</div></div></div>';
        }
        return $html;
    }

    private function guides() {
        $rows = array(
            array('/dog-trainer-questions/how-to-choose-a-dog-trainer/', 'How to choose a dog trainer', 'What to look for, and what should make you walk away.'),
            array('/dog-trainer-questions/questions-to-ask-a-dog-trainer/', 'Questions to ask before you hire', 'What to ask on the first call, and what a good answer sounds like.'),
            array('/dog-trainer-questions/which-dog-training-method/', 'Dog training methods', 'What reward-based, balanced, and e-collar training mean, and which to choose.'),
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

    private function questions($trainers, $near, $written, $prices, $city, $photo) {
        $qa    = array();
        if (count($trainers) > 1 && $trainers[0]['votes'] > 0) {
            $first = $trainers[0];
            $qa[] = array(
                'Who is the top-ranked dog trainer in ' . $city . '?',
                self::link($first) . esc_html(sprintf(' ranks first on Goody Doggy, with %s stars from %s on Google.', number_format($first['rating'], 1), self::reviews($first['votes']))),
            );
        }
        $cost = self::cost_answer($prices);
        if ($cost !== '') {
            $qa[] = array('How much do dog trainers charge near ' . $city . '?', $cost);
        }
        foreach (array('home' => 'Who offers in-home dog training %s?', 'board' => 'Who offers board and train %s?') as $type => $q) {
            $offers = function ($t) use ($type) {
                return in_array($type, $t['types'], true);
            };
            $has   = array_values(array_filter($trainers, $offers));
            $where = $has ? 'in ' : 'near ';
            $has   = $has ? $has : array_values(array_filter($near, $offers));
            if ($has) {
                $names = array_map(function ($t) {
                    return self::link($t) . ($t['place'] !== '' ? ' ' . esc_html(preg_replace('/,.*$/', '', $t['place'])) : '');
                }, array_slice($has, 0, self::NAMES_MAX));
                $more  = count($has) - count($names);
                if ($more > 0) {
                    $names[] = '<a href="#directory">' . $more . ' more</a>';
                }
                $qa[] = array(sprintf($q, $where . $city), self::sentence_list($names) . '.');
            }
        }
        // The city's own questions; everything general stays on the guides.
        preg_match_all('/<h([34])\b[^>]*>(.*?)<\/h\1>(.*?)(?=<h[1-6]\b|<hr|\z)/s', $written, $asked, PREG_SET_ORDER);
        foreach (array('/leash law/i', '/dog license|license for my dog/i', '/off-leash recall/i', '/which dog parks/i', '/\b(beach|trail)/i') as $pattern) {
            foreach ($asked as $x) {
                $q = wp_strip_all_tags($x[2]);
                if (substr(trim(html_entity_decode($q, ENT_QUOTES)), -1) === '?' && preg_match($pattern, $q)) {
                    if (stripos($q, 'recall') !== false && stripos($q, $city) === false) {
                        $q = 'Where can I practice off-leash recall near ' . $city . '?';
                    } elseif (preg_match('/\b(beach|trail)/i', $q) && stripos($q, $city) === false) {
                        $q = str_replace(array('beaches/trails', ' for training?'), array('beaches or trails', ' near ' . $city . '?'), $q);
                    }
                    // Some written guides say "in Carver or county" where the county name was never filled in.
                    $q    = preg_replace('/\s+or county\b/', '', $q);
                    $qa[] = array($q, trim($x[3]));
                    break;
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
