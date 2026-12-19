<?php
defined( 'ABSPATH' ) || exit;

/**
 * Media in the cloud
 * ==================
 * Serve the media library from the owner's storage (Amazon S3, Cloudflare R2,
 * Spaces, Wasabi…) through OrchaSync, without ever rewriting the database.
 *
 *  1. The plugin sends `media.offload` with every file of an image (the
 *     original, every size, the pre-scaled original) to OrchaSync.
 *  2. OrchaSync copies them, checks each copy, and calls back
 *     POST /wp-json/orchasync/v1/media-cloud with the public address of each file.
 *  3. Only when every file of an image is confirmed is it recorded in the
 *     {prefix}orchasync_cloud_files table, and its addresses are swapped as pages are
 *     shown: WordPress's own image functions, post content, and a final pass
 *     over the page for anything else (page builders).
 *
 * "Serve media from: This site" turns every swap off at once: that's the undo.
 * Local files stay unless the owner removes them in "Free up space", which
 * checks each cloud copy again first.
 */
class OrchaSync_Cloud_Media {

    const OPTION      = 'orchasync_cloud_media';
    const TABLE       = 'orchasync_cloud_files';
    const DB_VERSION  = '1';
    const META        = '_orchasync_cloud';        // [status, error, at]
    const STATUS      = '_orchasync_cloud_status'; // queued | sent | cloud | failed | skipped
    const PAGE        = 'orchasync-cloud-media';
    const GROUP       = 'orchasync-cloud';
    const BATCH       = 10;                 // images per event (OrchaSync takes at most 10)
    const MAX_FILES   = 140;                // files per event (OrchaSync takes at most 150)
    const EVENTS_RUN  = 5;                  // events per background job
    const SKIP_PREFIX = 'woocommerce_uploads/'; // private downloads stay on the site

    /** @var array<string,string>|null path => cloud url, for this request */
    private static $map_cache = [];

    public static function init() {
        self::maybe_create_table();

        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 30 );
        add_action( 'admin_post_orchasync_cloud_media', [ __CLASS__, 'handle_post' ] );

        add_action( 'orchasync_cloud_offload_one', [ __CLASS__, 'offload_one' ], 10, 1 );
        add_action( 'orchasync_cloud_bulk', [ __CLASS__, 'bulk_step' ] );
        add_action( 'orchasync_cloud_restore', [ __CLASS__, 'restore_step' ] );
        add_action( 'orchasync_cloud_free', [ __CLASS__, 'free_step' ] );
        add_action( 'orchasync_cloud_return', [ __CLASS__, 'return_step' ] );

        // Media Library (list view): a Cloud column and bulk actions.
        add_filter( 'manage_media_columns', [ __CLASS__, 'media_columns' ] );
        add_action( 'manage_media_custom_column', [ __CLASS__, 'media_column' ], 10, 2 );
        add_filter( 'bulk_actions-upload', [ __CLASS__, 'media_bulk_actions' ] );
        add_filter( 'handle_bulk_actions-upload', [ __CLASS__, 'media_bulk_handle' ], 10, 3 );
        add_action( 'admin_notices', [ __CLASS__, 'media_notice' ] );

        if ( self::opt( 'copy_new' ) ) {
            add_filter( 'wp_update_attachment_metadata', [ __CLASS__, 'on_metadata' ], 20, 2 );
        }
        add_action( 'delete_attachment', [ __CLASS__, 'on_delete' ], 5, 1 );

