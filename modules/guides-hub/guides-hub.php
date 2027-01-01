<?php
/**
 * Guides hub (/guides/, page HUB_ID): the whole page from one shortcode, [dh_guides_hub].
 *
 * - Hero: the page promise, a jump tab per dog, the course sign-up form (Fluent Form from DH_Course_Box), and on
 *   desktop the picked course's first three emails.
 * - One section per dog: its guides in reading order, a button that opens the form with that course picked.
 * - Sponsor cards sit inside the sections: Dunbar Academy with the puppy guides, Chewy with the teenage dog
 *   guides, the Lemonade creative beside the calculators. Each link keeps rel="sponsored" and its guides-hub tag,
 *   so the site-wide click tracker records it as an affiliate_click.
 * - The Chewy card text lives in the CHEWY_OPTION option (keys head, line, button, url); the defaults below are
 *   the evergreen welcome offer. After changing it, purge only HUB_ID.
 * - A published child page of the hub that is not in stages() shows under "More dog training guides".
 *
 * Styles: assets/guides-hub.css on top of the course page stylesheet (.dh-cl), which DH_Course_Box loads here.
 *
 * @package Directory_Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DH_Guides_Hub {
    const HUB_ID       = 144070;
    const CHEWY_OPTION = 'dh_guides_hub_chewy';
    /** The home page section (first banner) that the calculators and costs row follows. */
    const HOME_AFTER   = 'rakkjc';

    public function __construct() {
        add_shortcode( 'dh_guides_hub', array( $this, 'shortcode' ) );
        add_shortcode( 'dh_partner_card', array( $this, 'partner_card' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'assets' ), 20 );
        add_filter( 'bricks/frontend/render_element', array( $this, 'home_tools' ), 11, 2 );
    }

    public function assets() {
        $dir = __DIR__ . '/assets/';
        $url = DIRECTORY_HELPERS_URL . 'modules/guides-hub/assets/';
        if ( is_front_page() ) {
            wp_enqueue_style( 'dh-home-tools', $url . 'home-tools.css', array(), (string) filemtime( $dir . 'home-tools.css' ) );
            return;
        }
        if ( ! is_page( self::HUB_ID ) ) {
            return;
        }
        wp_enqueue_style( 'dh-guides-hub', $url . 'guides-hub.css', array( 'dh-course-landing' ), (string) filemtime( $dir . 'guides-hub.css' ) );
    }

    /**
     * Each dog's guides in reading order: slug => array( card title, one-line description, minutes to read ).
     * The key is the course key in DH_Course_Box::courses(), so each section's button opens that course.
     */
    private static function stages() {
        $strangers = array( 'Dog nervous around strangers and other dogs? How to help', 'Let your dog set the pace around new people and dogs.', 5 );
        $alone     = array( 'How to teach your dog to be home alone', 'Teach your dog to relax when you leave, in small steps.', 6 );
        $handling  = array( 'How to get your dog used to handling and vet visits', 'Short handling sessions at home make vet visits easier.', 6 );

        return array(
            'young_puppy' => array(
                'id'     => 'puppy-guides',
                'h2'     => 'Puppy training guides',
                'sub'    => 'Start here with a new puppy. Read them in order, from the first week home to the first vet visit.',
                'ad'     => 'dunbar',
                'guides' => array(
                    'first-week-with-a-puppy'       => array( 'Your puppy\'s first week home', 'How to set up your new puppy\'s day, from the first potty trip to bedtime.', 6 ),
                    'crate-training'                => array( 'How to crate train a puppy', 'How to get your puppy to walk into the crate on their own, plus common mistakes and when to get help.', 5 ),
                    'potty-training'                => array( 'How to potty train a puppy', 'A potty schedule, quick rewards, and what to do after an accident.', 7 ),
                    'puppy-biting'                  => array( 'How to stop puppy biting', 'Why puppies bite and how to point those sharp teeth at a toy instead.', 7 ),
                    'name-attention-first-sit'      => array( 'How to teach your puppy their name and a first sit', 'Treats turn “look at me” and “sit” into easy wins for your puppy.', 4 ),
                    'handling-and-first-vet-visits' => $handling,
                ),
            ),
            'teenage_dog' => array(
                'id'     => 'teenage-dog-guides',
                'h2'     => 'Teenage dog training guides',
                'sub'    => 'For the months when training seems to slip. These guides cover recall, leash pulling, and jumping.',
                'ad'     => 'chewy',
                'guides' => array(
                    'teenage-dog'           => array( 'Your dog is a teenager', 'Why training seems to slip in the teen months and how to keep it going.', 6 ),
                    'come-when-called'      => array( 'How to teach your dog to come when called', 'Build a recall step by step, from a quiet room to the park.', 6 ),
                    'the-training-slump'    => array( 'Why your trained dog suddenly stopped listening', 'Why a good dog stops listening and how to get training back.', 5 ),
                    'leash-pulling'         => array( 'How to stop your dog pulling on the leash', 'Why your dog pulls and how to teach a loose leash.', 6 ),
                    'jumping-and-greetings' => array( 'How to stop your dog from jumping on people', 'Why dogs jump up and how to teach a calm hello.', 5 ),
                ),
            ),
            'adult_dog'   => array(
                'id'     => 'adult-dog-guides',
                'h2'     => 'Adult dog training guides',
                'sub'    => 'Help with barking, alone time, and nervous greetings, plus what to try after the basics.',
                'ad'     => 'lemonade',
                'guides' => array(
                    'barking'                       => array( 'How to stop excessive dog barking', 'Find the reason your dog barks, then match the fix.', 5 ),
                    'strangers-and-other-dogs'      => $strangers,
                    'alone-time'                    => $alone,
                    'next-steps-classes-and-sports' => array( 'After the basics: dog classes, Canine Good Citizen, and sports', 'Canine Good Citizen, classes, and sports to try next.', 5 ),
                ),
            ),
            'rescue'      => array(
                'id'     => 'rescue-dog-guides',
                'h2'     => 'Rescue dog training guides',
                'sub'    => 'Start with the first weeks home. The next three guides help a rescue dog settle in.',
                'ad'     => 'dunbar-start',
                'guides' => array(
                    'rescue-dog-first-weeks'        => array( 'Bringing home a rescue dog', 'The 3-3-3 guide, a calm routine, and a safe spot for your new dog.', 6 ),
                    'strangers-and-other-dogs'      => $strangers,
                    'alone-time'                    => $alone,
                    'handling-and-first-vet-visits' => $handling,
                ),
            ),
        );
    }

    /** Calculators and cost pages: path => array( title, description, link label ). */
    private static function tools() {
        return array(
            '/dog-age-calculator/'       => array( 'Dog age calculator', 'Your dog\'s age in human years, by size.', 'Use the calculator' ),
            '/puppy-weight-calculator/'  => array( 'Puppy weight calculator', 'How big your puppy will get, from age and weight now.', 'Use the calculator' ),
            '/how-much-does-a-dog-cost/' => array( 'How much does a dog cost?', 'First-year and yearly costs by dog size, with a calculator.', 'See the costs' ),
            '/dog-training-cost/'        => array( 'Dog training cost', 'Real prices from trainers across the country.', 'See the prices' ),
        );
    }

    /** Home page: the four calculator and cost pages as one row of cards, after the first banner. */
    public function home_tools( $html, $element ) {
        if ( ! isset( $element->id ) || self::HOME_AFTER !== $element->id || ! is_front_page() ) {
            return $html;
        }
        $tools = self::tools();
        $o     = '<section class="dh-ht" aria-labelledby="dh-ht-h"><div class="dh-ht__wrap">';
        $o    .= '<div class="dh-ht__head"><h2 class="dh-ht__h2" id="dh-ht-h">Dog Calculators and Costs</h2><p class="dh-ht__sub">Work out your dog\'s age, your puppy\'s adult size, and what a dog or a trainer costs.</p></div>';
        $o    .= '<ul class="dh-ht__list">';
        foreach ( array( '/dog-training-cost/', '/how-much-does-a-dog-cost/', '/dog-age-calculator/', '/puppy-weight-calculator/' ) as $path ) {
            $t  = $tools[ $path ];
            $o .= '<li class="dh-ht__card"><a class="dh-ht__title" href="' . esc_url( home_url( $path ) ) . '" data-gd-track="home-tools">' . esc_html( $t[0] ) . '</a><span class="dh-ht__desc">' . esc_html( $t[1] ) . '</span>'
                . '<span class="dh-ht__go" aria-hidden="true">' . esc_html( $t[2] ) . '<svg viewBox="0 0 20 20" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h12M11 5l5 5-5 5"/></svg></span></li>';
        }
        return $html . $o . '</ul></div></section>';
    }

    private static function chewy() {
        $saved = get_option( self::CHEWY_OPTION, array() );
        return wp_parse_args( is_array( $saved ) ? $saved : array(), array(
            'head'   => 'Get a $25 eGift card with your first order',
            'line'   => 'New customers who spend $49 on their first order get a $25 eGift card with code WELCOME. Terms apply.',
            'button' => 'Shop Chewy',
            'url'    => 'https://chewy.sjv.io/c/35054/2846786/32975?u=https%3A%2F%2Fwww.chewy.com%2F&subId1=guides-hub',
        ) );
    }

    /**
     * [dh_partner_card partner="chewy|dunbar" placement="dog-age-calculator"]: the guides page's Chewy or Dunbar sponsor card
     * on another page, with that page's own click tag. The page it sits on styles the card (classes dh-gh-ad*).
     */
    public function partner_card( $atts = array() ) {
        $atts  = shortcode_atts( array( 'partner' => '', 'placement' => '' ), $atts, 'dh_partner_card' );
        $place = sanitize_key( $atts['placement'] );
        if ( ! $place || ! in_array( $atts['partner'], array( 'chewy', 'dunbar' ), true ) ) {
            return '';
        }
        return self::ad( $atts['partner'], $place );
    }

    private static function ad( $which, $placement = '' ) {
        if ( 'dunbar' === $which ) {
            $brand = 'Dunbar Academy';
            $head  = 'Your first month of online training is free';
            $line  = 'Step-by-step video lessons from vet Dr. Ian Dunbar. $20 a month after that, cancel anytime.';
            $btn   = 'Start your free month';
            $url   = 'https://www.dunbaracademy.com/bundles/top-dog-academy?ref=e9343c&coupon=trainerfirstmonth&utm_source=goodydoggy&utm_medium=banner&utm_campaign=' . ( $placement ? $placement : 'guides-hub' ) . '&utm_content=card';
        } elseif ( 'chewy' === $which ) {
            $c     = self::chewy();
            $brand = 'Chewy';
            $head  = $c['head'];
            $line  = $c['line'];
            $btn   = $c['button'];
            $url   = $c['url'];
            if ( $placement ) {
                $url = false !== strpos( $url, 'subId1=' ) ? preg_replace( '/subId1=[^&#]*/', 'subId1=' . $placement, $url ) : add_query_arg( 'subId1', $placement, $url );
            }
        } elseif ( 'lemonade' === $which ) {
            // Lemonade's own "covers more" square, unedited. The link tag is this placement's own, so its clicks report apart from the tools band.
            return '<div class="dh-gh-pic dh-gh-pic--lemonade"><a class="dh-gh-pic__link" data-ad="lemonade" href="' . esc_url( home_url( '/go/lemonade?utm_campaign=guides-hub-adult&afp=guides-hub-adult' ) ) . '" target="_blank" rel="sponsored noopener">'
                . '<img src="' . esc_url( content_url( 'uploads/lemonade-pet-covers-more.jpg' ) ) . '" width="300" height="300" alt="Lemonade: pet insurance covers more than you think. Blood tests, X-rays, surgery, prescription meds and more." loading="lazy" decoding="async"></a>'
                . '<p class="dh-gh-pic__tag">Sponsored</p></div>';
        } elseif ( 'dunbar-start' === $which ) {
            // The Dunbar "start" banner from the profile pages: the phone cut in the narrow column and on phones, the wide cut on tablets.
            $url = 'https://www.dunbaracademy.com/bundles/top-dog-academy?ref=e9343c&coupon=trainerfirstmonth&utm_source=goodydoggy&utm_medium=banner&utm_campaign=guides-hub-rescue&utm_content=start';
            $alt = 'First month free. Teach your dog to stop pulling and barking with video lessons from vet Dr. Ian Dunbar. $20 a month after that. 30-day money-back guarantee.';
            return '<div class="dh-gh-pic dh-gh-pic--dunbar"><a class="dh-gh-pic__link" data-ad="dunbar-start" href="' . esc_url( $url ) . '" target="_blank" rel="sponsored noopener">'
                . '<img class="dh-gh-pic__narrow" src="' . esc_url( content_url( 'uploads/dunbar-start-mobile-v4.png' ) ) . '" width="656" height="360" alt="' . esc_attr( $alt ) . '" loading="lazy" decoding="async">'
                . '<img class="dh-gh-pic__wide" src="' . esc_url( content_url( 'uploads/dunbar-start-desktop-v4.png' ) ) . '" width="1280" height="420" alt="' . esc_attr( $alt ) . '" loading="lazy" decoding="async"></a>'
                . '<p class="dh-gh-pic__tag">Sponsored</p></div>';
        } else {
            return '';
        }
        return '<a class="dh-gh-ad dh-gh-ad--' . esc_attr( $which ) . '" data-ad="' . esc_attr( $which ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="sponsored noopener">'
            . '<span class="dh-gh-ad__brand"><b>' . esc_html( $brand ) . '</b><i>Sponsored</i></span>'
            . '<strong class="dh-gh-ad__head">' . esc_html( $head ) . '</strong>'
            . '<span class="dh-gh-ad__line">' . esc_html( $line ) . '</span>'
            . '<span class="dh-gh-ad__btn">' . esc_html( $btn ) . '</span></a>';
    }

    private static function path( $guides, $start = 1 ) {
        $o = '<ol class="dh-gh-path" start="' . (int) $start . '">';
        $n = (int) $start;
        foreach ( $guides as $g ) {
            $o .= '<li class="dh-gh-guide"><span class="dh-gh-guide__num" aria-hidden="true">' . $n . '</span>'
                . '<span class="dh-gh-guide__text"><a class="dh-gh-guide__title" href="' . esc_url( $g['url'] ) . '">' . esc_html( $g['title'] ) . '</a>'
                . '<span class="dh-gh-guide__desc">' . esc_html( $g['desc'] ) . '</span>'
                . '<span class="dh-gh-guide__time">' . (int) $g['min'] . ' min read</span></span>'
                . '<span class="dh-gh-guide__go" aria-hidden="true"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h12M11 5l5 5-5 5"/></svg></span></li>';
            $n++;
        }
        return $o . '</ol>';
    }

    public function shortcode() {
        if ( ! class_exists( 'DH_Course_Box' ) ) {
            return '';
        }
        $form_id = DH_Course_Box::form_id();
        if ( ! $form_id ) {
            return '';
        }

        // Published guides under the hub, by slug.
        $live = array();
        foreach ( get_posts( array( 'post_type' => 'page', 'post_parent' => self::HUB_ID, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $p ) {
            $live[ $p->post_name ] = $p;
        }

        $courses = DH_Course_Box::courses();
        $stages  = array();
        $listed  = array();
        $schema  = array();
        foreach ( self::stages() as $key => $s ) {
            $rows = array();
            foreach ( $s['guides'] as $slug => $g ) {
                if ( ! isset( $live[ $slug ] ) ) {
                    continue;
                }
                $url    = get_permalink( $live[ $slug ] );
                $rows[] = array( 'url' => $url, 'title' => $g[0], 'desc' => $g[1], 'min' => $g[2] );
                if ( ! isset( $listed[ $slug ] ) ) {
                    $schema[] = array( 'name' => get_the_title( $live[ $slug ] ), 'url' => $url );
                }
                $listed[ $slug ] = true;
            }
            if ( $rows && isset( $courses[ $key ] ) ) {
                $s['rows']      = $rows;
                $s['course']    = $courses[ $key ];
                $stages[ $key ] = $s;
            }
        }

        // Guides published after this map was written.
        $more = array();
        foreach ( $live as $slug => $p ) {
            if ( isset( $listed[ $slug ] ) ) {
                continue;
            }
            $url      = get_permalink( $p );
            $words    = str_word_count( wp_strip_all_tags( preg_replace( '#<(style|script)[^>]*>.*?</\1>#s', '', $p->post_content ) ) );
            $more[]   = array( 'url' => $url, 'title' => get_the_title( $p ), 'desc' => (string) get_post_meta( $p->ID, 'rank_math_description', true ), 'min' => max( 1, (int) round( $words / 220 ) ) );
            $schema[] = array( 'name' => get_the_title( $p ), 'url' => $url );
        }

        // Each course's first three emails, for the inbox preview beside the form (same data the course page uses).
        $lessons = DH_Course_Box::lessons();
        $data    = array();
        foreach ( $courses as $key => $c ) {
            $first = array();
            foreach ( array_slice( $c['weeks'], 0, 3 ) as $slug ) {
                $first[] = $lessons[ $slug ];
            }
            $data[ $key ] = array( 'label' => $c['label'], 'button' => $c['button'], 'first' => $first );
        }
        $start = reset( $courses );

        add_filter( 'fluentform/rendering_form', array( 'DH_Course_Box', 'landing_form' ), 20 );
        $form = do_shortcode( '[fluentform id="' . $form_id . '"]' );
        remove_filter( 'fluentform/rendering_form', array( 'DH_Course_Box', 'landing_form' ), 20 );

        $landing = get_permalink( DH_Course_Box::LANDING_ID );

        $o = '<div class="dh-cl dh-gh" data-dh-cl data-dog="" data-courses="' . esc_attr( wp_json_encode( $data ) ) . '">';

        // Hero: the promise, a jump tab per dog, and the course sign-up form.
        $o .= '<section class="dh-cl-hero dh-gh-hero"><div class="dh-cl__wrap dh-gh-hero__grid">';
        $o .= '<div class="dh-gh-hero__pitch">';
        $o .= '<h1 class="dh-cl-hero__title">Dog training <em>guides</em></h1>';
        $o .= '<p class="dh-cl-hero__lede">Step-by-step help for puppies, teenage dogs, adult dogs, and rescues, based on AKC, ASPCA, and AVSAB guidance.</p>';
        $o .= '</div>';

        $o .= '<nav class="dh-gh-jump" aria-label="Guides by dog"><p class="dh-gh-jump__head">Pick your dog type to see their guides</p><ul class="dh-gh-jump__list">';
        foreach ( $stages as $s ) {
            $count = count( $s['rows'] );
            $o    .= '<li><a class="dh-gh-jump__tab" href="#' . esc_attr( $s['id'] ) . '" data-gd-track="guides-hub-jump"><span class="dh-gh-jump__name">' . esc_html( $s['course']['label'] ) . '</span>'
                . '<span class="dh-gh-jump__count">' . $count . '<span class="dh-cl-sr"> ' . ( 1 === $count ? 'guide' : 'guides' ) . '</span></span></a></li>';
        }
        $o .= '</ul><p class="dh-gh-jump__more"><a href="#dog-tools" data-gd-track="guides-hub-jump">Dog calculators and costs</a></p></nav>';

        $o .= '<div class="dh-cl-peek dh-gh-hero__peek">';
        $o .= '<p class="dh-cl-peek__head"><span>Your first 3 Tuesdays</span><b class="dh-cl-peek__for" data-cl-label>Example: ' . esc_html( $start['label'] ) . '</b></p>';
        $o .= '<ol class="dh-cl-peek__list" aria-live="polite">';
        foreach ( array_slice( $start['weeks'], 0, 3 ) as $i => $slug ) {
            $o .= '<li class="dh-cl-note"><span class="dh-cl-note__icon" aria-hidden="true"></span><span class="dh-cl-note__text"><span class="dh-cl-note__top"><b>Goody Doggy</b><em>Week ' . ( $i + 1 ) . '</em></span>'
                . '<span class="dh-cl-note__subj">' . esc_html( $lessons[ $slug ][0] ) . '</span><span class="dh-cl-note__prev">' . esc_html( $lessons[ $slug ][1] ) . '</span></span></li>';
        }
        $o .= '</ol></div>';

        $o .= '<div class="dh-cl-hero__signup dh-gh-hero__signup" id="course-signup"><div class="dh-rb dh-cb dh-cb--feature dh-cl-card">';
        $o .= '<h2 class="dh-cl-card__title">Get a free lesson every Tuesday</h2>';
        $o .= '<p class="dh-cl-card__sub">A free 12-week dog training course by email. Pick your dog and add your email.</p>';
        $o .= $form;
        $o .= '<p class="dh-cl-card__fine">We do not sell your info. This is purely a helpful dog training resource for dog owners.</p>';
        $o .= '<p class="dh-cl-card__fine">See every week of the <a href="' . esc_url( $landing ) . '">dog training course</a>.</p>';
        $o .= '</div></div>';
        $o .= '</div></section>';

        // One section per dog.
        foreach ( $stages as $key => $s ) {
            $ad = self::ad( $s['ad'] );
            $o .= '<section class="dh-gh-stage' . ( $ad ? ' dh-gh-stage--ad' : '' ) . '"><div class="dh-cl__wrap dh-gh-stage__grid">';
            $o .= '<div class="dh-gh-stage__head" id="' . esc_attr( $s['id'] ) . '"><h2 class="dh-cl__h2">' . esc_html( $s['h2'] ) . '</h2><p class="dh-cl__sub">' . esc_html( $s['sub'] ) . '</p>';
            $o .= '<p class="dh-gh-stage__go"><a class="dh-cl-btn dh-cl-btn--blue" href="#course-signup" data-cl-go data-cl-dog="' . esc_attr( $key ) . '" data-gd-track="guides-hub-course-cta">' . esc_html( $s['course']['button'] ) . '</a>'
                . '<span class="dh-gh-stage__note">Free. One short email every Tuesday.</span></p></div>';
            $o .= self::path( $s['rows'] );
            if ( $ad ) {
                $o .= '<div class="dh-gh-stage__ad">' . $ad . '</div>';
            }
            $o .= '</div></section>';
        }

        if ( $more ) {
            $o .= '<section class="dh-gh-stage"><div class="dh-cl__wrap dh-gh-stage__grid">';
            $o .= '<div class="dh-gh-stage__head" id="more-guides"><h2 class="dh-cl__h2">More dog training guides</h2></div>';
            $o .= self::path( $more );
            $o .= '</div></section>';
        }

        // Calculators and costs, with the Lemonade creative.
        $o .= '<section class="dh-gh-tools"><div class="dh-cl__wrap dh-gh-tools__grid">';
        $o .= '<div class="dh-gh-tools__head" id="dog-tools"><h2 class="dh-cl__h2">Dog calculators and costs</h2><p class="dh-cl__sub">Work out your dog\'s age, your puppy\'s adult size, and what a dog or a trainer costs.</p></div>';
        $o .= '<ul class="dh-gh-tools__list">';
        foreach ( self::tools() as $path => $t ) {
            $o .= '<li class="dh-gh-tool"><a class="dh-gh-tool__title" href="' . esc_url( home_url( $path ) ) . '">' . esc_html( $t[0] ) . '</a><span class="dh-gh-tool__desc">' . esc_html( $t[1] ) . '</span>'
                . '<span class="dh-gh-tool__go" aria-hidden="true">' . esc_html( $t[2] ) . '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10h12M11 5l5 5-5 5"/></svg></span></li>';
        }
        $o .= '</ul>';
        $o .= '<div class="dh-gh-tools__ad"><a class="dh-gh-lemon" data-ad="lemonade" href="' . esc_url( home_url( '/go/lemonade?nci=5649&utm_campaign=guides-hub&afp=guides-hub' ) ) . '" target="_blank" rel="sponsored noopener">'
            . '<img src="' . esc_url( content_url( 'uploads/lemonade-pet-savings-bone.jpg' ) ) . '" width="300" height="250" alt="Save up to 90% on vet bills with Lemonade Pet." loading="lazy" decoding="async"></a>'
            . '<p class="dh-gh-tools__tag">Sponsored</p></div>';
        $o .= '</div></section>';

        // Close: pick a dog, land on the form with that course ready.
        $o .= '<section class="dh-cl-close"><div class="dh-cl__wrap dh-cl-close__grid">';
        $o .= '<div><h2 class="dh-cl__h2">Which dog is yours?</h2><p class="dh-cl__sub">Pick one. The sign-up form opens with your course ready.</p></div>';
        $o .= '<div class="dh-cl-close__picks">';
        foreach ( $courses as $key => $c ) {
            $o .= '<a class="dh-cl-btn dh-cl-btn--blue" href="#course-signup" data-cl-go data-cl-dog="' . esc_attr( $key ) . '" data-gd-track="guides-hub-course-cta">' . esc_html( $c['label'] ) . '</a>';
        }
        $o .= '</div></div></section>';

        $o .= '</div>';

        if ( $schema ) {
            $items = array();
            foreach ( $schema as $i => $g ) {
                $items[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $g['name'], 'url' => $g['url'] );
            }
            $o .= '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => 'Dog training guides', 'itemListElement' => $items ) ) . '</script>';
        }
        return $o;
    }
}
