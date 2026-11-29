<?php
/**
 * WP-CLI command: city-prices
 *
 * Real trainer prices on city pages (modules/city-prices).
 *
 *   wp directory-helpers city-prices import --file=<prices.json> [--dry-run]
 *       Store each profile's posted prices ({"<profile_id>":[{svc,unit,low,high,n}]})
 *       in _dh_price_points. Profiles missing from the file lose theirs.
 *   wp directory-helpers city-prices build [--dry-run] [--city=<post_id>]
 *       Work out every city page's table (its own trainers, plus what most trainers
 *       within 50 miles, in the state, or in the U.S. charge) into _dh_city_prices.
 *   wp directory-helpers city-prices on|off|status
 *   wp directory-helpers city-prices queue        Queue every city page for a purge.
 *   wp directory-helpers city-prices purge-next [--limit=100]
 *       Purge, re-warm and bump lastmod for the next queued pages. Never site-wide.
 */

if ( ! defined( 'WP_CLI' ) ) {
    return;
}

class DH_City_Prices_Command extends WP_CLI_Command {

    const QUEUE_OPTION = 'dh_city_prices_queue';
    const RADIUS_MILES = 50;
    const MIN_REGION   = 10; // priced trainers a region needs before it is used
    const MIN_ROW      = 3;  // trainers a regional row needs

    /**
     * @subcommand import
     * @when after_wp_load
     */
    public function import( $args, $assoc_args ) {
        global $wpdb;
        $file = isset( $assoc_args['file'] ) ? $assoc_args['file'] : '';
        $dry  = isset( $assoc_args['dry-run'] );
        $data = $file && is_readable( $file ) ? json_decode( file_get_contents( $file ), true ) : null;
        if ( ! is_array( $data ) ) {
            WP_CLI::error( 'Give --file a readable JSON file.' );
        }
        $services = DH_City_Prices::services();
        $set      = 0;
        $keep     = array();
        foreach ( $data as $pid => $items ) {
            $pid = (int) $pid;
            if ( get_post_type( $pid ) !== 'profile' ) {
                continue;
            }
            $clean = array();
            foreach ( (array) $items as $it ) {
                $key = ( isset( $it['svc'] ) ? $it['svc'] : '' ) . '|' . ( isset( $it['unit'] ) ? $it['unit'] : '' );
                if ( ! isset( $services[ $key ] ) ) {
                    continue;
                }
                $lo = (float) $it['low'];
                $hi = (float) $it['high'];
                if ( $lo < $services[ $key ]['min'] || $hi > $services[ $key ]['max'] || $lo > $hi ) {
                    continue;
                }
                $clean[ $key ] = array( $lo, $hi );
            }
            if ( ! $clean ) {
                continue;
            }
            $keep[] = $pid;
            $set++;
            if ( ! $dry ) {
                update_post_meta( $pid, DH_City_Prices::PROFILE_META, wp_slash( wp_json_encode( $clean ) ) );
            }
        }
        $old     = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", DH_City_Prices::PROFILE_META ) );
        $removed = array_diff( array_map( 'intval', $old ), $keep );
        if ( ! $dry ) {
            foreach ( $removed as $pid ) {
                delete_post_meta( $pid, DH_City_Prices::PROFILE_META );
            }
        }
        WP_CLI::success( sprintf( '%s%d profiles with usable prices, %d cleared.', $dry ? '[dry run] ' : '', $set, count( $removed ) ) );
    }

