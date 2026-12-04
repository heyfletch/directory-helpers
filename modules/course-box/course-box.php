<?php
/**
 * Course Box Module
 *
 * The free dog training course signup box (Fluent Form in option dh_course_box_form, default 13).
 * Copy and placements come from the course plan (marketing-factory/puppy-course/build/signup-form.md):
 * - Guide pages (children of the guide hubs in GUIDE_HUBS, and the hubs): full box after the page content.
 * - City, state and profile pages: the slim box right after the Owner Requests box, in the same slot.
 * - [dh_course_box placement="..." size="full|slim"] anywhere else.
 *
 * Tracking: puppy_box_view (once, when the box scrolls into view) and puppy_signup (successful submit)
 * go to GA4 and AnalyticsWP with placement and page_url. The landing page
 * (LANDING_ID) and the puppy guides carry their own copy of the form; the script tracks those as
 * "landing" and "guide".
 *
 * Kill switch: option dh_course_box_off = 1 hides every injected box.
 *
 * @package Directory_Helpers
 * @subpackage Course_Box
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DH_Course_Box {

    const LANDING_ID = 144023;
    const OFFER_POPUP = 'oobksx';

    /** Guide hubs: /guides/, the dog trainer questions hub, the pet insurance hub. */
    const GUIDE_HUBS = array( 144070, 144178, 143612 );

    /** Bricks element id the Owner Requests box renders before, per page type (DH_OR_Box::SLOTS). */
    const SLOTS = array(
        'city-listing'  => 'kyoamc',
        'state-listing' => 'revsah',
        'profile'       => 'lwwtbo',
    );

    private static $rendered = false;

    public function __construct() {
        add_shortcode( 'dh_course_box', array( $this, 'shortcode' ) );
        add_shortcode( 'dh_course_landing', array( $this, 'landing_shortcode' ) );
        // After the Owner Requests box (priority 10) so the course box lands between it and the slot section.
        add_filter( 'bricks/frontend/render_element', array( $this, 'slot' ), 11, 2 );
        add_filter( 'bricks/frontend/render_element', array( $this, 'guide' ), 11, 2 );
        add_filter( 'bricks/frontend/render_element', array( $this, 'no_offer_popup' ), 11, 2 );
        add_action( 'wp_enqueue_scripts', array( $this, 'landing_assets' ) );
    }

    private static function off() {
        return (bool) get_option( 'dh_course_box_off', 0 );
    }

    public static function form_id() {
        return (int) get_option( 'dh_course_box_form', 13 );
    }

    public static function is_guide( $post_id ) {
        $post_id = (int) $post_id;
        if ( ! $post_id || 'page' !== get_post_type( $post_id ) ) {
            return false;
        }
        if ( in_array( $post_id, self::GUIDE_HUBS, true ) ) {
            return true;
        }
        return in_array( (int) wp_get_post_parent_id( $post_id ), self::GUIDE_HUBS, true );
    }

    public function slot( $html, $element ) {
        if ( self::$rendered || self::off() || ! is_singular( array_keys( self::SLOTS ) ) ) {
            return $html;
        }
        $type = get_post_type( get_queried_object_id() );
        if ( ! isset( self::SLOTS[ $type ] ) || ! isset( $element->id ) || self::SLOTS[ $type ] !== $element->id ) {
            return $html;
        }
        // A closed or restricted trainer's own page does not carry the box.
        if ( 'profile' === $type && class_exists( 'DH_Profile_Status_Notice' ) && in_array( (int) get_queried_object_id(), DH_Profile_Status_Notice::excluded_profile_ids(), true ) ) {
            return $html;
        }
        // A Featured trainer's own page does not carry the box.
        if ( 'profile' === $type && class_exists( 'DH_Profile_Benefits' ) && DH_Profile_Benefits::is_featured_profile( (int) get_queried_object_id() ) ) {
            return $html;
        }
        $placement = array( 'city-listing' => 'city-page', 'state-listing' => 'state-page', 'profile' => 'profile' );
        $box       = $this->render( $placement[ $type ], 'slim' );
        // The Owner Requests box was prepended to this section's html; the course box goes between the two.
        $at = strpos( $html, '<section class="dh-rb" id="ask-trainers"' );
        if ( 0 === $at ) {
            $end = strpos( $html, '</section>' );
            // The request box holds no nested section, so its first closing tag is its own.
            if ( false !== $end ) {
                $end += strlen( '</section>' );
                return substr( $html, 0, $end ) . $box . substr( $html, $end );
            }
        }
        return $box . $html;
    }

    /** The course page carries no sponsored offer popup or phone offer bar (footer code element OFFER_POPUP). */
    public function no_offer_popup( $html, $element ) {
        if ( isset( $element->id ) && self::OFFER_POPUP === $element->id && is_page( self::LANDING_ID ) ) {
            return '';
        }
        return $html;
    }

    public function guide( $html, $element ) {
        if ( self::$rendered || self::off() || ! isset( $element->name ) || 'post-content' !== $element->name ) {
            return $html;
        }
        if ( ! is_page() || ! self::is_guide( get_queried_object_id() ) ) {
            return $html;
        }
        // Puppy guides already carry the course form inside their text; those get tracking only.
        if ( false !== strpos( $html, 'fluent_form_' . self::form_id() ) || false !== strpos( $html, 'data-form_id="' . self::form_id() . '"' ) ) {
            return $html;
        }
        return $html . $this->render( 'guide', 'full' );
    }

    public function shortcode( $atts = array() ) {
        $atts = shortcode_atts( array( 'placement' => 'other', 'size' => 'full' ), $atts, 'dh_course_box' );
        $size = in_array( $atts['size'], array( 'slim', 'feature' ), true ) ? $atts['size'] : 'full';
        return $this->render( sanitize_key( $atts['placement'] ), $size );
    }

    /** The first four lessons each dog type gets, as their real email subject and preview lines (n8n lessons table, pick_lesson.py order). */
    private static function lesson_preview() {
        $come  = array( 'Be the best thing your dog can run to', 'Make coming to you the best part of your dog\'s day.' );
        $leash = array( 'Stop leash pulling: when the leash goes tight, you stop', 'Your dog pulls because pulling works. Here\'s how to change that.' );
        return array(
            'young_puppy' => array( 'label' => 'Young puppy', 'weeks' => array(
                array( 'Your puppy\'s first week, made simple', 'A daily plan for meals, potty breaks, play, and naps.' ),
                array( 'Turn the crate into your puppy\'s favorite spot', 'A cozy crate makes rest and travel easier for both of you.' ),
                array( 'Potty training, one trip outside at a time', 'Lots of trips outside and quick treats teach your puppy where to go.' ),
                array( 'Those sharp little puppy teeth', 'Mouthing is normal. Here\'s how to point those teeth at a toy instead.' ),
            ) ),
            'teenage_dog' => array( 'label' => 'Teenage dog', 'weeks' => array(
                array( 'Did your dog just become a teenager?', 'Training slipping a little? Keep the basics going.' ),
                $come,
                array( 'Why your good dog suddenly ignores you', 'A slump is common. A few small habits bring training back.' ),
                $leash,
            ) ),
            'adult_dog'   => array( 'label' => 'Adult dog', 'weeks' => array(
                $come,
                array( 'A better hello than jumping', 'Save the big welcome for four paws on the floor.' ),
                array( 'Ready for your next adventure together?', 'Canine Good Citizen is a fun next step after the basics.' ),
                $leash,
            ) ),
            'rescue'      => array( 'label' => 'Rescue', 'weeks' => array(
                array( 'Your rescue dog\'s first days home', 'A new home is a lot to take in. Go slow and let trust grow.' ),
                array( 'A cozy spot and a steady routine', 'Days your dog can predict help a nervous dog relax.' ),
                array( 'Potty training a grown-up rescue', 'Some adult dogs were never taught. A simple routine helps.' ),
                array( 'When your dog gets nervous about people or dogs', 'Let your dog set the pace. Pushing makes it worse.' ),
            ) ),
        );
    }

    /** Each lesson's real email subject and preview line (n8n lessons table, rendered/lessons-table.json). */
    public static function lessons() {
        return array(
            'adolescence-what-changes'            => array( 'Did your dog just become a teenager?', 'Training slipping a little? Keep the basics going.' ),
            'alone-time'                          => array( 'Teach your dog to relax when you\'re not in the room', 'Start small, while you\'re still home.' ),
            'barking'                             => array( 'Barking: find the reason first', 'Match the fix to why your dog barks.' ),
            'biting-and-mouthing'                 => array( 'Those sharp little puppy teeth', 'Mouthing is normal. Here\'s how to point those teeth at a toy instead.' ),
            'boarding-and-who-watches-your-dog'   => array( 'Leaving town: how to pick a kennel or sitter', 'Visit first and ask about vets.' ),
            'canine-good-citizen'                 => array( 'A fun goal: the Canine Good Citizen test', 'Ten everyday skills make a polite dog. Here is how to start.' ),
            'collar-harness-first-walks'          => array( 'Start leash skills at home', 'First walks go better when the gear feels normal.' ),
            'come-when-called'                    => array( 'Be the best thing your dog can run to', 'Make coming to you the best part of your dog\'s day.' ),
            'crate-basics'                        => array( 'Turn the crate into your puppy\'s favorite spot', 'A cozy crate makes rest and travel easier for both of you.' ),
            'exercise-and-mental-work'            => array( 'Brain games and play for a happy dog', 'Movement and mental work go best together.' ),
            'first-week-home'                     => array( 'Your puppy\'s first week, made simple', 'A daily plan for meals, potty breaks, play, and naps.' ),
            'handling-and-first-vet-visits'       => array( 'Teach your dog to enjoy being handled', 'Short handling sessions at home make vet visits and grooming easier.' ),
            'jumping-and-greetings'               => array( 'A better hello than jumping', 'Save the big welcome for four paws on the floor.' ),
            'leash-pulling'                       => array( 'Stop leash pulling: when the leash goes tight, you stop', 'Your dog pulls because pulling works. Here\'s how to change that.' ),
            'name-attention-first-sit'            => array( 'Teach your puppy\'s name and a first sit', 'Treats turn "look at me" and "sit" into easy wins.' ),
            'next-steps-classes-and-sports'       => array( 'Ready for your next adventure together?', 'Canine Good Citizen is a fun next step after the basics.' ),
            'one-year-recap'                      => array( 'One year old: what you covered and what comes next', 'You finished the Goody Doggy course.' ),
            'picking-a-class-or-trainer'          => array( 'How to find a trainer you\'ll love', 'Ask about methods and watch a class before you sign up.' ),
            'potty-schedule'                      => array( 'Potty training, one trip outside at a time', 'Lots of trips outside and quick treats teach your puppy where to go.' ),
            'rescue-first-days'                   => array( 'Your rescue dog\'s first days home', 'A new home is a lot to take in. Go slow and let trust grow.' ),
            'rescue-potty-training'               => array( 'Potty training a grown-up rescue', 'Some adult dogs were never taught. A simple routine helps.' ),
            'rescue-routine-and-safe-space'       => array( 'A cozy spot and a steady routine', 'Days your dog can predict help a nervous dog relax.' ),
            'socializing-before-full-vaccination' => array( 'Help your puppy get used to the world', 'Calm, happy first meetings with new things.' ),
            'strangers-and-other-dogs'            => array( 'When your dog gets nervous about people or dogs', 'Let your dog set the pace. Pushing makes it worse.' ),
            'teething-and-chewing'                => array( 'Teething and chewing: give your puppy the right things to chew', 'Safe chew toys within reach keep shoes and fingers safe.' ),
            'the-training-slump'                  => array( 'Why your good dog suddenly ignores you', 'A slump is common. A few small habits bring training back.' ),
        );
    }

    /** Every week of each course, in send order (pick_lesson.py COURSES). */
    public static function courses() {
        return array(
            'young_puppy' => array( 'label' => 'Young puppy', 'hint' => 'New at home', 'button' => 'Start my puppy course', 'weeks' => array(
                'first-week-home', 'crate-basics', 'potty-schedule', 'biting-and-mouthing',
                'name-attention-first-sit', 'socializing-before-full-vaccination', 'collar-harness-first-walks', 'handling-and-first-vet-visits',
                'alone-time', 'teething-and-chewing', 'exercise-and-mental-work', 'come-when-called',
            ) ),
            'teenage_dog' => array( 'label' => 'Teenage dog', 'hint' => 'Training slipping', 'button' => 'Start my teenage dog course', 'weeks' => array(
                'adolescence-what-changes', 'come-when-called', 'the-training-slump', 'leash-pulling',
                'jumping-and-greetings', 'barking', 'strangers-and-other-dogs', 'alone-time',
                'exercise-and-mental-work', 'picking-a-class-or-trainer', 'boarding-and-who-watches-your-dog', 'one-year-recap',
            ) ),
            'adult_dog'   => array( 'label' => 'Adult dog', 'hint' => 'Ready for more', 'button' => 'Start my adult dog course', 'weeks' => array(
                'come-when-called', 'jumping-and-greetings', 'next-steps-classes-and-sports', 'leash-pulling',
                'barking', 'strangers-and-other-dogs', 'alone-time', 'handling-and-first-vet-visits',
                'exercise-and-mental-work', 'picking-a-class-or-trainer', 'boarding-and-who-watches-your-dog', 'canine-good-citizen',
            ) ),
            'rescue'      => array( 'label' => 'Rescue dog', 'hint' => 'Still settling in', 'button' => 'Start my rescue dog course', 'weeks' => array(
                'rescue-first-days', 'rescue-routine-and-safe-space', 'rescue-potty-training', 'strangers-and-other-dogs',
                'alone-time', 'handling-and-first-vet-visits', 'leash-pulling', 'barking',
                'come-when-called', 'picking-a-class-or-trainer', 'exercise-and-mental-work', 'boarding-and-who-watches-your-dog',
            ) ),
        );
    }

    /** Course page form: the homepage order and labels, with a button that names the course once a dog is picked. */
    public static function landing_form( $form ) {
        $form = self::feature_form( $form );
        if ( (int) $form->id !== self::form_id() || empty( $form->fields['fields'] ) ) {
            return $form;
        }
        $short = array( 'zip' => 'ZIP code', 'dog_name' => 'Dog\'s name' );
        foreach ( $form->fields['fields'] as $i => $field ) {
            $name = isset( $field['attributes']['name'] ) ? $field['attributes']['name'] : '';
            if ( isset( $short[ $name ] ) ) {
                $form->fields['fields'][ $i ]['settings']['label']         = $short[ $name ];
                $form->fields['fields'][ $i ]['attributes']['placeholder'] = 'Optional';
            }
        }
        if ( ! empty( $form->fields['submitButton'] ) ) {
            $form->fields['submitButton']['settings']['button_ui']['text'] = 'Start my course';
        }
        return $form;
    }

    /** The whole course page (LANDING_ID): sign-up, every week of every course, what an email holds, questions. */
    public function landing_shortcode() {
        $form_id = self::form_id();
        if ( ! $form_id ) {
            return '';
        }
        self::$rendered = true;

        $lessons = self::lessons();
        $courses = self::courses();
        $data    = array();
        foreach ( $courses as $key => $c ) {
            $first = array();
            foreach ( array_slice( $c['weeks'], 0, 3 ) as $slug ) {
                $first[] = $lessons[ $slug ];
            }
            $data[ $key ] = array( 'label' => $c['label'], 'button' => $c['button'], 'first' => $first );
        }
        $start = $courses['young_puppy'];

        add_filter( 'fluentform/rendering_form', array( __CLASS__, 'landing_form' ), 20 );
        $form = do_shortcode( '[fluentform id="' . $form_id . '"]' );
        remove_filter( 'fluentform/rendering_form', array( __CLASS__, 'landing_form' ), 20 );

        $o  = '<div class="dh-cl" data-dh-cl data-dog="young_puppy" data-courses="' . esc_attr( wp_json_encode( $data ) ) . '">';

        // Hero: the promise, the sign-up form, and the first three emails for the picked dog.
        $o .= '<section class="dh-cl-hero"><div class="dh-cl__wrap dh-cl-hero__grid">';
        $o .= '<div class="dh-cl-hero__pitch">';
        $o .= '<h1 class="dh-cl-hero__title">Know what to work on with your dog <em>this week</em></h1>';
        $o .= '<p class="dh-cl-hero__lede">A free 12-week dog training course by email. <span class="dh-cl-hero__more">You get one short lesson every Tuesday, picked for your young puppy, teenage dog, adult dog, or rescue dog.</span></p>';
        $o .= '<ul class="dh-cl-hero__facts"><li>A brief lesson every Tuesday</li><li>One-click unsubscribe</li><li>No-spam guarantee</li></ul>';
        $o .= '<p class="dh-cl-hero__source">Each lesson is based on advice from the American Kennel Club and the American Veterinary Society of Animal Behavior.</p>';
        $o .= '</div>';

        $o .= '<div class="dh-cl-hero__signup" id="course-signup"><div class="dh-rb dh-cb dh-cb--feature dh-cl-card">';
        $o .= '<h2 class="dh-cl-card__title">Start your free course</h2>';
        $o .= '<p class="dh-cl-card__sub">Pick your dog and add your email. Your welcome email comes right away.</p>';
        $o .= $form;
        $o .= '<p class="dh-cl-card__fine dh-cl-card__fine--source">Each lesson is based on advice from the American Kennel Club and the American Veterinary Society of Animal Behavior.</p>';
        $o .= '<p class="dh-cl-card__fine">We do not sell your info. This is purely a helpful dog training resource for dog owners.</p>';
        $o .= '<p class="dh-cl-card__fine">Read how we handle your data in our <a href="' . esc_url( home_url( '/privacy-policy/' ) ) . '">Privacy Policy</a>.</p>';
        $o .= '</div></div>';

        $o .= '<div class="dh-cl-peek">';
        $o .= '<p class="dh-cl-peek__head"><span>Your first 3 Tuesdays</span><b class="dh-cl-peek__for" data-cl-label>Example: ' . esc_html( $start['label'] ) . '</b></p>';
        $o .= '<ol class="dh-cl-peek__list" aria-live="polite">';
        foreach ( array_slice( $start['weeks'], 0, 3 ) as $i => $slug ) {
            $o .= '<li class="dh-cl-note"><span class="dh-cl-note__icon" aria-hidden="true"></span><span class="dh-cl-note__text"><span class="dh-cl-note__top"><b>Goody Doggy</b><em>Week ' . ( $i + 1 ) . '</em></span>'
                . '<span class="dh-cl-note__subj">' . esc_html( $lessons[ $slug ][0] ) . '</span><span class="dh-cl-note__prev">' . esc_html( $lessons[ $slug ][1] ) . '</span></span></li>';
        }
        $o .= '</ol>';
        $o .= '<p class="dh-cl-peek__more"><a href="#course-weeks">See all 12 weeks</a></p>';
        $o .= '</div>';
        $o .= '</div></section>';

        // Every week of every course.
        $o .= '<section class="dh-cl-weeks" id="course-weeks"><div class="dh-cl__wrap">';
        $o .= '<div class="dh-cl-weeks__head"><h2 class="dh-cl__h2">See all 12 weeks of your dog&rsquo;s course</h2>';
        $o .= '<p class="dh-cl__sub">These are the real email subject lines. One comes each Tuesday.</p></div>';
        $o .= '<div class="dh-cl-tabs" role="group" aria-label="Pick your dog">';
        foreach ( $courses as $key => $c ) {
            $o .= '<button type="button" class="dh-cl-tab" data-cl-dog="' . esc_attr( $key ) . '" aria-pressed="' . ( 'young_puppy' === $key ? 'true' : 'false' ) . '"><span class="dh-cl-tab__name">' . esc_html( $c['label'] ) . '</span><span class="dh-cl-tab__hint">' . esc_html( $c['hint'] ) . '</span></button>';
        }
        $o .= '</div>';
        foreach ( $courses as $key => $c ) {
            $o .= '<div class="dh-cl-path" data-cl-panel="' . esc_attr( $key ) . '"' . ( 'young_puppy' === $key ? '' : ' hidden' ) . '>';
            foreach ( array_chunk( $c['weeks'], 4 ) as $m => $chunk ) {
                $from = $m * 4 + 1;
                $o   .= '<div class="dh-cl-month"><h3 class="dh-cl-month__name">Weeks ' . $from . ' to ' . ( $from + 3 ) . '</h3><ol class="dh-cl-month__weeks" start="' . $from . '">';
                foreach ( $chunk as $n => $slug ) {
                    $week = $from + $n;
                    $o   .= '<li class="dh-cl-week" style="--i:' . ( $week - 1 ) . '"><span class="dh-cl-week__num"><span class="dh-cl-sr">Week </span>' . $week . '</span>'
                        . '<span class="dh-cl-week__text"><span class="dh-cl-week__subj">' . esc_html( $lessons[ $slug ][0] ) . '</span><span class="dh-cl-week__prev">' . esc_html( $lessons[ $slug ][1] ) . '</span></span></li>';
                }
                $o .= '</ol></div>';
            }
            $o .= '</div>';
        }
        $o .= '<p class="dh-cl-weeks__go"><a class="dh-cl-btn dh-cl-btn--yellow" href="#course-signup" data-cl-go data-cl-cta>' . esc_html( $start['button'] ) . '</a><span class="dh-cl-weeks__note">Your first lesson comes Tuesday.</span></p>';
        $o .= '</div></section>';

        // What one email holds, shown on a real lesson.
        $o .= '<section class="dh-cl-inside"><div class="dh-cl__wrap dh-cl-inside__grid">';
        $o .= '<div class="dh-cl-inside__copy"><h2 class="dh-cl__h2">What each Tuesday email has</h2>';
        $o .= '<ol class="dh-cl-points">';
        $o .= '<li><span class="dh-cl-pin" aria-hidden="true">1</span><span><b>One short lesson</b>Written in plain words.</span></li>';
        $o .= '<li><span class="dh-cl-pin" aria-hidden="true">2</span><span><b>One thing to try</b>Something to do with your dog that week.</span></li>';
        $o .= '<li><span class="dh-cl-pin" aria-hidden="true">3</span><span><b>Trainers near you</b>Up to three trainers from the Goody Doggy directory near your ZIP code who work on that week&rsquo;s topic, if you added a ZIP code.</span></li>';
        $o .= '</ol>';
        $o .= '<p class="dh-cl-source"><b>Where the advice comes from</b>Each lesson is based on advice from the American Kennel Club and the American Veterinary Society of Animal Behavior.</p>';
        $o .= '</div>';
        $o .= '<figure class="dh-cl-mail">';
        $o .= '<div class="dh-cl-mail__sheet">';
        $o .= '<p class="dh-cl-mail__from"><span class="dh-cl-note__icon" aria-hidden="true"></span><span><b>Goody Doggy</b><em>Your puppy&rsquo;s first week, made simple</em></span><i>Tuesday</i></p>';
        $o .= '<p class="dh-cl-mail__band">Goody Doggy training course <span>Young puppy, Week 1</span></p>';
        $o .= '<div class="dh-cl-mail__body">';
        $o .= '<div class="dh-cl-mail__part dh-cl-mail__part--lesson"><span class="dh-cl-pin" aria-hidden="true">1</span>';
        $o .= '<h3>Your puppy&rsquo;s first week, made simple</h3>';
        $o .= '<p>Those first days with a new puppy are sweet and a little bit wild. A simple plan makes them easier on you both.</p>';
        $o .= '<p class="dh-cl-mail__label">Set up your puppy&rsquo;s day</p>';
        $o .= '<ol><li><b>Start with a potty trip</b>First thing in the morning, take your puppy outside. Make time to play once your puppy is done.</li>';
        $o .= '<li><b>Feed at the same times every day</b>Young puppies eat three times a day. Feed them when you eat your own meals, and pick up the bowl after 15 minutes.</li>';
        $o .= '<li><b>Go outside right after meals</b>Take a trip out after naps and play time, too.</li></ol></div>';
        $o .= '<div class="dh-cl-mail__part dh-cl-mail__part--try"><span class="dh-cl-pin" aria-hidden="true">2</span><b>Your one thing to try this week</b>';
        $o .= '<p>Grab one sheet of paper and write out your puppy&rsquo;s day: meal times, potty breaks, play, naps, and bedtime. Stick it on the fridge and follow it all week.</p></div>';
        $o .= '<div class="dh-cl-mail__part dh-cl-mail__part--near"><span class="dh-cl-pin" aria-hidden="true">3</span><b>Puppy trainers near you</b>';
        $o .= '<p>Up to three trainers near your ZIP code go here.</p></div>';
        $o .= '</div></div>';
        $o .= '<figcaption>Part of a real lesson: Week 1 of the young puppy course.</figcaption>';
        $o .= '</figure>';
        $o .= '</div></section>';

        // Questions.
        $faq = array(
            array( 'Does the course cost anything?', 'No. The course is free.' ),
            array( 'How long is the course?', 'Twelve weeks. One lesson comes each Tuesday.' ),
            array( 'When do the emails come?', 'Your welcome email comes right after you sign up. Lessons come on Tuesdays, starting the first Tuesday after you sign up.' ),
            array( 'What if I picked the wrong course?', 'Every email has a link to switch courses. Your new course starts over at Week 1.' ),
            array( 'How do I stop the emails?', 'Every email has an unsubscribe link.' ),
            array( 'Do you sell my info?', 'No. We do not sell your info. This is purely a helpful dog training resource for dog owners.' ),
        );
        $o  .= '<section class="dh-cl-faq"><div class="dh-cl__wrap dh-cl-faq__grid"><h2 class="dh-cl__h2">Questions</h2><dl class="dh-cl-faq__list">';
        foreach ( $faq as $qa ) {
            $o .= '<div class="dh-cl-faq__item"><dt>' . esc_html( $qa[0] ) . '</dt><dd>' . esc_html( $qa[1] ) . '</dd></div>';
        }
        $o .= '</dl></div></section>';

        // Close: pick a dog, land on the form with that course ready.
        $o .= '<section class="dh-cl-close"><div class="dh-cl__wrap dh-cl-close__grid">';
        $o .= '<div><h2 class="dh-cl__h2">Which dog is yours?</h2><p class="dh-cl__sub">Pick one. The sign-up form opens with your course ready.</p></div>';
        $o .= '<div class="dh-cl-close__picks">';
        foreach ( $courses as $key => $c ) {
            $o .= '<a class="dh-cl-btn dh-cl-btn--blue" href="#course-signup" data-cl-go data-cl-dog="' . esc_attr( $key ) . '">' . esc_html( $c['label'] ) . '</a>';
        }
        $o .= '</div></div></section>';

        $o .= '</div>';
        return $o;
    }

    /** Feature layout only: dog type first, plainer labels, and a clearer button, without changing the saved form. */
    public static function feature_form( $form ) {
        if ( (int) $form->id !== self::form_id() || empty( $form->fields['fields'] ) ) {
            return $form;
        }
        $first = array();
        $rest  = array();
        foreach ( $form->fields['fields'] as $field ) {
            $name = isset( $field['attributes']['name'] ) ? $field['attributes']['name'] : '';
            if ( 'dog_type' === $name ) {
                $field['settings']['label'] = 'Pick your dog';
                $first[] = $field;
                continue;
            }
            if ( 'zip' === $name ) {
                $field['settings']['help_message'] = 'See trainers near you who teach each week\'s topic.';
            }
            $rest[] = $field;
        }
        $form->fields['fields'] = array_merge( $first, $rest );
        $form->fields['submitButton']['settings']['button_ui']['text'] = 'Send me the lessons';
        return $form;
    }

    private function render_feature( $placement, $form_id ) {
        $lessons = self::lesson_preview();
        $start   = $lessons['young_puppy'];
        $rows    = '';
        foreach ( $start['weeks'] as $i => $week ) {
            $rows .= '<li class="dh-cbf__mail"><span class="dh-cbf__from" aria-hidden="true"></span><span class="dh-cbf__text"><span class="dh-cbf__top"><b>Goody Doggy</b><em>Week ' . ( $i + 1 ) . '</em></span>'
                . '<span class="dh-cbf__subj">' . esc_html( $week[0] ) . '</span><span class="dh-cbf__prev">' . esc_html( $week[1] ) . '</span></span></li>';
        }

        add_filter( 'fluentform/rendering_form', array( __CLASS__, 'feature_form' ), 20 );
        $form = do_shortcode( '[fluentform id="' . $form_id . '"]' );
        remove_filter( 'fluentform/rendering_form', array( __CLASS__, 'feature_form' ), 20 );

        $out  = '<section class="dh-rb dh-cb dh-cb--feature" id="free-course" data-dh-cb data-placement="' . esc_attr( $placement ) . '" data-lessons="' . esc_attr( wp_json_encode( $lessons ) ) . '">';
        $out .= '<div class="dh-cbf">';
        $out .= '<div class="dh-cbf__pitch">';
        $out .= '<p class="dh-cbf__eyebrow">Free email course</p>';
        $out .= '<h2 class="dh-cbf__title">Your dog&rsquo;s next good habit starts Tuesday</h2>';
        $out .= '<p class="dh-cbf__lead">One email a week customized to your dog&rsquo;s stage in life (puppy, teen, adult, or rescue). Learn more about the <a href="' . esc_url( get_permalink( self::LANDING_ID ) ) . '">dog training course</a>.</p>';
        $out .= '<div class="dh-cbf__inbox"><p class="dh-cbf__inbox-head"><span>Your inbox</span><span class="dh-cbf__for">' . esc_html( $start['label'] ) . '</span></p>';
        $out .= '<ol class="dh-cbf__mails" aria-live="polite">' . $rows . '</ol></div>';
        $out .= '<ul class="dh-cbf__trust"><li>One email each Tuesday</li><li>Unsubscribe anytime</li><li>No spam</li></ul>';
        $out .= '</div>';
        $out .= '<div class="dh-cbf__form">' . $form;
        $out .= '<p class="dh-cbf__after">Your welcome email comes right away, and your first lesson comes Tuesday.</p>';
        $out .= '<p class="dh-cbf__source">We do not sell your info. This is purely a helpful dog training resource for dog owners.</p>';
        $out .= '</div></div></section>';
        return $out;
    }

    public function render( $placement, $size = 'full' ) {
        if ( self::$rendered ) {
            return '';
        }
        $form_id = self::form_id();
        if ( ! $form_id ) {
            return '';
        }
        self::$rendered = true;
        $this->enqueue();

        if ( 'feature' === $size ) {
            return $this->render_feature( $placement, $form_id );
        }

        $title = 'Free dog training course by email';
        $lead  = 'slim' === $size
            ? 'One short lesson a week.'
            : 'One short lesson a week for your young puppy, teenage dog, adult dog, or rescue. Add your ZIP to see trainers near you who list each week\'s topic.';

        $out  = '<section class="dh-rb dh-cb dh-cb--' . esc_attr( $size ) . '" id="free-course" data-dh-cb data-placement="' . esc_attr( $placement ) . '">';
        $out .= '<div class="dh-rb__inner"><div class="dh-rb__card dh-cb__card">';
        $out .= '<div class="dh-rb__intro dh-cb__intro"><h2 class="dh-rb__title dh-cb__title">' . esc_html( $title ) . '</h2>';
        $out .= '<p class="dh-rb__lead dh-cb__lead">' . esc_html( $lead ) . '</p>';
        $out .= '<p class="dh-rb__note dh-cb__note">Free. One-click unsubscribe. <a href="' . esc_url( get_permalink( self::LANDING_ID ) ) . '">See the lessons</a></p></div>';
        $out .= '<div class="dh-rb__form dh-cb__form">' . do_shortcode( '[fluentform id="' . $form_id . '"]' ) . '</div>';
        $out .= '</div></div></section>';
        return $out;
    }

    public function landing_assets() {
        // The guides hub (DH_Guides_Hub) is built from the course page's components, so it loads the same files.
        if ( is_page( self::LANDING_ID ) || ( class_exists( 'DH_Guides_Hub' ) && is_page( DH_Guides_Hub::HUB_ID ) ) ) {
            $this->enqueue();
            $dir = __DIR__ . '/assets/';
            $url = DIRECTORY_HELPERS_URL . 'modules/course-box/assets/';
            wp_enqueue_style( 'dh-course-landing', $url . 'course-landing.css', array( 'dh-course-box' ), (string) filemtime( $dir . 'course-landing.css' ) );
            wp_enqueue_script( 'dh-course-landing', $url . 'course-landing.js', array( 'dh-course-box' ), (string) filemtime( $dir . 'course-landing.js' ), true );
        } elseif ( is_page() && self::is_guide( get_queried_object_id() ) ) {
            $this->enqueue_script();
        }
    }

    private function enqueue() {
        $or_dir = DIRECTORY_HELPERS_PATH . 'modules/owner-requests/assets/';
        $or_url = DIRECTORY_HELPERS_URL . 'modules/owner-requests/assets/';
        wp_enqueue_style( 'dh-or-box', $or_url . 'box.css', array(), (string) filemtime( $or_dir . 'box.css' ) );
        $dir = __DIR__ . '/assets/';
        $url = DIRECTORY_HELPERS_URL . 'modules/course-box/assets/';
        wp_enqueue_style( 'dh-course-box', $url . 'course-box.css', array( 'dh-or-box' ), (string) filemtime( $dir . 'course-box.css' ) );
        $this->enqueue_script();
    }

    private function enqueue_script() {
        $dir = __DIR__ . '/assets/';
        $url = DIRECTORY_HELPERS_URL . 'modules/course-box/assets/';
        wp_enqueue_script( 'dh-course-box', $url . 'course-box.js', array(), (string) filemtime( $dir . 'course-box.js' ), true );
        wp_add_inline_script( 'dh-course-box', 'window.dhCourseBox=' . wp_json_encode( array(
            'formId'    => self::form_id(),
            'placement' => is_page( self::LANDING_ID ) ? 'landing' : ( is_page() && self::is_guide( get_queried_object_id() ) ? 'guide' : 'other' ),
        ) ) . ';', 'before' );
    }
}