        if ( self::serving_cloud() ) {
            add_filter( 'wp_get_attachment_url', [ __CLASS__, 'filter_attachment_url' ], 99, 2 );
            add_filter( 'wp_get_attachment_image_src', [ __CLASS__, 'filter_image_src' ], 99, 4 );
            add_filter( 'wp_calculate_image_srcset', [ __CLASS__, 'filter_srcset' ], 99, 5 );
            add_filter( 'the_content', [ __CLASS__, 'rewrite_html' ], 999 );
            // The whole page (page builders) through WordPress' own page
            // output buffer, from WordPress 6.9. Before that, post content
            // is still rewritten by the filter above.
            if ( self::opt( 'page_pass', true ) && function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
                add_filter( 'wp_template_enhancement_output_buffer', [ __CLASS__, 'rewrite_page' ] );
            }
        }
    }

    // ── Settings ─────────────────────────────────────────────────────────────

    public static function opt( $key, $default = false ) {
        $o = get_option( self::OPTION, [] );
        return is_array( $o ) && array_key_exists( $key, $o ) ? $o[ $key ] : $default;
    }

    private static function set_opt( array $values ) {
        $o = get_option( self::OPTION, [] );
        update_option( self::OPTION, array_merge( is_array( $o ) ? $o : [], $values ), false );
    }

    public static function serving_cloud() {
        return self::opt( 'serve', 'local' ) === 'cloud';
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function maybe_create_table() {
        if ( get_option( 'orchasync_cloud_db_version' ) === self::DB_VERSION ) {
            return;
        }
        global $wpdb;
        $table = self::table();
        $sql   = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            attachment_id BIGINT(20) UNSIGNED NOT NULL,
            path VARCHAR(191) NOT NULL,
            cloud_url TEXT NOT NULL,
            size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            local_removed TINYINT(1) NOT NULL DEFAULT 0,
            verified_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY path (path),
            KEY attachment_id (attachment_id)
        ) {$wpdb->get_charset_collate()};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        update_option( 'orchasync_cloud_db_version', self::DB_VERSION, false );
    }

    // ── What to send ─────────────────────────────────────────────────────────

    /**
     * Every file of an attachment, relative to the uploads folder.
     *
     * @return array{files: list<array{path:string,url:string,size:int}>, missing: list<string>}|null  null = not eligible
     */
    public static function files_of( $id, $from_cloud = false ) {
        $main = (string) get_post_meta( $id, '_wp_attached_file', true );
        if ( $main === '' || strpos( $main, self::SKIP_PREFIX ) === 0 || preg_match( '#^(https?:)?//#', $main ) ) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $dir     = dirname( $main ) === '.' ? '' : dirname( $main ) . '/';
        $meta    = wp_get_attachment_metadata( $id );
        $meta    = is_array( $meta ) ? $meta : [];

        $paths = [ $main ];
        if ( ! empty( $meta['original_image'] ) ) {
            $paths[] = $dir . $meta['original_image'];
        }
        foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
            if ( ! empty( $size['file'] ) ) {
                $paths[] = $dir . $size['file'];
            }
        }
        $paths = array_values( array_unique( $paths ) );

        $known = $from_cloud ? self::rows_for( $id ) : [];
        $files = [];
        $missing = [];
        foreach ( $paths as $path ) {
            if ( strlen( $path ) > 191 ) {
                $missing[] = $path . ' (path too long)';
                continue;
            }
            $local = trailingslashit( $uploads['basedir'] ) . $path;
            if ( file_exists( $local ) ) {
                $files[] = [ 'path' => $path, 'url' => trailingslashit( $uploads['baseurl'] ) . self::encode_path( $path ), 'size' => (int) filesize( $local ) ];
            } elseif ( isset( $known[ $path ] ) ) {
                // Moving cloud to cloud after the local copy was removed.
                $files[] = [ 'path' => $path, 'url' => $known[ $path ]->cloud_url, 'size' => (int) $known[ $path ]->size ];
            } else {
                $missing[] = $path;
            }
        }
        return [ 'files' => $files, 'missing' => $missing ];
    }

    private static function encode_path( $path ) {
        return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
    }

    /** @return array<string, object> path => row */
    private static function rows_for( $id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE attachment_id = %d', self::table(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        $out  = [];
        foreach ( (array) $rows as $r ) {
            $out[ $r->path ] = $r;
        }
        return $out;
    }

    private static function set_state( $id, $status, $error = '' ) {
        update_post_meta( $id, self::META, [ 'status' => $status, 'error' => $error, 'at' => time() ] );
        update_post_meta( $id, self::STATUS, $status );
    }

    public static function state( $id ) {
        $s = get_post_meta( $id, self::META, true );
        return is_array( $s ) ? $s : [ 'status' => '' ];
    }

    /**
     * Send a batch of attachments to OrchaSync.
     *
     * @param int[] $ids
     * @return int how many were sent
     */
    private static function send_batch( array $ids, $bulk, $from_cloud = false ) {
        $items = [];
        foreach ( $ids as $id ) {
            $f = self::files_of( $id, $from_cloud );
            if ( $f === null ) {
                self::set_state( $id, 'skipped', __( 'Not a file in the uploads folder (or a private download): stays on this site.', 'orchasync' ) );
                continue;
            }
            if ( $f['missing'] ) {
                self::set_state( $id, 'failed', sprintf( /* translators: %s: value */ __( 'Missing on this site: %s', 'orchasync' ), implode( ', ', array_slice( $f['missing'], 0, 3 ) ) ) );
                continue;
            }
            $items[] = [ 'id' => (int) $id, 'files' => $f['files'] ];
        }
        if ( ! $items ) {
            return 0;
        }

        // OrchaSync's Copy files takes at most 150 files per event; themes with
        // many image sizes can pass that with 10 images, so split by files too.
        $events = [];
        $files  = 0;
        foreach ( $items as $item ) {
            $n = count( $item['files'] );
            if ( ! $events || $files + $n > self::MAX_FILES ) {
                $events[] = [];
                $files    = 0;
            }
            $events[ count( $events ) - 1 ][] = $item;
            $files += $n;
        }

        $sent = 0;
        foreach ( $events as $group ) {
            $payload = OrchaSync_WP_Events::envelope( 'media.offload', [ 'bulk' => (bool) $bulk, 'attachments' => $group ] );
            $result  = OrchaSync_API::send_order( 0, $payload, 'media.offload' );
            $failed  = is_wp_error( $result ) || ( is_array( $result ) && isset( $result['response']['code'] ) && (int) $result['response']['code'] >= 300 );
            foreach ( $group as $item ) {
                if ( $failed ) {
                    self::set_state( $item['id'], 'failed', is_wp_error( $result ) ? $result->get_error_message() : __( 'OrchaSync refused the request: check the listener URL and token in Settings.', 'orchasync' ) );
                } else {
                    self::set_state( $item['id'], 'sent' );
                    $sent++;
                }
            }
        }
        return $sent;
    }

    // ── New uploads, edits, deletions ────────────────────────────────────────

    /** Runs whenever WordPress saves an image's sizes: new uploads, edits, regenerations. */
    public static function on_metadata( $data, $id ) {
        if ( in_array( self::state( $id )['status'] ?? '', [ 'excluded', 'returning' ], true ) ) {
            return $data; // The owner keeps this one on the site.
        }
        if ( function_exists( 'as_enqueue_async_action' ) ) {
            if ( ! as_has_scheduled_action( 'orchasync_cloud_offload_one', [ (int) $id ], self::GROUP ) ) {
                as_schedule_single_action( time() + 15, 'orchasync_cloud_offload_one', [ (int) $id ], self::GROUP );
            }
        } else {
            wp_schedule_single_event( time() + 15, 'orchasync_cloud_offload_one', [ (int) $id ] );
        }
        $state = self::state( $id );
        if ( ( $state['status'] ?? '' ) !== 'cloud' ) {
            self::set_state( $id, 'queued' );
        }
        return $data;
    }

    public static function offload_one( $id ) {
        if ( get_post_type( $id ) === 'attachment' ) {
            self::send_batch( [ (int) $id ], false );
        }
    }

    /** An image deleted in WordPress: remove its cloud copies too. */
    public static function on_delete( $id ) {
        $rows = self::rows_for( $id );
        if ( ! $rows ) {
            return;
        }
        OrchaSync_WP_Events::queue( 'media.cloud_deleted', '', (int) $id, [ 'id' => (int) $id, 'keys' => array_keys( $rows ) ] );
        global $wpdb;
        $wpdb->delete( self::table(), [ 'attachment_id' => (int) $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
    }

    // ── OrchaSync calls back ─────────────────────────────────────────────────

    public static function routes() {
        foreach ( OrchaSync_Webhook_Receiver::namespaces() as $ns ) {
            self::routes_in( $ns );
        }
    }

    private static function routes_in( $ns ) {
        register_rest_route( $ns, '/media-cloud', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'receive' ],
            'permission_callback' => [ 'OrchaSync_Webhook_Receiver', 'authenticate' ],
        ] );
        register_rest_route( $ns, '/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => function () {
                return [ 'plugin_version' => ORCHASYNC_VERSION, 'cloud_media' => (bool) self::opt( 'copy_new' ), 'serving' => self::opt( 'serve', 'local' ) ];
            },
            'permission_callback' => [ 'OrchaSync_Webhook_Receiver', 'authenticate' ],
        ] );
    }

    /**
     * items: [{id, ok, files: {path: url}, failed: [{path, error}]}]
     * An image switches to the cloud only when OrchaSync confirmed every file
     * it has now and one of them opens at its public address.
     */
    public static function receive( WP_REST_Request $request ) {
        global $wpdb;
        $items    = (array) ( $request->get_json_params()['items'] ?? [] );
        $switched = $failed = $skipped = 0;

        foreach ( $items as $item ) {
            $id = isset( $item['id'] ) ? (int) $item['id'] : 0;
            if ( ! $id || get_post_type( $id ) !== 'attachment' || in_array( self::state( $id )['status'] ?? '', [ 'excluded', 'returning' ], true ) ) {
                // Gone, or the owner chose to keep it on this site meanwhile.
                $skipped++;
                continue;
            }
            if ( empty( $item['ok'] ) ) {
                $errors = [];
                foreach ( (array) ( $item['failed'] ?? [] ) as $f ) {
                    $errors[] = ( $f['path'] ?? '?' ) . ': ' . ( $f['error'] ?? '' );
                }
                self::set_state( $id, 'failed', $errors ? implode( '; ', array_slice( $errors, 0, 3 ) ) : __( 'OrchaSync couldn\'t copy every file.', 'orchasync' ) );
                $failed++;
                continue;
            }

            $urls = (array) ( $item['files'] ?? [] );
            $now  = self::files_of( $id, true );
            if ( $now === null ) {
                $skipped++;
                continue;
            }
            $missing = array_diff( array_column( $now['files'], 'path' ), array_keys( $urls ) );
            if ( $missing ) {
                // The image changed (e.g. a new size) after it was sent: send it again.
                self::set_state( $id, 'queued' );
                self::on_metadata( null, $id );
                $skipped++;
                continue;
            }

            $first = (string) reset( $urls );
            $check = wp_remote_head( $first, [ 'timeout' => 4, 'redirection' => 3 ] );
            $code  = is_wp_error( $check ) ? 0 : (int) wp_remote_retrieve_response_code( $check );
            if ( $code < 200 || $code >= 300 ) {
                self::set_state( $id, 'failed', sprintf( /* translators: %1$s: value, %2$d: number */ __( 'Copied, but %1$s doesn\'t open (HTTP %2$d). Is the storage\'s Public URL right, and the bucket public?', 'orchasync' ), $first, $code ) );
                $failed++;
                continue;
            }

            $sizes = array_column( $now['files'], 'size', 'path' );
            $old   = self::rows_for( $id );
            foreach ( $now['files'] as $file ) {
                $path = $file['path'];
                $wpdb->replace( self::table(), [ // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
                    'attachment_id' => $id,
                    'path'          => $path,
                    'cloud_url'     => esc_url_raw( (string) $urls[ $path ] ),
                    'size'          => (int) ( $sizes[ $path ] ?? 0 ),
                    'local_removed' => isset( $old[ $path ] ) ? (int) $old[ $path ]->local_removed : 0,
                    'verified_at'   => current_time( 'mysql', true ),
                ], [ '%d', '%s', '%s', '%d', '%d', '%s' ] );
            }
            self::set_state( $id, 'cloud' );
            $switched++;
        }

        return [ 'switched' => $switched, 'failed' => $failed, 'skipped' => $skipped ];
    }

    // ── Serving from the cloud ───────────────────────────────────────────────

    /** @return array<string,string> path => cloud url, for these paths, confirmed only */
    private static function lookup( array $paths ) {
        global $wpdb;
        $paths = array_values( array_unique( array_filter( $paths, function ( $p ) {
            return ! array_key_exists( $p, self::$map_cache );
        } ) ) );
        foreach ( array_chunk( $paths, 200 ) as $chunk ) {
            foreach ( $chunk as $p ) {
                self::$map_cache[ $p ] = '';
            }
            $in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in is only %s placeholders, one per path
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT path, cloud_url FROM %i WHERE path IN ({$in})", array_merge( [ self::table() ], $chunk ) ) );
            foreach ( (array) $rows as $r ) {
                self::$map_cache[ $r->path ] = $r->cloud_url;
            }
        }
        return self::$map_cache;
    }

    /** The cloud address for a local uploads URL, or null to keep it. */
    private static function cloud_for_url( $url ) {
        $path = self::path_of_url( $url );
        if ( $path === null ) {
            return null;
        }
        $map = self::lookup( [ $path ] );
        return ! empty( $map[ $path ] ) ? $map[ $path ] : null;
    }

    /** "2026/12/photo.jpg" for any address of a file in the uploads folder (http, https, //). */
    private static function path_of_url( $url ) {
        $base = preg_replace( '#^https?:#', '', wp_get_upload_dir()['baseurl'] );
        $u    = preg_replace( '#^https?:#', '', (string) $url );
        if ( strpos( $u, $base . '/' ) !== 0 ) {
            return null;
        }
        $path = rawurldecode( substr( $u, strlen( $base ) + 1 ) );
        $path = preg_replace( '#[?\#].*$#', '', $path );
        return $path !== '' ? $path : null;
    }

    public static function filter_attachment_url( $url, $id ) {
        $cloud = self::cloud_for_url( $url );
        return $cloud ? esc_url_raw( $cloud ) : $url;
    }

    public static function filter_image_src( $image, $id, $size, $icon ) {
        if ( is_array( $image ) && ! empty( $image[0] ) ) {
            $cloud = self::cloud_for_url( $image[0] );
            if ( $cloud ) {
                $image[0] = esc_url_raw( $cloud );
            }
        }
        return $image;
    }

    public static function filter_srcset( $sources, $size_array, $image_src, $image_meta, $id ) {
        if ( ! is_array( $sources ) ) {
            return $sources;
        }
        $paths = [];
        foreach ( $sources as $s ) {
            $p = self::path_of_url( $s['url'] ?? '' );
            if ( $p !== null ) {
                $paths[] = $p;
            }
        }
        $map = self::lookup( $paths );
        foreach ( $sources as $w => $s ) {
            $p = self::path_of_url( $s['url'] ?? '' );
            if ( $p !== null && ! empty( $map[ $p ] ) ) {
                $sources[ $w ]['url'] = esc_url_raw( $map[ $p ] );
            }
        }
        return $sources;
    }

    /**
     * Swap every link to a confirmed file in a piece of HTML: post content,
     * and the whole page (page builders keep their own copies of addresses).
     * Links to files that aren't confirmed are left alone.
     */
    public static function rewrite_html( $html ) {
        if ( ! is_string( $html ) || $html === '' ) {
            return $html;
        }
        $base = preg_replace( '#^https?:#', '', wp_get_upload_dir()['baseurl'] );
        $pattern = '#(?:https?:)?' . preg_quote( $base, '#' ) . '/([^\s"\'<>()\\\\,]+)#i';
        // JSON in pages escapes slashes: http:\/\/site\/wp-content\/uploads\/…
        $escaped = '#(?:https?:)?' . preg_quote( str_replace( '/', '\\/', $base ), '#' ) . '\\\\/([^\s"\'<>()]+?)(?=["\'\s<>)]|\\\\")#i';

        if ( ! preg_match_all( $pattern, $html, $m ) ) {
            $m = [ 1 => [] ];
        }
        $paths = array_map( function ( $p ) {
            return rawurldecode( preg_replace( '#[?\#].*$#', '', $p ) );
        }, $m[1] );
        $esc = [];
        if ( strpos( $html, '\\/' ) !== false && preg_match_all( $escaped, $html, $e ) ) {
            $esc   = $e[1];
            $paths = array_merge( $paths, array_map( function ( $p ) {
                return rawurldecode( str_replace( '\\/', '/', $p ) );
            }, $esc ) );
        }
        if ( ! $paths ) {
            return $html;
        }
        $map = self::lookup( $paths );

        $html = preg_replace_callback( $pattern, function ( $mm ) use ( $map ) {
            $raw   = $mm[1];
            $query = '';
            if ( preg_match( '#^([^?\#]*)([?\#].*)$#', $raw, $q ) ) {
                $raw   = $q[1];
                $query = $q[2];
            }
            $path = rawurldecode( $raw );
            // Escaped for HTML: the address goes into markup.
            return ! empty( $map[ $path ] ) ? esc_url( $map[ $path ] . $query ) : $mm[0];
        }, $html );

        if ( $esc ) {
            $html = preg_replace_callback( $escaped, function ( $mm ) use ( $map ) {
                $path = rawurldecode( str_replace( '\\/', '/', $mm[1] ) );
                return ! empty( $map[ $path ] ) ? self::json_url( $map[ $path ] ) : $mm[0];
            }, $html );
        }
        return $html;
    }

    /**
     * A cloud address for inside a JSON string that sits in the page, e.g. a
     * page builder's data-settings='{"url":"…"}' attribute or a <script>
     * block. Escaped for both at once: a valid JSON string body (slashes as
     * \/, no surrounding quotes) in which quotes, apostrophes, <, > and & are
     * \u escapes, so nothing in the address can end the attribute, the
     * script or the JSON string, and JSON readers still get the exact URL.
     */
    public static function json_url( $url ) {
        $json = wp_json_encode( esc_url_raw( (string) $url ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

        return is_string( $json ) ? substr( $json, 1, -1 ) : '';
    }

    /** The finished page, from WordPress' template output buffer (6.9+). */
    public static function rewrite_page( $html ) {
        if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
            return $html;
        }
        return self::rewrite_html( $html );
    }

    // ── Bulk move, retry, cloud to cloud ─────────────────────────────────────

    /** Picks up jobs that were running, e.g. after the move from the plugin's old name. */
    public static function resume_jobs() {
        $run = self::opt( 'bulk', [] );
        if ( ! empty( $run['running'] ) ) {
            self::schedule( 'orchasync_cloud_bulk', 5 );
        }
        if ( (array) self::opt( 'free_queue', [] ) ) {
            self::schedule( 'orchasync_cloud_free', 5 );
        }
        if ( (int) self::opt( 'restore_after', 0 ) > 0 ) {
            self::schedule( 'orchasync_cloud_restore', 5 );
        }
        if ( (array) self::opt( 'return_queue', [] ) ) {
            self::schedule( 'orchasync_cloud_return', 5 );
        }
    }

    private static function schedule( $hook, $delay = 0 ) {
        if ( function_exists( 'as_schedule_single_action' ) ) {
            if ( ! as_has_scheduled_action( $hook, [], self::GROUP ) ) {
                as_schedule_single_action( time() + $delay, $hook, [], self::GROUP );
            }
        } elseif ( ! wp_next_scheduled( $hook ) ) {
            wp_schedule_single_event( time() + $delay, $hook );
        }
    }

    /**
     * One step of a bulk run: a few events of up to 10 images each, then the
     * next step is scheduled. Resumable: it remembers the last image id.
     */
    public static function bulk_step() {
        $run = self::opt( 'bulk', [] );
        if ( empty( $run['running'] ) ) {
            return;
        }
        global $wpdb;
        $mode = $run['mode'] ?? 'move'; // move | retry | recopy
        for ( $i = 0; $i < self::EVENTS_RUN; $i++ ) {
            $after = (int) ( $run['last_id'] ?? 0 );
            if ( $mode === 'recopy' ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch job, read fresh on purpose
                $ids = $wpdb->get_col( $wpdb->prepare(
                    "SELECT DISTINCT f.attachment_id FROM %i f JOIN %i m ON m.post_id = f.attachment_id AND m.meta_key = %s AND m.meta_value = 'cloud'
                     WHERE f.attachment_id > %d ORDER BY f.attachment_id ASC LIMIT %d",
                    self::table(), $wpdb->postmeta, self::STATUS, $after, self::BATCH
                ) );
            } elseif ( $mode === 'retry' ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch job, read fresh on purpose
                $ids = $wpdb->get_col( $wpdb->prepare(
                    "SELECT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
                     WHERE p.post_type = 'attachment' AND p.ID > %d AND m.meta_value = 'failed' ORDER BY p.ID ASC LIMIT %d",
                    $wpdb->posts, $wpdb->postmeta, self::STATUS, $after, self::BATCH
                ) );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batch job, read fresh on purpose
                $ids = $wpdb->get_col( $wpdb->prepare(
                    "SELECT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
                     WHERE p.post_type = 'attachment' AND p.ID > %d AND ( m.meta_value IS NULL OR m.meta_value NOT IN ( 'cloud', 'skipped', 'excluded', 'returning' ) ) ORDER BY p.ID ASC LIMIT %d",
                    $wpdb->posts, $wpdb->postmeta, self::STATUS, $after, self::BATCH
                ) );
            }
            if ( ! $ids ) {
                $run['running']     = false;
                $run['finished_at'] = time();
                self::set_opt( [ 'bulk' => $run ] );
                return;
            }
            $run['sent']    = (int) ( $run['sent'] ?? 0 ) + self::send_batch( array_map( 'intval', $ids ), true, $mode === 'recopy' );
            $run['last_id'] = (int) end( $ids );
            self::set_opt( [ 'bulk' => $run ] );
        }
        self::schedule( 'orchasync_cloud_bulk', 20 );
    }

    // ── Free up space, bring back ────────────────────────────────────────────

    /** Remove local files of these images, after checking each cloud copy again. */
    private static function remove_local( array $ids ) {
        global $wpdb;
        $uploads = wp_get_upload_dir();
        $removed = $kept = 0;
        foreach ( $ids as $id ) {
            $id   = (int) $id;
            $rows = self::rows_for( $id );
            if ( ! $rows || ( self::state( $id )['status'] ?? '' ) !== 'cloud' ) {
                $kept++;
                continue;
            }
            $all_ok = true;
            foreach ( $rows as $r ) {
                $res  = wp_remote_head( $r->cloud_url, [ 'timeout' => 5, 'redirection' => 3 ] );
                $code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
                $len  = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_header( $res, 'content-length' );
                if ( $code < 200 || $code >= 300 || ( $r->size && $len && $len !== (int) $r->size ) ) {
                    $all_ok = false;
                    break;
                }
            }
            if ( ! $all_ok ) {
                $kept++;
                continue;
            }
            foreach ( $rows as $r ) {
                $local = trailingslashit( $uploads['basedir'] ) . $r->path;
                if ( file_exists( $local ) ) {
                    wp_delete_file( $local );
                }
                $wpdb->update( self::table(), [ 'local_removed' => 1 ], [ 'id' => $r->id ], [ '%d' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
            }
            $removed++;
        }
        return [ $removed, $kept ];
    }

    /** Works through the images picked in Free up space, 10 at a time. */
    public static function free_step() {
        $queue = (array) self::opt( 'free_queue', [] );
        if ( ! $queue || ! self::serving_cloud() ) {
            return;
        }
        $batch          = array_splice( $queue, 0, 10 );
        [ $removed, $kept ] = self::remove_local( $batch );
        $done            = (array) self::opt( 'free_done', [ 'removed' => 0, 'kept' => 0 ] );
        self::set_opt( [
            'free_queue' => $queue,
            'free_done'  => [ 'removed' => (int) $done['removed'] + $removed, 'kept' => (int) $done['kept'] + $kept ],
        ] );
        if ( $queue ) {
            self::schedule( 'orchasync_cloud_free', 2 );
        }
    }

    /** Download one removed local file back from the cloud. */
    private static function restore_row( $r, array $uploads ) {
        global $wpdb;
        $local = trailingslashit( $uploads['basedir'] ) . $r->path;
        if ( file_exists( $local ) ) {
            $wpdb->update( self::table(), [ 'local_removed' => 0 ], [ 'id' => $r->id ], [ '%d' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
            return true;
        }
        $tmp = download_url( $r->cloud_url, 60 );
        if ( is_wp_error( $tmp ) ) {
            return false;
        }
        wp_mkdir_p( dirname( $local ) );
        $ok = false;
        if ( WP_Filesystem() ) {
            global $wp_filesystem;
            $ok = $wp_filesystem->move( $tmp, $local, true );
        }
        if ( file_exists( $tmp ) ) {
            wp_delete_file( $tmp );
        }
        if ( $ok ) {
            $wpdb->update( self::table(), [ 'local_removed' => 0 ], [ 'id' => $r->id ], [ '%d' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        }
        return $ok;
    }

    /** "Bring local copies back": every removed local file, 25 at a time. */
    public static function restore_step() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $uploads = wp_get_upload_dir();
        $after   = (int) self::opt( 'restore_after', 0 );
        $rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE local_removed = 1 AND id > %d ORDER BY id ASC LIMIT 25', self::table(), $after ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        foreach ( (array) $rows as $r ) {
            self::restore_row( $r, $uploads );
            $after = (int) $r->id;
        }
        if ( $rows && count( $rows ) === 25 ) {
            self::set_opt( [ 'restore_after' => $after ] );
            self::schedule( 'orchasync_cloud_restore', 5 );
        } else {
            self::set_opt( [ 'restore_after' => 0 ] );
        }
    }

    // ── Back to this site (some images, or all) ──────────────────────────────

    /**
     * Serve these images from this site again. Missing local files are
     * downloaded first; an image only stops loading from the cloud once all
     * its files are back on the server.
     *
     * @param int[] $ids
     * @param bool  $keep_local Keep them on this site afterwards (Move to cloud skips them)
     * @param bool  $delete_cloud Delete their cloud copies too
     */
    public static function return_ids( array $ids, $keep_local, $delete_cloud ) {
        $queue = (array) self::opt( 'return_queue', [] );
        foreach ( $ids as $id ) {
            $id = (int) $id;
            if ( ! self::rows_for( $id ) ) {
                if ( $keep_local ) {
                    self::set_state( $id, 'excluded' );
                }
                continue;
            }
            $queue[ $id ] = [ 'keep' => (bool) $keep_local, 'delete' => (bool) $delete_cloud, 'tries' => 0 ];
            self::set_state( $id, 'returning' );
        }
        self::set_opt( [ 'return_queue' => $queue ] );
        if ( $queue ) {
            self::schedule( 'orchasync_cloud_return' );
        }
    }

    public static function return_step() {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        global $wpdb;
        $uploads = wp_get_upload_dir();
        $queue   = (array) self::opt( 'return_queue', [] );
        $n       = 0;
        foreach ( $queue as $id => $how ) {
            if ( $n++ >= 5 ) {
                break;
            }
            $rows = self::rows_for( (int) $id );
            $back = true;
            foreach ( $rows as $r ) {
                if ( (int) $r->local_removed === 1 && ! self::restore_row( $r, $uploads ) ) {
                    $back = false;
                }
            }
            if ( ! $back ) {
                $queue[ $id ]['tries'] = (int) $how['tries'] + 1;
                if ( $queue[ $id ]['tries'] >= 3 ) {
                    self::set_state( (int) $id, 'cloud', __( 'Couldn\'t download every file back from the cloud, so it still loads from there. Check the storage\'s Public URL, then try again.', 'orchasync' ) );
                    unset( $queue[ $id ] );
                }
                continue;
            }
            if ( ! empty( $how['delete'] ) && $rows ) {
                OrchaSync_WP_Events::queue( 'media.cloud_deleted', '', (int) $id, [ 'id' => (int) $id, 'keys' => array_keys( $rows ) ] );
            }
            $wpdb->delete( self::table(), [ 'attachment_id' => (int) $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
            if ( ! empty( $how['keep'] ) ) {
                self::set_state( (int) $id, 'excluded' );
            } else {
                delete_post_meta( (int) $id, self::META );
                delete_post_meta( (int) $id, self::STATUS );
            }
            unset( $queue[ $id ] );
        }
        self::set_opt( [ 'return_queue' => $queue ] );
        if ( $queue ) {
            self::schedule( 'orchasync_cloud_return', 3 );
        } elseif ( self::opt( 'return_all' ) ) {
            $missing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE local_removed = 1', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
            if ( $missing === 0 ) {
                // Everything is back: serve and keep media here from now on.
                self::set_opt( [ 'return_all' => false, 'serve' => 'local', 'copy_new' => false, 'return_left' => 0 ] );
            } else {
                // Switching now would break these: keep serving from the cloud.
                self::set_opt( [ 'return_all' => false, 'return_left' => $missing ] );
            }
        }
    }

    /** Images let back into Move to cloud. */
    private static function include_ids( array $ids ) {
        foreach ( $ids as $id ) {
            if ( ( self::state( (int) $id )['status'] ?? '' ) === 'excluded' ) {
                delete_post_meta( (int) $id, self::META );
                delete_post_meta( (int) $id, self::STATUS );
            }
        }
    }

    /** Send these images now (not excluded ones). */
    private static function copy_ids( array $ids ) {
        $ids  = array_values( array_filter( array_map( 'intval', $ids ), function ( $id ) {
            return ! in_array( self::state( $id )['status'] ?? '', [ 'excluded', 'returning' ], true );
        } ) );
        $sent = 0;
        foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
            $sent += self::send_batch( $chunk, true );
        }
        return $sent;
    }

    // ── Media library: a Cloud column and bulk actions (list view) ───────────

    public static function media_columns( $cols ) {
        $cols['orchasync_cloud'] = __( 'Cloud', 'orchasync' );
        return $cols;
    }

    public static function media_column( $col, $id ) {
        if ( $col === 'orchasync_cloud' ) {
            $s = self::state( $id );
            echo esc_html( self::status_label( $s['status'] ?? '' ) );
        }
    }

    public static function media_bulk_actions( $actions ) {
        $actions['orchasync_cloud_copy']    = __( 'Copy to the cloud', 'orchasync' );
        $actions['orchasync_cloud_keep']    = __( 'Keep on this site', 'orchasync' );
        $actions['orchasync_cloud_include'] = __( 'Allow in the cloud again', 'orchasync' );
        return $actions;
    }

    public static function media_bulk_handle( $redirect, $action, $ids ) {
        if ( ! in_array( $action, [ 'orchasync_cloud_copy', 'orchasync_cloud_keep', 'orchasync_cloud_include' ], true ) || ! current_user_can( OrchaSync_Settings::capability() ) ) {
            return $redirect;
        }
        if ( $action === 'orchasync_cloud_copy' ) {
            $n = self::copy_ids( $ids );
        } elseif ( $action === 'orchasync_cloud_keep' ) {
            self::return_ids( $ids, true, false );
            $n = count( $ids );
        } else {
            self::include_ids( $ids );
            $n = count( $ids );
        }
        return add_query_arg( [ 'orchasync_cloud_done' => $action, 'orchasync_cloud_n' => $n ], $redirect );
    }

    public static function media_notice() {
        if ( empty( $_GET['orchasync_cloud_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
            return;
        }
        $n    = absint( wp_unslash( $_GET['orchasync_cloud_n'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $msgs = [
            'orchasync_cloud_copy'    => sprintf( /* translators: %d: number */ __( 'Sent %d item(s) to OrchaSync to copy to the cloud.', 'orchasync' ), $n ),
            'orchasync_cloud_keep'    => sprintf( /* translators: %d: number */ __( '%d item(s) will stay on this site. Any that were in the cloud load from here again once their files are back on the server.', 'orchasync' ), $n ),
            'orchasync_cloud_include' => sprintf( /* translators: %d: number */ __( '%d item(s) can go to the cloud again: Move to cloud will include them.', 'orchasync' ), $n ),
        ];
        $key = sanitize_key( wp_unslash( $_GET['orchasync_cloud_done'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        if ( isset( $msgs[ $key ] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msgs[ $key ] ) . '</p></div>';
        }
    }

    // ── Admin screen ─────────────────────────────────────────────────────────

    public static function menu() {
        add_submenu_page( 'orchasync-settings', __( 'Media in the cloud', 'orchasync' ), __( 'Media in the cloud', 'orchasync' ), OrchaSync_Settings::capability(), self::PAGE, [ __CLASS__, 'render' ] );
    }

    public static function status_label( $status ) {
        $labels = [
            ''          => __( 'Not sent yet', 'orchasync' ),
            'queued'    => __( 'Waiting to send', 'orchasync' ),
            'sent'      => __( 'Sent, waiting for OrchaSync', 'orchasync' ),
            'cloud'     => __( 'In the cloud', 'orchasync' ),
            'failed'    => __( 'Didn\'t copy', 'orchasync' ),
            'skipped'   => __( 'Stays on this site (private or external)', 'orchasync' ),
            'excluded'  => __( 'Kept on this site (your choice)', 'orchasync' ),
            'returning' => __( 'Coming back to this site', 'orchasync' ),
        ];
        return $labels[ $status ] ?? $status;
    }

    private static function counts() {
        global $wpdb;
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'attachment'", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        $by    = [];
        foreach ( [ 'cloud', 'sent', 'queued', 'failed', 'skipped', 'excluded', 'returning' ] as $s ) {
            $by[ $s ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value = %s', $wpdb->postmeta, self::STATUS, $s ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        }
        $removed     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE local_removed = 1', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        $reclaimable = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(size),0) FROM %i WHERE local_removed = 0', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        return $by + [ 'total' => $total, 'not_sent' => max( 0, $total - array_sum( $by ) ), 'local_removed' => $removed, 'reclaimable' => $reclaimable ];
    }

    private static function url( array $args = [] ) {
        return add_query_arg( array_merge( [ 'page' => self::PAGE ], $args ), admin_url( 'admin.php' ) );
    }

    /** Page links: shown only when there's more than one page. */
    private static function pagination( $total, $per, $page, array $keep ) {
        $pages = (int) ceil( $total / $per );
        if ( $pages <= 1 ) {
            return;
        }
        $links = paginate_links( [
            'base'      => add_query_arg( 'paged', '%#%', self::url( $keep ) ),
            'format'    => '',
            'current'   => $page,
            'total'     => $pages,
            'prev_text' => '‹ ' . __( 'Previous', 'orchasync' ),
            'next_text' => __( 'Next', 'orchasync' ) . ' ›',
        ] );
        printf(
            '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">%s</span> %s</div></div>',
            esc_html( sprintf( /* translators: %s: value */ _n( '%s item', '%s items', $total, 'orchasync' ), number_format_i18n( $total ) ) ),
            wp_kses_post( (string) $links )
        );
    }

    public static function handle_post() {
        if ( ! current_user_can( OrchaSync_Settings::capability() ) ) {
            wp_die( esc_html__( 'Not allowed.', 'orchasync' ) );
        }
        check_admin_referer( 'orchasync_cloud_media' );
        $do   = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
        $tab  = sanitize_key( wp_unslash( $_POST['tab'] ?? 'overview' ) );
        $ids  = array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? [] ) );
        $msg  = '';

        switch ( $do ) {
            case 'settings':
                self::set_opt( [
                    'copy_new'  => ! empty( $_POST['copy_new'] ),
                    'serve'     => sanitize_key( wp_unslash( $_POST['serve'] ?? '' ) ) === 'cloud' ? 'cloud' : 'local',
                    'page_pass' => ! empty( $_POST['page_pass'] ),
                ] );
                $msg = __( 'Settings saved.', 'orchasync' );
                if ( sanitize_key( wp_unslash( $_POST['serve'] ?? '' ) ) !== 'cloud' && self::counts()['local_removed'] > 0 ) {
                    $msg .= ' ' . __( 'Some images have no local copy any more and won\'t show while serving from this site: use "Move back to this site" to download them first.', 'orchasync' );
                }
                break;
            case 'move':
            case 'retry':
            case 'recopy':
                self::set_opt( [ 'bulk' => [ 'running' => true, 'mode' => $do, 'last_id' => 0, 'sent' => 0, 'started_at' => time() ] ] );
                self::schedule( 'orchasync_cloud_bulk' );
                $msg = __( 'Started. It runs in the background: you can leave this page.', 'orchasync' );
                break;
            case 'pause':
                $run            = self::opt( 'bulk', [] );
                $run['running'] = false;
                self::set_opt( [ 'bulk' => $run ] );
                $msg = __( 'Paused. Resume picks up where it stopped.', 'orchasync' );
                break;
            case 'resume':
                $run            = self::opt( 'bulk', [] );
                $run['running'] = true;
                self::set_opt( [ 'bulk' => $run ] );
                self::schedule( 'orchasync_cloud_bulk' );
                $msg = __( 'Resumed.', 'orchasync' );
                break;
            case 'media':
                $bulk = sanitize_key( wp_unslash( $_POST['bulk_action'] ?? '' ) );
                if ( ! $ids ) {
                    $msg = __( 'Tick the items first.', 'orchasync' );
                } elseif ( $bulk === 'copy' ) {
                    $msg = sprintf( /* translators: %d: number */ __( 'Sent %d item(s) to OrchaSync to copy to the cloud.', 'orchasync' ), self::copy_ids( $ids ) );
                } elseif ( $bulk === 'keep' || $bulk === 'keep_delete' ) {
                    self::return_ids( $ids, true, $bulk === 'keep_delete' );
                    $msg = __( 'These stay on this site. Any in the cloud load from here again once their files are back on the server.', 'orchasync' );
                } elseif ( $bulk === 'include' ) {
                    self::include_ids( $ids );
                    $msg = __( 'Allowed in the cloud again: Move to cloud will include them.', 'orchasync' );
                }
                break;
            case 'free':
                if ( ! self::serving_cloud() ) {
                    $msg = __( 'Switch "Serve media from" to the cloud first: removing local copies while serving from this site would break images.', 'orchasync' );
                    break;
                }
                self::set_opt( [
                    'free_queue' => array_values( array_unique( array_merge( (array) self::opt( 'free_queue', [] ), $ids ) ) ),
                    'free_done'  => [ 'removed' => 0, 'kept' => 0 ],
                ] );
                self::schedule( 'orchasync_cloud_free' );
                $msg = sprintf( /* translators: %d: number */ __( 'Removing the local copies of %d image(s) in the background, after checking each cloud copy again.', 'orchasync' ), count( $ids ) );
                break;
            case 'restore':
                self::schedule( 'orchasync_cloud_restore' );
                $msg = __( 'Bringing local copies back in the background.', 'orchasync' );
                break;
            case 'return_all':
                global $wpdb;
                $all = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT attachment_id FROM %i', self::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
                $run = self::opt( 'bulk', [] );
                $run['running'] = false;
                self::set_opt( [ 'bulk' => $run, 'copy_new' => false, 'return_all' => true ] );
                self::return_ids( $all, false, ! empty( $_POST['delete_cloud'] ) );
                if ( ! $all ) {
                    self::set_opt( [ 'return_all' => false, 'serve' => 'local' ] );
                }
                $msg = __( 'Moving back to this site in the background. Each image keeps loading from the cloud until its files are back on the server; then the site serves everything locally.', 'orchasync' );
                break;
        }
        wp_safe_redirect( self::url( [ 'tab' => $tab, 'msg' => rawurlencode( $msg ) ] ) );
        exit;
    }

    public static function render() {
        $tab  = sanitize_key( wp_unslash( $_GET['tab'] ?? 'overview' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show
        $tabs = [
            'overview' => __( 'Overview', 'orchasync' ),
            'media'    => __( 'Your media', 'orchasync' ),
            'storage'  => __( 'Move to another storage', 'orchasync' ),
            'space'    => __( 'Free up space', 'orchasync' ),
            'back'     => __( 'Move back to this site', 'orchasync' ),
        ];
        $tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';
        $c   = self::counts();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Media in the cloud', 'orchasync' ); ?></h1>
            <?php if ( ! empty( $_GET['msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only ?>
                <div class="notice notice-info is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['msg'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only ?></p></div>
            <?php endif; ?>
            <nav class="nav-tab-wrapper" style="margin-bottom:1em">
                <?php foreach ( $tabs as $key => $label ) : ?>
                    <a class="nav-tab <?php echo $key === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( self::url( [ 'tab' => $key ] ) ); ?>"><?php echo esc_html( $label ); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php
            $action = esc_url( admin_url( 'admin-post.php' ) );
            $field  = function ( $do ) use ( $tab ) {
                wp_nonce_field( 'orchasync_cloud_media' );
                echo '<input type="hidden" name="action" value="orchasync_cloud_media"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
            };
            $method = 'tab_' . $tab;
            self::$method( $c, $action, $field );
            ?>
        </div>
        <?php
    }

    private static function tab_overview( array $c, $action, $field ) {
        $run = self::opt( 'bulk', [] );
        ?>
        <p><?php esc_html_e( 'Your media is copied to your own storage through OrchaSync and served from there. Every size of an image is copied and checked before the site switches to it, and nothing in the database is changed: switching back to "This site" serves everything locally again, at once.', 'orchasync' ); ?>
           <a href="https://docs.orchasync.com/connections/wordpress-media-cloud" target="_blank" rel="noopener"><?php esc_html_e( 'How to set it up', 'orchasync' ); ?></a></p>

        <h2><?php esc_html_e( 'Status', 'orchasync' ); ?></h2>
        <table class="widefat striped" style="max-width:640px"><tbody>
            <?php
            $rows = [
                [ __( 'Media items', 'orchasync' ), $c['total'], '' ],
                [ __( 'In the cloud (confirmed)', 'orchasync' ), $c['cloud'], 'cloud' ],
                [ __( 'Sent, waiting for OrchaSync', 'orchasync' ), $c['sent'] + $c['queued'], 'sent' ],
                [ __( 'Didn\'t copy', 'orchasync' ), $c['failed'], 'failed' ],
                [ __( 'Not sent yet', 'orchasync' ), $c['not_sent'], 'none' ],
                [ __( 'Kept on this site (your choice)', 'orchasync' ), $c['excluded'], 'excluded' ],
                [ __( 'Coming back to this site', 'orchasync' ), $c['returning'], 'returning' ],
                [ __( 'Stays on this site (private downloads, external files)', 'orchasync' ), $c['skipped'], 'skipped' ],
            ];
            foreach ( $rows as [ $label, $n, $filter ] ) {
                if ( $filter !== '' && ! $n && ! in_array( $filter, [ 'cloud', 'none' ], true ) ) {
                    continue;
                }
                $cell = $filter && $n ? '<a href="' . esc_url( self::url( [ 'tab' => 'media', 'status' => $filter ] ) ) . '">' . (int) $n . '</a>' : (int) $n;
                echo '<tr><td>' . esc_html( $label ) . '</td><td>' . wp_kses_post( (string) $cell ) . '</td></tr>';
            }
            ?>
        </tbody></table>

        <h2><?php esc_html_e( 'Settings', 'orchasync' ); ?></h2>
        <form method="post" action="<?php echo esc_url( $action ); ?>">
            <?php $field( 'settings' ); ?>
            <p><label><input type="checkbox" name="copy_new" value="1" <?php checked( self::opt( 'copy_new' ) ); ?>> <?php esc_html_e( 'Copy new uploads to the cloud', 'orchasync' ); ?></label></p>
            <p><strong><?php esc_html_e( 'Serve media from', 'orchasync' ); ?></strong><br>
                <label><input type="radio" name="serve" value="cloud" <?php checked( self::serving_cloud() ); ?>> <?php esc_html_e( 'The cloud (images confirmed there)', 'orchasync' ); ?></label><br>
                <label><input type="radio" name="serve" value="local" <?php checked( ! self::serving_cloud() ); ?>> <?php esc_html_e( 'This site (undo: every image is served locally again)', 'orchasync' ); ?></label></p>
            <p><label><input type="checkbox" name="page_pass" value="1" <?php checked( self::opt( 'page_pass', true ) ); ?>> <?php esc_html_e( 'Also swap image addresses anywhere on the page (page builders such as Elementor or Divi)', 'orchasync' ); ?></label>
                <?php if ( ! function_exists( 'wp_start_template_enhancement_output_buffer' ) ) : ?>
                    <br><span class="description"><?php esc_html_e( 'Needs WordPress 6.9 or later. Until then, addresses in post content are swapped.', 'orchasync' ); ?></span>
                <?php endif; ?></p>
            <?php submit_button( __( 'Save', 'orchasync' ) ); ?>
        </form>

        <h2><?php esc_html_e( 'Move your existing library', 'orchasync' ); ?></h2>
        <?php if ( ! empty( $run['running'] ) ) : ?>
            <p><?php printf( /* translators: %d: number */ esc_html__( 'Running: %d item(s) sent so far. The status above updates as OrchaSync confirms each one.', 'orchasync' ), (int) ( $run['sent'] ?? 0 ) ); ?></p>
            <form method="post" action="<?php echo esc_url( $action ); ?>"><?php $field( 'pause' ); submit_button( __( 'Pause', 'orchasync' ), 'secondary', 'submit', false ); ?></form>
        <?php else : ?>
            <p><?php esc_html_e( 'Sends every item that isn\'t in the cloud yet, 10 at a time, in the background, except the ones you chose to keep on this site. You can pause and resume. Moving your existing library doesn\'t count toward your OrchaSync runs. To pick items yourself, use "Your media".', 'orchasync' ); ?></p>
            <form method="post" action="<?php echo esc_url( $action ); ?>" style="display:inline"><?php $field( 'move' ); submit_button( __( 'Move to cloud', 'orchasync' ), 'primary', 'submit', false ); ?></form>
            <?php if ( ! empty( $run['mode'] ) && empty( $run['finished_at'] ) ) : ?>
                <form method="post" action="<?php echo esc_url( $action ); ?>" style="display:inline"><?php $field( 'resume' ); submit_button( __( 'Resume', 'orchasync' ), 'secondary', 'submit', false ); ?></form>
            <?php endif; ?>
            <?php if ( $c['failed'] ) : ?>
                <form method="post" action="<?php echo esc_url( $action ); ?>" style="display:inline"><?php $field( 'retry' ); submit_button( sprintf( /* translators: %d: number */ __( 'Retry %d that didn\'t copy', 'orchasync' ), (int) $c['failed'] ), 'secondary', 'submit', false ); ?></form>
            <?php endif; ?>
        <?php endif; ?>
        <?php
    }

    private static function tab_media( array $c, $action, $field ) {
        global $wpdb;
        $status = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter
        $search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter
        $page   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page number
        $per    = 50;

        $filter = in_array( $status, [ '', 'none', 'sent' ], true ) ? ( $status === '' ? 'all' : $status ) : 'value';
        $like   = $search !== '' ? '%' . $wpdb->esc_like( $search ) . '%' : '';
        // One fixed query each; the filter and search switch their own conditions on or off.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list of attachments with their cloud status, read fresh
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment'
               AND ( %s = 'all' OR ( %s = 'none' AND m.meta_value IS NULL ) OR ( %s = 'sent' AND m.meta_value IN ( 'sent', 'queued' ) ) OR ( %s = 'value' AND m.meta_value = %s ) )
               AND ( %s = '' OR p.post_title LIKE %s )",
            $wpdb->posts, $wpdb->postmeta, self::STATUS, $filter, $filter, $filter, $filter, $status, $like, $like
        ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list of attachments with their cloud status, read fresh
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment'
               AND ( %s = 'all' OR ( %s = 'none' AND m.meta_value IS NULL ) OR ( %s = 'sent' AND m.meta_value IN ( 'sent', 'queued' ) ) OR ( %s = 'value' AND m.meta_value = %s ) )
               AND ( %s = '' OR p.post_title LIKE %s )
             ORDER BY p.ID DESC LIMIT %d OFFSET %d",
            $wpdb->posts, $wpdb->postmeta, self::STATUS, $filter, $filter, $filter, $filter, $status, $like, $like, $per, ( $page - 1 ) * $per
        ) );

        $filters = [ '' => __( 'All', 'orchasync' ), 'cloud' => __( 'In the cloud', 'orchasync' ), 'none' => __( 'Not sent yet', 'orchasync' ), 'sent' => __( 'Waiting', 'orchasync' ), 'failed' => __( 'Didn\'t copy', 'orchasync' ), 'excluded' => __( 'Kept on this site', 'orchasync' ) ];
        echo '<ul class="subsubsub">';
        $i = 0;
        foreach ( $filters as $key => $label ) {
            printf( '<li>%s<a href="%s" class="%s">%s</a></li>', $i++ ? ' | ' : '', esc_url( self::url( [ 'tab' => 'media', 'status' => $key, 's' => $search ] ) ), $key === $status ? 'current' : '', esc_html( $label ) );
        }
        echo '</ul>';
        ?>
        <form method="get" style="float:right;margin:6px 0">
            <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="tab" value="media"><input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
            <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by title', 'orchasync' ); ?>"> <?php submit_button( __( 'Search', 'orchasync' ), 'secondary', '', false ); ?>
        </form>
        <div style="clear:both"></div>
        <p class="description"><?php esc_html_e( 'Tick items to copy them now, keep them on this site (Move to cloud then skips them, and any in the cloud load from here again), or allow them in the cloud again. Tip: the Media Library\'s list view has the same actions and a Cloud column.', 'orchasync' ); ?></p>
        <form method="post" action="<?php echo esc_url( $action ); ?>">
            <?php $field( 'media' ); ?>
            <div class="tablenav top">
                <select name="bulk_action">
                    <option value=""><?php esc_html_e( 'Bulk actions', 'orchasync' ); ?></option>
                    <option value="copy"><?php esc_html_e( 'Copy to the cloud now', 'orchasync' ); ?></option>
                    <option value="keep"><?php esc_html_e( 'Keep on this site', 'orchasync' ); ?></option>
                    <option value="keep_delete"><?php esc_html_e( 'Keep on this site and delete the cloud copies', 'orchasync' ); ?></option>
                    <option value="include"><?php esc_html_e( 'Allow in the cloud again', 'orchasync' ); ?></option>
                </select>
                <?php submit_button( __( 'Apply', 'orchasync' ), 'action', 'submit', false ); ?>
            </div>
            <table class="widefat striped">
                <thead><tr>
                    <td class="check-column"><input type="checkbox" data-orchasync-check-all=".orchasync-pick"></td>
                    <th><?php esc_html_e( 'Item', 'orchasync' ); ?></th><th><?php esc_html_e( 'Type', 'orchasync' ); ?></th><th><?php esc_html_e( 'Status', 'orchasync' ); ?></th><th><?php esc_html_e( 'Uploaded', 'orchasync' ); ?></th>
                </tr></thead>
                <tbody>
                <?php if ( ! $ids ) : ?>
                    <tr><td colspan="5"><?php esc_html_e( 'Nothing here.', 'orchasync' ); ?></td></tr>
                <?php endif; ?>
                <?php foreach ( $ids as $id ) :
                    $s = self::state( (int) $id ); ?>
                    <tr>
                        <th class="check-column"><input class="orchasync-pick" type="checkbox" name="ids[]" value="<?php echo (int) $id; ?>"></th>
                        <td><?php echo wp_kses_post( wp_get_attachment_image( (int) $id, [ 40, 40 ], true ) ); ?> <a href="<?php echo esc_url( get_edit_post_link( (int) $id ) ?: '#' ); ?>"><?php echo esc_html( get_the_title( (int) $id ) ?: '#' . $id ); ?></a></td>
                        <td><?php echo esc_html( (string) get_post_mime_type( (int) $id ) ); ?></td>
                        <td><?php echo esc_html( self::status_label( $s['status'] ?? '' ) ); ?>
                            <?php if ( ! empty( $s['error'] ) ) : ?><br><small style="color:#b32d2e"><?php echo esc_html( $s['error'] ); ?></small><?php endif; ?></td>
                        <td><?php echo esc_html( get_the_date( '', (int) $id ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </form>
        <?php
        self::pagination( $total, $per, $page, [ 'tab' => 'media', 'status' => $status, 's' => $search ] );
    }

    private static function tab_storage( array $c, $action, $field ) {
        ?>
        <p><?php esc_html_e( 'Move everything from one storage to another, for example from Amazon S3 to Cloudflare R2, with no downtime: each item keeps loading from the old storage until its copy in the new one is confirmed.', 'orchasync' ); ?></p>
        <ol>
            <li><?php esc_html_e( 'In OrchaSync, connect the new storage (Connections → New → S3 storage), with its Public URL.', 'orchasync' ); ?></li>
            <li><?php esc_html_e( 'In OrchaSync, open Workflows → Add from template → WordPress media in the cloud. Choose the new storage, tick "Use these settings in the existing flows", and click Add the flows. New uploads now go to the new storage.', 'orchasync' ); ?></li>
            <li><?php esc_html_e( 'Here, click "Copy everything to the new storage". Items whose local copy you removed are copied from the old storage.', 'orchasync' ); ?></li>
            <li><?php esc_html_e( 'When "In the cloud" on the Overview tab is back to its full count, everything loads from the new storage and you can empty the old one.', 'orchasync' ); ?></li>
        </ol>
        <?php if ( $c['cloud'] ) : ?>
            <form method="post" action="<?php echo esc_url( $action ); ?>"><?php $field( 'recopy' ); submit_button( sprintf( /* translators: %d: number */ __( 'Copy everything to the new storage (%d items)', 'orchasync' ), (int) $c['cloud'] ), 'primary', 'submit', false ); ?></form>
        <?php else : ?>
            <p><em><?php esc_html_e( 'Nothing is in the cloud yet.', 'orchasync' ); ?></em></p>
        <?php endif;
    }

    private static function tab_space( array $c, $action, $field ) {
        global $wpdb;
        $page  = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page number
        $per   = 50;
        $total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE local_removed = 0', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        echo '<p>' . sprintf( /* translators: %s: value */ esc_html__( 'Local copies of items confirmed in the cloud take %s. You don\'t have to remove them: keeping them makes undo instant and keeps image editing working. If you need the space, pick the items whose local copies to remove; each cloud copy is checked again first.', 'orchasync' ), esc_html( size_format( $c['reclaimable'] ) ?: '0 B' ) ) . '</p>';
        $queue = (array) self::opt( 'free_queue', [] );
        $done  = (array) self::opt( 'free_done', [] );
        if ( $queue ) {
            echo '<p><em>' . sprintf( /* translators: %d: number */ esc_html__( 'Working: %d item(s) still to check and remove.', 'orchasync' ), count( $queue ) ) . '</em></p>';
        } elseif ( ! empty( $done['removed'] ) || ! empty( $done['kept'] ) ) {
            echo '<p>' . sprintf( /* translators: %1$d: number, %2$d: number */ esc_html__( 'Last run: removed the local copies of %1$d item(s); kept %2$d whose cloud copy didn\'t check out.', 'orchasync' ), (int) $done['removed'], (int) $done['kept'] ) . '</p>';
        }
        if ( $c['local_removed'] ) {
            echo '<p>' . sprintf( /* translators: %d: number */ esc_html__( '%d item(s) have no local copy now.', 'orchasync' ), (int) $c['local_removed'] ) . '</p><form method="post" action="' . esc_url( $action ) . '">';
            $field( 'restore' );
            submit_button( __( 'Bring local copies back', 'orchasync' ), 'secondary', 'submit', false );
            echo '</form>';
        }
        if ( ! $total ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read fresh on purpose
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT attachment_id, SUM(size) AS bytes, COUNT(*) AS files FROM %i WHERE local_removed = 0 GROUP BY attachment_id ORDER BY bytes DESC, attachment_id DESC LIMIT %d OFFSET %d',
            self::table(), $per, ( $page - 1 ) * $per
        ) );
        echo '<form method="post" action="' . esc_url( $action ) . '">';
        $field( 'free' );
        echo '<table class="widefat striped" style="max-width:960px"><thead><tr><td class="check-column"><input type="checkbox" data-orchasync-check-all=".orchasync-free"></td><th>' . esc_html__( 'Item', 'orchasync' ) . '</th><th>' . esc_html__( 'Files', 'orchasync' ) . '</th><th>' . esc_html__( 'Local size', 'orchasync' ) . '</th></tr></thead><tbody>';
        foreach ( (array) $rows as $r ) {
            printf(
                '<tr><th class="check-column"><input class="orchasync-free" type="checkbox" name="ids[]" value="%d"></th><td>%s %s</td><td>%d</td><td>%s</td></tr>',
                (int) $r->attachment_id,
                wp_kses_post( wp_get_attachment_image( (int) $r->attachment_id, [ 40, 40 ], true ) ),
                esc_html( get_the_title( (int) $r->attachment_id ) ),
                (int) $r->files,
                esc_html( size_format( (int) $r->bytes ) ?: '0 B' )
            );
        }
        echo '</tbody></table>';
        submit_button( __( 'Remove local copies of the selected items', 'orchasync' ), 'delete', 'submit', true, self::serving_cloud() ? [] : [ 'disabled' => 'disabled' ] );
        if ( ! self::serving_cloud() ) {
            echo '<p class="description">' . esc_html__( 'Available while serving media from the cloud.', 'orchasync' ) . '</p>';
        }
        echo '</form>';
        self::pagination( $total, $per, $page, [ 'tab' => 'space' ] );
    }

    private static function tab_back( array $c, $action, $field ) {
        $queue = (array) self::opt( 'return_queue', [] );
        ?>
        <p><?php esc_html_e( 'Serve every item from this site again and stop using the cloud, for example when leaving the cloud storage or moving to a new host.', 'orchasync' ); ?></p>
        <ol>
            <li><?php esc_html_e( 'Copying new uploads and Move to cloud stop.', 'orchasync' ); ?></li>
            <li><?php printf( /* translators: %d: number */ esc_html__( 'Files whose local copy you removed are downloaded back from the cloud (%d item(s) now). Each item keeps loading from the cloud until all its files are back on the server, so nothing breaks on the way.', 'orchasync' ), (int) $c['local_removed'] ); ?></li>
            <li><?php esc_html_e( 'When everything is back, the site serves all media locally.', 'orchasync' ); ?></li>
            <li><?php esc_html_e( 'Optionally, the cloud copies are deleted afterwards. Leave this off if you want them as a backup.', 'orchasync' ); ?></li>
        </ol>
        <?php if ( (int) self::opt( 'return_left', 0 ) > 0 && ! $queue ) : ?>
            <div class="notice notice-warning inline"><p><?php printf( /* translators: %d: number */ esc_html__( '%d item(s) couldn\'t be downloaded back from the cloud, so the site still serves media from the cloud to keep them working. Check the storage\'s Public URL (see "Your media" → In the cloud for the reason), then run this again.', 'orchasync' ), (int) self::opt( 'return_left', 0 ) ); ?></p></div>
        <?php endif; ?>
        <?php if ( $queue ) : ?>
            <p><strong><?php printf( /* translators: %d: number */ esc_html__( 'Working: %d item(s) still coming back.', 'orchasync' ), count( $queue ) ); ?></strong></p>
        <?php elseif ( ! $c['cloud'] ) : ?>
            <p><em><?php esc_html_e( 'Nothing is in the cloud: all media is served from this site.', 'orchasync' ); ?></em></p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url( $action ); ?>" data-orchasync-confirm="<?php echo esc_attr__( 'Move all media back to this site?', 'orchasync' ); ?>">
                <?php $field( 'return_all' ); ?>
                <p><label><input type="checkbox" name="delete_cloud" value="1"> <?php esc_html_e( 'Also delete the cloud copies once each item is back', 'orchasync' ); ?></label></p>
                <?php submit_button( sprintf( /* translators: %d: number */ __( 'Move %d item(s) back to this site', 'orchasync' ), (int) $c['cloud'] ), 'primary', 'submit', false ); ?>
            </form>
            <p class="description"><?php esc_html_e( 'Only some items? Use "Your media": tick them and choose "Keep on this site".', 'orchasync' ); ?></p>
        <?php endif;
    }
}