    /**
     * @subcommand build
     * @when after_wp_load
     */
    public function build( $args, $assoc_args ) {
        global $wpdb;
        $dry      = isset( $assoc_args['dry-run'] );
        $only     = isset( $assoc_args['city'] ) ? (int) $assoc_args['city'] : 0;
        $services = DH_City_Prices::services();

        // Priced, published, open profiles with their coordinates, state and review count.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID, pm.meta_value AS prices,
                    lat.meta_value AS lat, lng.meta_value AS lng,
                    gbp.meta_value AS gbp, rv.meta_value AS votes
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
             LEFT JOIN {$wpdb->postmeta} lat ON lat.post_id = p.ID AND lat.meta_key = 'latitude'
             LEFT JOIN {$wpdb->postmeta} lng ON lng.post_id = p.ID AND lng.meta_key = 'longitude'
             LEFT JOIN {$wpdb->postmeta} gbp ON gbp.post_id = p.ID AND gbp.meta_key = 'gbp_status'
             LEFT JOIN {$wpdb->postmeta} rv ON rv.post_id = p.ID AND rv.meta_key = 'rating_votes_count'
             WHERE p.post_type = 'profile' AND p.post_status = 'publish'
             GROUP BY p.ID",
            DH_City_Prices::PROFILE_META
        ) );
        $restricted = class_exists( 'DH_Profile_Status_Notice' ) ? array_map( 'intval', (array) DH_Profile_Status_Notice::restricted_profile_ids() ) : array();
        $profiles   = array();
        foreach ( $rows as $r ) {
            if ( in_array( $r->gbp, array( 'closed_forever', 'appears_closed' ), true ) || in_array( (int) $r->ID, $restricted, true ) ) {
                continue;
            }
            $prices = json_decode( $r->prices, true );
            if ( ! $prices ) {
                continue;
            }
            $profiles[ (int) $r->ID ] = array(
                'prices' => $prices,
                'lat'    => is_numeric( $r->lat ) ? (float) $r->lat : null,
                'lng'    => is_numeric( $r->lng ) ? (float) $r->lng : null,
                'votes'  => (int) $r->votes,
                'areas'  => array(),
                'state'  => '',
            );
        }
        if ( ! $profiles ) {
            WP_CLI::error( 'No priced profiles. Run city-prices import first.' );
        }

        // Area and state terms for those profiles.
        $ids = implode( ',', array_keys( $profiles ) );
        $tr  = $wpdb->get_results(
            "SELECT tr.object_id, tt.taxonomy, tt.term_id, t.slug
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ('area','state')
             INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
             WHERE tr.object_id IN ($ids)"
        );
        $by_area  = array();
        $by_state = array();
        foreach ( $tr as $r ) {
            $pid = (int) $r->object_id;
            if ( $r->taxonomy === 'area' ) {
                $by_area[ (int) $r->term_id ][] = $pid;
            } elseif ( $profiles[ $pid ]['state'] === '' ) {
                $profiles[ $pid ]['state'] = $r->slug;
                $by_state[ $r->slug ][]    = $pid;
            }
        }
        $all_ids = array_keys( $profiles );

        // City pages with their area term and coordinates.
        $cities = $wpdb->get_results(
            "SELECT p.ID, tt.term_id, t.slug, lat.meta_value AS lat, lng.meta_value AS lng
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'area'
             INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
             LEFT JOIN {$wpdb->termmeta} lat ON lat.term_id = tt.term_id AND lat.meta_key = 'latitude'
             LEFT JOIN {$wpdb->termmeta} lng ON lng.term_id = tt.term_id AND lng.meta_key = 'longitude'
             WHERE p.post_type = 'city-listing' AND p.post_status = 'publish'" . ( $only ? ' AND p.ID = ' . $only : '' ) . '
             GROUP BY p.ID'
        );

        $state_names = array();
        foreach ( get_terms( array( 'taxonomy' => 'state', 'hide_empty' => false ) ) as $t ) {
            $state_names[ $t->slug ] = $t->name;
        }

        $tally   = array( 'local3' => 0, 'local12' => 0, 'local0' => 0, 'radius' => 0, 'state' => 0, 'us' => 0, 'written' => 0 );
        $us_rows = $this->region_rows( $all_ids, $profiles, $services );
        foreach ( $cities as $c ) {
            $city  = DH_Taxonomy_Helpers::get_city_name( (int) $c->ID );
            $state = substr( strrchr( '-' . $c->slug, '-' ), 1 );
            $local = isset( $by_area[ (int) $c->term_id ] ) ? array_values( array_unique( $by_area[ (int) $c->term_id ] ) ) : array();

            // Region: 50 miles, else the state, else the U.S.
            $near = array();
            if ( is_numeric( $c->lat ) && is_numeric( $c->lng ) ) {
                $clat  = (float) $c->lat;
                $clng  = (float) $c->lng;
                $dlat  = self::RADIUS_MILES / 69.0;
                $dlng  = self::RADIUS_MILES / max( 1, 69.172 * cos( deg2rad( $clat ) ) );
                foreach ( $profiles as $pid => $p ) {
                    if ( $p['lat'] === null || abs( $p['lat'] - $clat ) > $dlat || abs( $p['lng'] - $clng ) > $dlng ) {
                        continue;
                    }
                    $d = 3959 * acos( min( 1, cos( deg2rad( $clat ) ) * cos( deg2rad( $p['lat'] ) ) * cos( deg2rad( $p['lng'] ) - deg2rad( $clng ) ) + sin( deg2rad( $clat ) ) * sin( deg2rad( $p['lat'] ) ) ) );
                    if ( $d <= self::RADIUS_MILES ) {
                        $near[] = $pid;
                    }
                }
            }
            if ( count( $near ) >= self::MIN_REGION ) {
                $scope  = 'radius';
                $label  = 'within ' . self::RADIUS_MILES . ' miles of ' . $city;
                $region = $this->region_rows( $near, $profiles, $services );
            } elseif ( isset( $by_state[ $state ] ) && count( $by_state[ $state ] ) >= self::MIN_REGION && isset( $state_names[ $state ] ) ) {
                $scope  = 'state';
                $label  = 'across ' . $state_names[ $state ];
                $region = $this->region_rows( $by_state[ $state ], $profiles, $services );
            } else {
                $scope  = 'us';
                $label  = 'across the U.S.';
                $region = $us_rows;
            }
            $tally[ $scope ]++;

            $out_rows = array();
            foreach ( $services as $key => $svc ) {
                $lo = null;
                $hi = null;
                $n  = 0;
                foreach ( $local as $pid ) {
                    if ( isset( $profiles[ $pid ]['prices'][ $key ] ) ) {
                        $pr = $profiles[ $pid ]['prices'][ $key ];
                        $lo = $lo === null ? $pr[0] : min( $lo, $pr[0] );
                        $hi = $hi === null ? $pr[1] : max( $hi, $pr[1] );
                        $n++;
                    }
                }
                $row = array( 'key' => $key, 'local' => $n ? array( $lo, $hi, $n ) : null, 'region' => isset( $region[ $key ] ) ? $region[ $key ] : null );
                if ( $row['local'] || $row['region'] ) {
                    $out_rows[] = $row;
                }
            }

            // Up to three local trainers as named examples, most reviewed first.
            usort( $local, function ( $a, $b ) use ( $profiles ) {
                return $profiles[ $b ]['votes'] - $profiles[ $a ]['votes'] ?: $a - $b;
            } );
            $examples = array();
            foreach ( array_slice( $local, 0, 3 ) as $pid ) {
                $items = array();
                foreach ( $services as $key => $svc ) {
                    if ( isset( $profiles[ $pid ]['prices'][ $key ] ) && count( $items ) < 3 ) {
                        $items[] = array( $key, $profiles[ $pid ]['prices'][ $key ][0], $profiles[ $pid ]['prices'][ $key ][1] );
                    }
                }
                $examples[] = array( 'id' => $pid, 'items' => $items );
            }

            $ln = count( $local );
            $tally[ $ln >= 3 ? 'local3' : ( $ln ? 'local12' : 'local0' ) ]++;
            $data = array( 'v' => 1, 'local_n' => $ln, 'scope' => $scope, 'region_label' => $label, 'rows' => $out_rows, 'examples' => $examples );
            if ( $only ) {
                WP_CLI::line( wp_json_encode( $data, JSON_PRETTY_PRINT ) );
            }
            if ( ! $dry && $out_rows ) {
                update_post_meta( (int) $c->ID, DH_City_Prices::CITY_META, wp_slash( wp_json_encode( $data ) ) );
                $tally['written']++;
            }
        }
        WP_CLI::success( sprintf(
            '%s%d city pages: %d with 3+ local priced trainers, %d with 1-2, %d with none. Region: %d within %d miles, %d state, %d U.S. Written: %d.',
            $dry ? '[dry run] ' : '', count( $cities ), $tally['local3'], $tally['local12'], $tally['local0'],
            $tally['radius'], self::RADIUS_MILES, $tally['state'], $tally['us'], $tally['written']
        ) );
    }

    /**
     * What most trainers in a set charge: the middle half (25th to 75th percentile)
     * of each trainer's midpoint price, rounded to $5 (or $25 from $1,000 up).
     */
    private function region_rows( $ids, $profiles, $services ) {
        $out = array();
        foreach ( $services as $key => $svc ) {
            $mids = array();
            foreach ( $ids as $pid ) {
                if ( isset( $profiles[ $pid ]['prices'][ $key ] ) ) {
                    $mids[] = ( $profiles[ $pid ]['prices'][ $key ][0] + $profiles[ $pid ]['prices'][ $key ][1] ) / 2;
                }
            }
            if ( count( $mids ) < self::MIN_ROW ) {
                continue;
            }
            sort( $mids );
            $q = function ( $p ) use ( $mids ) {
                $i = $p * ( count( $mids ) - 1 );
                $f = (int) floor( $i );
                $c = (int) ceil( $i );
                return $mids[ $f ] + ( $mids[ $c ] - $mids[ $f ] ) * ( $i - $f );
            };
            $step        = $q( 0.5 ) >= 1000 ? 25 : 5;
            $out[ $key ] = array( round( $q( 0.25 ) / $step ) * $step, round( $q( 0.75 ) / $step ) * $step, count( $mids ) );
        }
        return $out;
    }

    /**
     * @subcommand on
     * @when after_wp_load
     */
    public function on() {
        update_option( DH_City_Prices::OPTION, '1' );
        WP_CLI::success( 'City prices on. Pages show them as their cache is purged.' );
    }

    /**
     * @subcommand off
     * @when after_wp_load
     */
    public function off() {
        update_option( DH_City_Prices::OPTION, '0' );
        WP_CLI::success( 'City prices off. Pages return to the written table as their cache is purged.' );
    }

    /**
     * @subcommand status
     * @when after_wp_load
     */
    public function status() {
        global $wpdb;
        $queue = get_option( self::QUEUE_OPTION, array() );
        WP_CLI::line( 'Showing:   ' . ( get_option( DH_City_Prices::OPTION ) === '1' ? 'on' : 'off' ) );
        WP_CLI::line( 'Profiles:  ' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", DH_City_Prices::PROFILE_META ) ) . ' with posted prices' );
        WP_CLI::line( 'Cities:    ' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", DH_City_Prices::CITY_META ) ) . ' with a built table' );
        WP_CLI::line( 'Queue:     ' . ( empty( $queue['ids'] ) ? 'none' : (int) $queue['pos'] . ' of ' . count( $queue['ids'] ) . ' purged' ) );
        WP_CLI::line( 'Preview:   ?' . DH_City_Prices::PREVIEW_PARAM . '=' . DH_City_Prices::preview_key() );
    }

    /**
     * @subcommand queue
     * @when after_wp_load
     */
    public function queue() {
        global $wpdb;
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
             WHERE p.post_type = 'city-listing' AND p.post_status = 'publish' ORDER BY p.ID",
            DH_City_Prices::CITY_META
        ) ) );
        update_option( self::QUEUE_OPTION, array( 'ids' => $ids, 'pos' => 0 ), false );
        WP_CLI::success( count( $ids ) . ' city pages queued.' );
    }

    /**
     * @subcommand purge-next
     * @when after_wp_load
     */
    public function purge_next( $args, $assoc_args ) {
        $limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 100;
        if ( function_exists( 'exec' ) ) {
            exec( 'pgrep -f "directory-helpers [p]rime-all|directory-helpers [a]pply-ratings|[p]rime-cache.sh|search-test [p]urge"', $o, $rc );
            if ( $rc === 0 ) {
                WP_CLI::warning( 'Another cache job is running; skipped.' );
                WP_CLI::halt( 2 );
            }
        }
        $queue = get_option( self::QUEUE_OPTION, array() );
        $ids   = empty( $queue['ids'] ) ? array() : array_slice( $queue['ids'], (int) $queue['pos'], $limit );
        if ( ! $ids ) {
            WP_CLI::line( 'Queue empty.' );
            return;
        }
        DH_IndexNow_Helper::refresh_and_submit( $ids );
        foreach ( $ids as $id ) {
            do_action( 'litespeed_purge_post', (int) $id );
        }
        if ( method_exists( '\LiteSpeed\Core', 'kick_purge_queue' ) ) {
            \LiteSpeed\Core::kick_purge_queue();
        }
        foreach ( $ids as $id ) {
            do_action( 'dh_warm_url', get_permalink( $id ) );
        }
        $queue['pos'] = (int) $queue['pos'] + count( $ids );
        update_option( self::QUEUE_OPTION, $queue, false );
        WP_CLI::line( sprintf( 'Purged %d pages, %d of %d done.', count( $ids ), $queue['pos'], count( $queue['ids'] ) ) );
    }
}
