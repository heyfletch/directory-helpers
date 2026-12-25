<?php
/**
 * WP-CLI command: apply-ratings
 *
 * Applies a batch of Google rating/review-count changes produced by the
 * Mac-side fetcher (goodydoggy-ratings-refresh --nightly, omkar.cloud source) and
 * recalculates every affected city/state rank pool exactly once, with targeted
 * cache purging by post ID. Also writes the extra Google listing facts (hours,
 * fill-only phone/address/zip, working website for a dead one, additional
 * categories) with diff-only writes and a read-back of every value.
 *
 * Input file format:
 * {
 *   "generated_at": "2026-08-28T20:00:00Z",
 *   "changes": [
 *     { "id": 119446, "fields": { "rating_value": 4.8, "rating_votes_count": 123, "place_id": "ChIJ...",
 *                                  "hours": "Monday: 9am-7pm\n...", "url": "https://...", "url_replace": true } }
 *   ],
 *   "checked": [119446, ...],                 // every profile Google answered for: stamps _dh_ratings_checked_at
 *   "closed_flags": [ { "id": 1, "flag": "permanent|temporary|none" } ]   // _dh_gbp_closed_flag, never gbp_status
 * }
 *
 * Usage:
 *   wp directory-helpers apply-ratings --file=/path/changes.json --dry-run
 *   wp directory-helpers apply-ratings --file=/path/changes.json --offset=0 --limit=500
 *
 * Idempotent: values already on the profile are skipped, so resuming after an
 * interruption is just re-running the same file.
 */

if ( ! defined( 'WP_CLI' ) ) {
    return;
}

class DH_Apply_Ratings_Command extends WP_CLI_Command {

    const ALLOWED_FIELDS = array( 'rating_value', 'rating_votes_count', 'place_id', 'cid', 'hours', 'phone', 'url', 'address', 'zip', 'additional_categories' );
    const RANK_FIELDS    = array( 'rating_value', 'rating_votes_count' );
    // Written only when the profile's field is blank.
    const FILL_ONLY      = array( 'phone', 'address', 'zip' );
    // Trainer-given fields: never written inside the 365-day lock; featured profiles never get listing facts.
    const LOCKED_FIELDS  = array( 'phone', 'url', 'hours' );
    const FACT_FIELDS    = array( 'hours', 'phone', 'url', 'address', 'zip' );
    const LOCK_DAYS      = 365;
    const CHECKED_META   = '_dh_ratings_checked_at';
    const CLOSED_FLAG_META = '_dh_gbp_closed_flag';
    // Set to 'google' when this command writes hours, so the website re-read leaves Google's hours alone.
    const HOURS_SOURCE_META = '_dh_hours_source';

    /**
     * True when a trainer submitted anything through the update-profile form within the lock window.
     * Unreadable timestamps count as locked.
     */
    public static function trainer_locked( $pid ) {
        $newest  = 0;
        $touched = false;
        foreach ( array( 'ugc_submitted_date', 'update_request_last', 'update_request_last_unverified' ) as $k ) {
            $v = get_post_meta( $pid, $k, true );
            if ( $v === '' || $v === null || $v === false ) {
                continue;
            }
            $touched = true;
            $t       = strtotime( (string) $v );
            if ( $t ) {
                $newest = max( $newest, $t );
            }
        }
        if ( ! $touched ) {
            return false;
        }
        return ! $newest || ( time() - $newest ) < self::LOCK_DAYS * DAY_IN_SECONDS;
    }

