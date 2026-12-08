<?php
/**
 * Owner Requests: settings.
 *
 * One option holds every switch. The two that matter before launch:
 *  - preview_only (on): the box renders, the form accepts submissions and the
 *    token pages answer only for logged-in users with manage_options.
 *  - dry_run (on): every outbound email is written to the events table as the
 *    message it would have been, and nothing is sent.
 *
 * Lanes: A (trainers who gave their own email) and B (an email in the profile
 * data that looks like the trainer's own) have sender code. Lane C has none,
 * so no setting can switch it on.
 *
 * @package Directory_Helpers
 * @subpackage Owner_Requests
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DH_OR_Settings {

    const OPTION = 'dh_or_settings';

    /** Lanes that have sending code in this build. */
    const LANES_BUILT = array( 'A', 'B' );

    public static function defaults() {
        return array(
            'preview_only'       => 1,
            'dry_run'            => 1,
            'kill_switch'        => 0,
            'paused_lanes'       => array(),
            'active_lanes'       => array( 'A' ),
            'auto_inject'        => 1,
            'form_id'            => 0,
            // Caps Joe approved (wave one questions 3 and 4).
            'max_trainers'       => 5,
            'trainer_weekly_cap' => 3,
            'owner_email_day'    => 1,
            'owner_email_week'   => 3,
            'ip_day'             => 3,
            'retention_months'   => 24,
            // Joe, Dec 8: each trainer's own service radius, never under 10 miles or over 30; "at least three".
            'radii'              => array( 10, 30 ),
            'min_trainers'       => 3,
            // Not approved by Joe: 0 means no per-ZIP cap.
            'zip_day'            => 0,
            // Input limits chosen for the build, listed in the report for Joe.
            'text_min'           => 15,
            'text_max'           => 1000,
            // Needed before any real send (CAN-SPAM); Joe supplies it.
            'postal_address'     => '',
            'from_name'          => 'Goody Doggy',
            'from_email'         => 'no-reply@goodydoggy.com',
            // Joe's test address (Nov 4): its requests are marked test and every trainer email goes to test_inbox instead of the trainer.
            'test_senders'       => array( 'joefletcher@gmail.com' ),
            'test_inbox'         => 'joe@goodydoggy.com',
            // The "Did you hire?" email to dog owners at day 14 stays off until Joe approves its wording.
            'hire_ask'           => 0,
        );
    }

    /** Is this dog owner email one of Joe's test addresses? */
    public static function is_test_sender( $email ) {
        return in_array( strtolower( trim( (string) $email ) ), array_map( 'strtolower', (array) self::get( 'test_senders' ) ), true );
    }

    public static function all() {
        $saved = get_option( self::OPTION, array() );
        return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
    }

    public static function get( $key ) {
        $all = self::all();
        return isset( $all[ $key ] ) ? $all[ $key ] : null;
    }

    public static function update( array $values ) {
        $clean = array_intersect_key( $values, self::defaults() );
        update_option( self::OPTION, array_merge( self::all(), $clean ), false );
    }

    /** True when real visitors may use the box, form and token pages. */
    public static function public_open() {
        return ! self::get( 'preview_only' );
    }

    /** May the current visitor see the box and use the form right now? */
    public static function visitor_allowed() {
        return self::public_open() || current_user_can( 'manage_options' );
    }

    public static function dry_run() {
        return (bool) self::get( 'dry_run' );
    }

    public static function lane_active( $lane ) {
        if ( self::get( 'kill_switch' ) ) {
            return false;
        }
        if ( ! in_array( $lane, self::LANES_BUILT, true ) ) {
            return false;
        }
        if ( in_array( strtoupper( $lane ), array_map( 'strtoupper', (array) self::get( 'paused_lanes' ) ), true ) ) {
            return false;
        }
        return in_array( $lane, (array) self::get( 'active_lanes' ), true );
    }

    /** @return string[] Lanes that may send right now. */
    public static function active_lanes() {
        $out = array();
        foreach ( self::LANES_BUILT as $lane ) {
            if ( self::lane_active( $lane ) ) {
                $out[] = $lane;
            }
        }
        return $out;
    }

    public static function paused() {
        return empty( self::active_lanes() );
    }
}
