<?php
/**
 * WP-CLI command: search-test
 *
 * The Search Plan title test ended 2026-12-15 (modules/search-test). These commands end it, report
 * its groups, and refresh the pages that changed.
 *
 * Usage:
 *   wp directory-helpers search-test end                     (mark the test ended, queue every changed page)
 *   wp directory-helpers search-test status
 *   wp directory-helpers search-test export --file=<path>    (every city and profile with its group, for reporting)
 *   wp directory-helpers search-test purge-next --limit=100  (purge and warm the next queued pages, never site-wide)
 */

if ( ! defined( 'WP_CLI' ) ) {
    return;
}

class DH_Search_Test_Command extends WP_CLI_Command {

    /**
     * End the test and queue every city page and every former test profile for refreshing.
     *
     * @when after_wp_load
     */
    public function end( $args, $assoc_args ) {
        $opt = get_option( DH_Search_Test::OPTION, array() );
        if ( empty( $opt['status'] ) || $opt['status'] !== 'on' ) {
            WP_CLI::error( 'The test is not running.' );
        }
        $ids            = $this->build_queue();
        $opt['status']  = 'ended';
        $opt['stopped'] = wp_date( 'Y-m-d' );
        update_option( DH_Search_Test::OPTION, $opt, true );
        update_option( DH_Search_Test::CLEANUP_OPTION, '1', true );
        update_option( DH_Search_Test::QUEUE_OPTION, array( 'mode' => 'end', 'ids' => $ids, 'pos' => 0, 'built' => wp_date( 'c' ) ), false );
        WP_CLI::success( sprintf( 'Test ended. %d pages queued.', count( $ids ) ) );
    }

    /**
     * Show the test state, group sizes and purge progress.
     *
     * @when after_wp_load
     */
    public function status( $args, $assoc_args ) {
        $opt   = get_option( DH_Search_Test::OPTION, array() );
        $queue = get_option( DH_Search_Test::QUEUE_OPTION, array() );
        $groups = array( 'test' => 0, 'control' => 0 );
        foreach ( $this->published( 'city-listing' ) as $cid ) {
            $g = DH_Search_Test::group_for_area( DH_Search_Test::area_slug( get_post( $cid ) ) );
            if ( $g ) {
                $groups[ $g ]++;
            }
        }
        WP_CLI::line( 'Status:        ' . ( isset( $opt['status'] ) ? $opt['status'] : 'not set' ) . ( ! empty( $opt['started'] ) ? ' (started ' . $opt['started'] . ')' : '' ) );
        WP_CLI::line( 'Salt:          ' . ( ! empty( $opt['salt'] ) ? $opt['salt'] : '-' ) );
        WP_CLI::line( 'Cities:        ' . $groups['test'] . ' test, ' . $groups['control'] . ' control' );
        WP_CLI::line( 'Year cleanup:  ' . ( get_option( DH_Search_Test::CLEANUP_OPTION ) ? 'on' : 'off' ) );
        WP_CLI::line( 'Queue:         ' . ( empty( $queue['ids'] ) ? 'empty' : sprintf( '%s, %d of %d purged', $queue['mode'], $queue['pos'], count( $queue['ids'] ) ) ) );
    }

    /**
     * Write every published city page and profile with its area and group, for reporting.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : TSV output path
     *
     * @when after_wp_load
     */
    public function export( $args, $assoc_args ) {
        $fh = fopen( $assoc_args['file'], 'w' );
        if ( ! $fh ) {
            WP_CLI::error( 'Cannot write ' . $assoc_args['file'] );
        }
        fwrite( $fh, "post_id\tpost_type\tpath\tarea\tgroup\tfeatured\n" );
        $n = 0;
        foreach ( array( 'city-listing', 'profile' ) as $type ) {
            foreach ( $this->published( $type ) as $id ) {
                $post = get_post( $id );
                $slug = DH_Search_Test::area_slug( $post );
                fwrite( $fh, implode( "\t", array(
                    $id,
                    $type,
                    wp_make_link_relative( get_permalink( $post ) ),
                    $slug,
                    DH_Search_Test::group_for_area( $slug ),
                    ( $type === 'profile' && DH_Search_Test::is_featured( $id ) ) ? 1 : 0,
                ) ) . "\n" );
                $n++;
            }
        }
        fclose( $fh );
        WP_CLI::success( "Wrote $n rows to " . $assoc_args['file'] );
    }

    /**
     * Purge and re-warm the next pages in the queue.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : Pages to purge (default 100)
     *
     * @subcommand purge-next
     * @when after_wp_load
     */
    public function purge_next( $args, $assoc_args ) {
        $limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 100;
        $queue = get_option( DH_Search_Test::QUEUE_OPTION, array() );
        $ids   = empty( $queue['ids'] ) ? array() : array_slice( $queue['ids'], (int) $queue['pos'], $limit );
        if ( ! $ids ) {
            WP_CLI::line( 'Queue empty.' );
            return;
        }
        foreach ( $ids as $id ) {
            do_action( 'litespeed_purge_post', (int) $id );
        }
        // A WP-CLI purge only reaches LiteSpeed through a later web request: send it now,
        // then warm the fresh pages.
        if ( method_exists( '\LiteSpeed\Core', 'kick_purge_queue' ) ) {
            \LiteSpeed\Core::kick_purge_queue();
        }
        foreach ( $ids as $id ) {
            if ( get_post_status( $id ) === 'publish' ) {
                do_action( 'dh_warm_url', get_permalink( $id ) );
            }
        }
        $queue['pos'] = (int) $queue['pos'] + count( $ids );
        update_option( DH_Search_Test::QUEUE_OPTION, $queue, false );
        WP_CLI::line( sprintf( 'Purged %d pages, %d of %d done.', count( $ids ), $queue['pos'], count( $queue['ids'] ) ) );
    }

    /**
     * Every city page, then every former test profile.
     *
     * @return int[]
     */
    private function build_queue() {
        $profiles = array_filter( $this->published( 'profile' ), function ( $id ) {
            return DH_Search_Test::was_test_profile( get_post( $id ) );
        } );
        return array_map( 'intval', array_merge( $this->published( 'city-listing' ), array_values( $profiles ) ) );
    }

    /**
     * @param string $type
     * @return int[]
     */
    private function published( $type ) {
        return get_posts( array(
            'post_type'      => $type,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ) );
    }
}