    /** One meta value straight from the database, past every cache (used for read-back checks). */
    public static function db_meta( $pid, $key ) {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $pid, $key ) );
    }

    /** Stored additional_categories repeater as a plain list; $fresh reads past the cache. */
    public static function read_categories( $pid, $fresh = false ) {
        $n   = (int) ( $fresh ? self::db_meta( $pid, 'additional_categories' ) : get_post_meta( $pid, 'additional_categories', true ) );
        $out = array();
        for ( $i = 0; $i < $n; $i++ ) {
            $k     = "additional_categories_{$i}_category";
            $out[] = (string) ( $fresh ? self::db_meta( $pid, $k ) : get_post_meta( $pid, $k, true ) );
        }
        return $out;
    }

    /**
     * Apply batched rating changes and recalculate affected rank pools.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : Path to the changes JSON file (required)
     *
     * [--dry-run]
     * : Print every would-be write without changing anything
     *
     * [--offset=<n>]
     * : Skip the first n change rows (for chunked/trickled applies)
     *
     * [--limit=<n>]
     * : Process at most n change rows
     *
     * [--purge-throttle-ms=<n>]
     * : Sleep between purges so re-priming trickles (default 200)
     *
     * @when after_wp_load
     */
    public function __invoke( $args, $assoc_args ) {

        while ( ob_get_level() ) {
            ob_end_flush();
        }

        $file = isset( $assoc_args['file'] ) ? $assoc_args['file'] : '';
        if ( ! $file || ! file_exists( $file ) ) {
            WP_CLI::error( '--file=<changes.json> is required and must exist.' );
            return;
        }

        $dry_run     = isset( $assoc_args['dry-run'] );
        $offset      = isset( $assoc_args['offset'] ) ? max( 0, (int) $assoc_args['offset'] ) : 0;
        $limit       = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 0;
        $throttle_ms = isset( $assoc_args['purge-throttle-ms'] ) ? max( 0, (int) $assoc_args['purge-throttle-ms'] ) : 200;

        $data = json_decode( file_get_contents( $file ), true );
        if ( ! is_array( $data ) || ! isset( $data['changes'] ) || ! is_array( $data['changes'] ) ) {
            WP_CLI::error( 'Invalid JSON: expected an object with a "changes" array.' );
            return;
        }

        $changes = $data['changes'];
        $total   = count( $changes );
        if ( $offset || $limit ) {
            $changes = array_slice( $changes, $offset, $limit ? $limit : null );
        }

        WP_CLI::line( '=== Apply Ratings ===' );
        WP_CLI::line( 'File: ' . $file . ( isset( $data['generated_at'] ) ? ' (generated ' . $data['generated_at'] . ')' : '' ) );
        WP_CLI::line( 'Rows: ' . count( $changes ) . " of {$total} (offset {$offset})" );
        WP_CLI::line( 'Dry run: ' . ( $dry_run ? 'Yes' : 'No' ) );
        WP_CLI::line( '' );

        // ── Phase 1: field writes ─────────────────────────────────────────────
        $applied       = 0;
        $skipped       = 0;
        $rank_affected = array(); // published profiles whose rating/votes changed
        $written       = array(); // published profiles that got ANY field write (for IndexNow and purge)
        $verify_fail   = array();
        $url_changed   = 0;

        foreach ( $changes as $row ) {
            $pid  = isset( $row['id'] ) ? (int) $row['id'] : 0;
            $post = $pid ? get_post( $pid ) : null;

            if ( ! $post || $post->post_type !== 'profile' || ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
                WP_CLI::warning( "Skip {$pid}: not a live profile." );
                $skipped++;
                continue;
            }

            $fields     = isset( $row['fields'] ) && is_array( $row['fields'] ) ? $row['fields'] : array();
            $wrote_any  = false;
            $rank_touch = false;
            $locked     = self::trainer_locked( $pid );
            $featured   = (float) get_post_meta( $pid, 'featured', true ) > 0;
            $url_wrote  = false;

            foreach ( $fields as $key => $value ) {
                if ( ! in_array( $key, self::ALLOWED_FIELDS, true ) ) {
                    continue;
                }
                // Never blank an existing value from a batch file.
                if ( $value === '' || $value === null || $value === array() ) {
                    continue;
                }
                if ( in_array( $key, self::FACT_FIELDS, true ) && $featured ) {
                    WP_CLI::line( "{$pid} {$key}: skipped (featured profile)" );
                    continue;
                }
                if ( in_array( $key, self::LOCKED_FIELDS, true ) && $locked ) {
                    WP_CLI::line( "{$pid} {$key}: skipped (trainer-given lock)" );
                    continue;
                }
                if ( $key === 'additional_categories' ) {
                    $value   = array_values( array_filter( array_map( 'strval', (array) $value ), 'strlen' ) );
                    $current = self::read_categories( $pid );
                    if ( ! $value || $current === $value ) {
                        continue;
                    }
                    WP_CLI::line( ( $dry_run ? '[dry] ' : '' ) . "{$pid} {$key}: [" . implode( '|', $current ) . '] -> [' . implode( '|', $value ) . ']' );
                    if ( ! $dry_run ) {
                        $rows = array();
                        foreach ( $value as $c ) {
                            $rows[] = array( 'category' => $c );
                        }
                        update_field( 'additional_categories', $rows, $pid );
                        if ( self::read_categories( $pid, true ) !== $value ) {
                            $verify_fail[] = "{$pid} {$key}";
                        }
                    }
                    $wrote_any = true;
                    continue;
                }
                $current = get_post_meta( $pid, $key, true );
                if ( (string) $current === (string) $value ) {
                    continue;
                }
                if ( in_array( $key, self::FILL_ONLY, true ) && trim( (string) $current ) !== '' ) {
                    WP_CLI::line( "{$pid} {$key}: skipped (filled, never overwritten)" );
                    continue;
                }
                if ( $key === 'url' ) {
                    $status = (string) get_post_meta( $pid, '_dh_url_status', true );
                    if ( trim( (string) $current ) !== '' && $status !== 'broken' ) {
                        WP_CLI::line( "{$pid} url: skipped (working url, never overwritten)" );
                        continue;
                    }
                    $url_wrote = true;
                }
                WP_CLI::line( ( $dry_run ? '[dry] ' : '' ) . "{$pid} {$key}: '" . str_replace( "\n", ' / ', (string) $current ) . "' -> '" . str_replace( "\n", ' / ', (string) $value ) . "'" );
                if ( ! $dry_run ) {
                    update_field( $key, $value, $pid );
                    if ( self::db_meta( $pid, $key ) !== (string) $value ) {
                        $verify_fail[] = "{$pid} {$key}";
                    }
                    if ( $key === 'hours' ) {
                        update_post_meta( $pid, self::HOURS_SOURCE_META, 'google' );
                    }
                }
                $wrote_any = true;
                if ( in_array( $key, self::RANK_FIELDS, true ) ) {
                    $rank_touch = true;
                }
            }

            // A website written over a dead or blank one: mark it loaded and clear the re-read stamps so the next
            // nightly re-read reads the new site.
            if ( $url_wrote && ! $dry_run ) {
                update_post_meta( $pid, '_dh_url_status', 'ok' );
                update_post_meta( $pid, '_dh_url_status_code', 200 );
                update_post_meta( $pid, '_dh_url_checked', gmdate( 'Y-m-d H:i:s' ) );
                delete_post_meta( $pid, '_dh_site_hash' );
                delete_post_meta( $pid, '_dh_reread_at' );
                $url_changed++;
            }

            if ( $wrote_any ) {
                if ( ! $dry_run ) {
                    update_field( 'last_updated_ai', current_time( 'mysql' ), $pid );
                }
                $applied++;
                if ( $post->post_status === 'publish' ) {
                    $written[ $pid ] = true;
                }
            }
            if ( $rank_touch && $post->post_status === 'publish' ) {
                $rank_affected[ $pid ] = true;
            }
        }

        // ── Closed flags (never gbp_status: banner and unpublish stay human calls) ──
        $flags_set = 0;
        foreach ( ( isset( $data['closed_flags'] ) && is_array( $data['closed_flags'] ) ) ? $data['closed_flags'] : array() as $cf ) {
            $cpid = isset( $cf['id'] ) ? (int) $cf['id'] : 0;
            $flag = isset( $cf['flag'] ) ? (string) $cf['flag'] : '';
            if ( ! $cpid || get_post_type( $cpid ) !== 'profile' || ! in_array( $flag, array( 'permanent', 'temporary', 'none' ), true ) ) {
                continue;
            }
            $cur = (string) get_post_meta( $cpid, self::CLOSED_FLAG_META, true );
            if ( ( $flag === 'none' && $cur === '' ) || $cur === $flag ) {
                continue;
            }
            WP_CLI::line( ( $dry_run ? '[dry] ' : '' ) . "{$cpid} closed flag: '{$cur}' -> '{$flag}'" );
            if ( ! $dry_run ) {
                if ( $flag === 'none' ) {
                    delete_post_meta( $cpid, self::CLOSED_FLAG_META );
                } else {
                    update_post_meta( $cpid, self::CLOSED_FLAG_META, $flag );
                }
            }
            $flags_set++;
        }

        // ── Last-checked stamps: the nightly rotation reads these ───────────────
        $stamped = 0;
        if ( ! $offset && ! $limit && isset( $data['checked'] ) && is_array( $data['checked'] ) ) {
            $now = gmdate( 'Y-m-d H:i:s' );
            foreach ( $data['checked'] as $cpid ) {
                $cpid = (int) $cpid;
                if ( $cpid && get_post_type( $cpid ) === 'profile' ) {
                    if ( ! $dry_run ) {
                        update_post_meta( $cpid, self::CHECKED_META, $now );
                    }
                    $stamped++;
                }
            }
        }
        WP_CLI::line( '' );
        WP_CLI::line( "Closed flags changed: {$flags_set}. Last-checked stamps " . ( $dry_run ? 'that would be written: ' : 'written: ' ) . "{$stamped}. Websites replaced or filled: {$url_changed}." );

        WP_CLI::line( '' );
        WP_CLI::line( "Fields applied on {$applied} profiles ({$skipped} skipped, " . count( $rank_affected ) . ' rank-affected).' );

        // ── Freshness: bump post_modified + one batched IndexNow submit ───────
        // update_field() writes meta only, so without this the sitemap keeps serving a
        // stale lastmod and nothing is ever announced. One batch, not one ping per profile.
        if ( ! $dry_run && ! empty( $written ) ) {
            WP_CLI::line( '' );
            WP_CLI::line( '=== Freshness (post_modified + IndexNow) ===' );
            if ( class_exists( 'DH_IndexNow_Helper' ) ) {
                $freshness = DH_IndexNow_Helper::refresh_and_submit( array_keys( $written ) );
                $sent      = count( $freshness['submitted'] );
                $ok        = ! empty( $freshness['result']['success'] );
                WP_CLI::line( 'Bumped post_modified on ' . count( $freshness['touched'] ) . ' profiles; submitted ' . $sent . ' URLs to IndexNow (' . ( $ok ? 'OK' : 'FAILED' ) . ').' );
            } else {
                WP_CLI::warning( 'DH_IndexNow_Helper missing - post_modified not bumped, nothing sent to IndexNow.' );
            }
        }

        if ( $dry_run ) {
            WP_CLI::success( 'Dry run complete - nothing written.' );
            return;
        }
        if ( empty( $rank_affected ) ) {
            // Non-rank writes (hours, phone, categories...): purge only those profile pages, by post ID.
            foreach ( array_keys( $written ) as $purge_id ) {
                do_action( 'litespeed_purge_post', (int) $purge_id );
                if ( $throttle_ms ) {
                    usleep( $throttle_ms * 1000 );
                }
            }
            WP_CLI::line( 'Purged ' . count( $written ) . ' profile pages (no rank-affecting changes).' );
            if ( $verify_fail ) {
                WP_CLI::error( 'VERIFY FAIL (read-back differs): ' . implode( ', ', $verify_fail ) );
            }
            WP_CLI::success( 'Done - no rank-affecting changes.' );
            return;
        }

        // ── Phase 2: recalc each affected pool once ───────────────────────────
        WP_CLI::line( '' );
        WP_CLI::line( '=== Recalculating Rank Pools ===' );

        $area_terms  = array(); // term_id => WP_Term
        $state_terms = array(); // term_id => WP_Term
        foreach ( array_keys( $rank_affected ) as $pid ) {
            $terms = get_the_terms( $pid, 'area' );
            if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
                foreach ( $terms as $t ) {
                    $area_terms[ $t->term_id ] = $t;
                }
            }
            $primary_state = DH_Taxonomy_Helpers::get_primary_state_term( $pid );
            if ( $primary_state ) {
                $state_terms[ $primary_state->term_id ] = $primary_state;
            }
        }

        WP_CLI::line( count( $area_terms ) . ' city pools, ' . count( $state_terms ) . ' state pools.' );

        $rank_changed = array(); // pid => true, across every pool

        foreach ( $area_terms as $term ) {
            $pool = self::city_pool( $term->term_id );
            if ( empty( $pool ) ) {
                continue;
            }
            $changed = DH_Profile_Rankings::recalc_pool( $pool, 'city_rank', $term->term_id );
            foreach ( $changed as $pid ) {
                $rank_changed[ $pid ] = true;
            }
            WP_CLI::line( "  {$term->name}: " . count( $pool ) . ' in pool, ' . count( $changed ) . ' ranks moved' );
        }

        foreach ( $state_terms as $term ) {
            $pool = self::state_pool( $term->term_id );
            if ( empty( $pool ) ) {
                continue;
            }
            $changed = DH_Profile_Rankings::recalc_pool( $pool, 'state_rank' );
            foreach ( $changed as $pid ) {
                $rank_changed[ $pid ] = true;
            }
            WP_CLI::line( "  {$term->name} (state): " . count( $pool ) . ' in pool, ' . count( $changed ) . ' ranks moved' );
        }

        // ── Phase 3: targeted purge ───────────────────────────────────────────
        WP_CLI::line( '' );
        WP_CLI::line( '=== Purging (targeted) ===' );

        $purge_ids = array_keys( $rank_affected + $rank_changed + $written );

        foreach ( $area_terms as $term ) {
            $listing = self::listing_for_term( 'city-listing', 'area', $term->term_id );
            if ( $listing ) {
                $purge_ids[] = $listing;
            }
        }
        foreach ( $state_terms as $term ) {
            $listing = self::listing_for_term( 'state-listing', 'state', $term->term_id );
            if ( $listing ) {
                $purge_ids[] = $listing;
            }
        }

        $purge_ids = array_values( array_unique( array_map( 'intval', $purge_ids ) ) );
        foreach ( $purge_ids as $purge_id ) {
            do_action( 'litespeed_purge_post', $purge_id );
            if ( $throttle_ms ) {
                usleep( $throttle_ms * 1000 );
            }
        }

        WP_CLI::line( 'Purged ' . count( $purge_ids ) . ' pages (profiles + affected listings), throttled ' . $throttle_ms . 'ms.' );
        if ( $verify_fail ) {
            WP_CLI::error( 'VERIFY FAIL (read-back differs): ' . implode( ', ', $verify_fail ) );
        }
        WP_CLI::success( "Applied {$applied} profiles; " . count( $rank_changed ) . ' rank changes across ' . ( count( $area_terms ) + count( $state_terms ) ) . ' pools.' );
    }

    /**
     * Published profile IDs tagged with the given area term.
     */
    public static function city_pool( $term_id ) {
        global $wpdb;
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "
            SELECT DISTINCT p.ID
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
            INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                AND tt.taxonomy = 'area' AND tt.term_id = %d
            WHERE p.post_type = 'profile'
              AND p.post_status = 'publish'
        ", $term_id ) ) );
    }

    /**
     * Published profile IDs whose PRIMARY state is the given state term.
     */
    public static function state_pool( $term_id ) {
        global $wpdb;
        $all_ids = $wpdb->get_col( $wpdb->prepare( "
            SELECT DISTINCT p.ID
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
            INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                AND tt.taxonomy = 'state' AND tt.term_id = %d
            WHERE p.post_type = 'profile'
              AND p.post_status = 'publish'
        ", $term_id ) );

        $pool = array();
        foreach ( $all_ids as $pid ) {
            $primary = DH_Taxonomy_Helpers::get_primary_state_term( (int) $pid );
            if ( $primary && (int) $primary->term_id === (int) $term_id ) {
                $pool[] = (int) $pid;
            }
        }
        return $pool;
    }

    /**
     * The single listing post for a term, or 0.
     */
    public static function listing_for_term( $post_type, $taxonomy, $term_id ) {
        $ids = get_posts( array(
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'tax_query'      => array(
                array(
                    'taxonomy' => $taxonomy,
                    'field'    => 'term_id',
                    'terms'    => $term_id,
                ),
            ),
        ) );
        return ! empty( $ids ) ? (int) $ids[0] : 0;
    }
}
