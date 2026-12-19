<?php
/**
 * WordPress events for OrchaSync: media, posts and pages, users, form
 * submissions, and any event your own code sends.
 *
 * Every group is off until it is ticked in OrchaSync → Settings → WordPress
 * events. Events are sent in the background (Action Scheduler when it is
 * installed, e.g. with WooCommerce; WP-Cron otherwise), so saving a post or
 * uploading an image never waits for OrchaSync.
 *
 * Each event carries its name in event_type (and in the listener field when
 * one is set), so one OrchaSync listener can start a different workflow for
 * each event.
 *
 * Developers:
 *   do_action( 'orchasync_send_event', 'invoice.created', [ 'id' => 42, ... ] );
 *   add_filter( 'orchasync_event_payload', function ( $payload, $event ) { ... }, 10, 2 );
 *   add_filter( 'orchasync_send_async', '__return_false' ); // send during the request instead
 */

defined( 'ABSPATH' ) || exit;

class OrchaSync_WP_Events {

    const CRON_HOOK = 'orchasync_dispatch_event';

    /** @var array<string, true> events already queued in this request */
    private static $queued = [];

    public static function init() {
        // Developer hook: always on, so your own code can send any event.
        add_action( 'orchasync_send_event', [ __CLASS__, 'send_custom' ], 10, 3 );
        add_action( self::CRON_HOOK, [ __CLASS__, 'dispatch' ], 10, 3 );

        if ( OrchaSync_Settings::group_enabled( 'media' ) ) {
            add_action( 'add_attachment',    [ __CLASS__, 'on_media_added' ], 20, 1 );
            add_action( 'edit_attachment',   [ __CLASS__, 'on_media_updated' ], 20, 1 );
            add_action( 'delete_attachment', [ __CLASS__, 'on_media_deleted' ], 20, 1 );
        }
        if ( OrchaSync_Settings::group_enabled( 'post' ) ) {
            add_action( 'transition_post_status', [ __CLASS__, 'on_post_status' ], 20, 3 );
            add_action( 'post_updated',           [ __CLASS__, 'on_post_updated' ], 20, 3 );
            add_action( 'before_delete_post',     [ __CLASS__, 'on_post_deleting' ], 20, 2 );
        }
        if ( OrchaSync_Settings::group_enabled( 'user' ) ) {
            add_action( 'user_register',  [ __CLASS__, 'on_user_registered' ], 20, 1 );
            add_action( 'profile_update', [ __CLASS__, 'on_user_updated' ], 20, 1 );
            add_action( 'delete_user',    [ __CLASS__, 'on_user_deleted' ], 20, 1 );
        }
        if ( OrchaSync_Settings::group_enabled( 'form' ) ) {
            add_action( 'wpcf7_mail_sent',          [ __CLASS__, 'on_cf7' ], 20, 1 );
            add_action( 'wpforms_process_complete', [ __CLASS__, 'on_wpforms' ], 20, 4 );
            add_action( 'gform_after_submission',   [ __CLASS__, 'on_gravity' ], 20, 2 );
        }
    }

    // ── Queue and send ───────────────────────────────────────────────────────

    /**
     * Queues an event. For things that still exist when the job runs, pass
     * the object (type + id) and the payload is built then, with the latest
     * data. For deletions, pass the payload now.
     *
     * @param string     $event   e.g. media.added
     * @param string     $object  media | post | user | '' (payload given)
     * @param int        $id
     * @param array|null $payload
     */
    public static function queue( $event, $object, $id, $payload = null ) {
        $key = $event . ':' . $object . ':' . $id;
        if ( $payload === null && isset( self::$queued[ $key ] ) ) {
            return;
        }
        // Remembered even when this event isn't ticked, so e.g. a new upload
        // isn't then sent as media.updated.
        self::$queued[ $key ] = true;
        if ( ! OrchaSync_Settings::event_enabled( $event ) ) {
            return;
        }

        $args = [ $event, $object, $payload === null ? (int) $id : $payload ];

        if ( apply_filters( 'orchasync_send_async', true, $event ) ) {
            // Action Scheduler keeps its arguments in a short column, so big
            // payloads (a long post, a form with many fields) go through WP-Cron.
            if ( function_exists( 'as_enqueue_async_action' ) && strlen( (string) wp_json_encode( $args ) ) < 7000 ) {
                as_enqueue_async_action( self::CRON_HOOK, $args, 'orchasync' );
                return;
            }
            if ( wp_schedule_single_event( time(), self::CRON_HOOK, $args ) !== false ) {
                return;
            }
        }
        self::dispatch( $args[0], $args[1], $args[2] );
    }

    /**
     * Builds (when needed) and sends one event.
     *
     * @param string    $event
     * @param string    $object
     * @param int|array $id_or_payload
     */
    public static function dispatch( $event, $object, $id_or_payload ) {
        if ( is_array( $id_or_payload ) ) {
            $data = $id_or_payload;
            $id   = isset( $data['id'] ) ? (int) $data['id'] : 0;
        } else {
            $id   = (int) $id_or_payload;
            $data = self::build( $object, $id );
            if ( $data === null ) {
                return; // Gone before the job ran (e.g. uploaded then deleted).
            }
        }

        OrchaSync_API::send_order( $id, self::envelope( $event, $data ), $event );
    }

    /** The common fields every event carries, then the event's data. */
    public static function envelope( $event, array $data ) {
        $payload = array_merge(
            [
                'event_type' => $event,
                'source'     => 'wordpress',
                'site'       => home_url(),
                'sent_at'    => gmdate( DATE_ATOM ),
            ],
            $data
        );

        foreach ( array_keys( OrchaSync_Settings::get_listener_field() ) as $key ) {
            $payload[ $key ] = $event;
        }

        /**
         * Filters any WordPress event before it is sent to OrchaSync.
         *
         * @param array  $payload
         * @param string $event
         */
        return apply_filters( 'orchasync_event_payload', $payload, $event );
    }

    /** @return array|null */
    private static function build( $object, $id ) {
        switch ( $object ) {
            case 'media':
                return self::media_payload( $id );
            case 'post':
                $post = get_post( $id );
                return $post ? self::post_payload( $post ) : null;
            case 'user':
                $user = get_userdata( $id );
                return $user ? self::user_payload( $user ) : null;
        }
        return null;
    }

    // ── Developer hook ───────────────────────────────────────────────────────

    /**
     * do_action( 'orchasync_send_event', $event, $data [, $send_now ] )
     *
     * @param string $event    Any name, e.g. booking.created. Letters, numbers, . _ - / only.
     * @param mixed  $data     Array (or object) of fields to send.
     * @param bool   $send_now true to send during this request.
     */
    public static function send_custom( $event, $data = [], $send_now = false ) {
        $event = preg_replace( '/[^A-Za-z0-9._\-\/]/', '', (string) $event );
        if ( $event === '' ) {
            return;
        }
        $data = is_object( $data ) ? get_object_vars( $data ) : (array) $data;
        if ( $send_now ) {
            self::dispatch( $event, '', $data );
            return;
        }
        self::queue( $event, '', 0, $data );
    }

    // ── Media ────────────────────────────────────────────────────────────────

    public static function on_media_added( $id )   { self::queue( 'media.added', 'media', $id ); }
    public static function on_media_updated( $id ) {
        if ( isset( self::$queued[ 'media.added:media:' . $id ] ) ) {
            return; // Same upload.
        }
        self::queue( 'media.updated', 'media', $id );
    }
    public static function on_media_deleted( $id ) {
        $payload = self::media_payload( $id );
        if ( $payload ) {
            self::queue( 'media.deleted', '', $id, $payload );
        }
    }

    /** @return array|null */
    public static function media_payload( $id ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== 'attachment' ) {
            return null;
        }
        $file = (string) get_post_meta( $id, '_wp_attached_file', true ); // e.g. 2026/12/photo.jpg
        $meta = wp_get_attachment_metadata( $id );
        $meta = is_array( $meta ) ? $meta : [];

        if ( preg_match( '#^(\d{4})/(\d{2})/#', $file, $m ) ) {
            $year  = $m[1];
            $month = $m[2];
        } else {
            $year  = get_post_time( 'Y', true, $post );
            $month = get_post_time( 'm', true, $post );
        }

        $sizes = [];
        if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
            foreach ( array_keys( $meta['sizes'] ) as $size ) {
                $src = wp_get_attachment_image_src( $id, $size );
                if ( $src ) {
                    $sizes[ $size ] = $src[0];
                }
            }
        }

        $path     = get_attached_file( $id );
        $filesize = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : ( $path && file_exists( $path ) ? (int) filesize( $path ) : 0 );

        return [
            'id'          => (int) $id,
            'url'         => (string) wp_get_attachment_url( $id ),
            'file'        => $file,
            'file_name'   => wp_basename( $file ),
            'year'        => (string) $year,
            'month'       => (string) $month,
            'mime_type'   => (string) $post->post_mime_type,
            'title'       => (string) $post->post_title,
            'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
            'caption'     => (string) $post->post_excerpt,
            'description' => (string) $post->post_content,
            'filesize'    => $filesize,
            'width'       => isset( $meta['width'] ) ? (int) $meta['width'] : null,
            'height'      => isset( $meta['height'] ) ? (int) $meta['height'] : null,
            'sizes'       => (object) $sizes,
            'parent_id'   => (int) $post->post_parent,
            'author_id'   => (int) $post->post_author,
            'date'        => get_post_time( DATE_ATOM, true, $post ),
            'modified'    => get_post_modified_time( DATE_ATOM, true, $post ),
        ];
    }

    // ── Posts and pages ──────────────────────────────────────────────────────

    /** Post types that never send post events (they have their own events, or are internal). */
    const SKIP_TYPES = [ 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request',
        'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face',
        'product', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'orchasync_log' ];

    /**
     * Every post type on this site that can send post events, including
     * custom ones from the theme or other plugins (events, courses,
     * listings…): slug => label.
     *
     * @return array<string, string>
     */
    public static function available_post_types() {
        $out = [];
        foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $slug => $type ) {
            if ( ! in_array( $slug, self::SKIP_TYPES, true ) ) {
                $out[ $slug ] = $type->labels->name ?? $slug;
            }
        }
        return $out;
    }

    /** The post types with any event ticked. */
    public static function post_types() {
        $out = [];
        foreach ( array_keys( self::available_post_types() ) as $type ) {
            foreach ( [ 'published', 'updated', 'deleted' ] as $verb ) {
                if ( OrchaSync_Settings::event_enabled( $type . '.' . $verb ) ) {
                    $out[] = $type;
                    break;
                }
            }
        }
        return $out;
    }

    private static function watches( $post ) {
        return $post
            && ! in_array( $post->post_type, self::SKIP_TYPES, true )
            && array_key_exists( $post->post_type, self::available_post_types() )
            && ! wp_is_post_revision( $post )
            && ! wp_is_post_autosave( $post );
    }

    /**
     * publish ← anything else: {post_type}.published
     * publish → anything else (draft, private, trash…): {post_type}.deleted
     */
    public static function on_post_status( $new, $old, $post ) {
        if ( ! self::watches( $post ) || $new === $old ) {
            return;
        }
        if ( $new === 'publish' ) {
            self::queue( OrchaSync_Settings::post_event( $post->post_type, 'published' ), 'post', $post->ID );
        } elseif ( $old === 'publish' ) {
            $event = OrchaSync_Settings::post_event( $post->post_type, 'deleted' );
            if ( OrchaSync_Settings::event_enabled( $event ) ) {
                self::queue( $event, '', $post->ID, self::post_payload( $post, $new ) );
            }
        }
    }

    /** A published item saved again: {post_type}.updated. */
    public static function on_post_updated( $id, $after, $before ) {
        if ( ! self::watches( $after ) || $after->post_status !== 'publish' || $before->post_status !== 'publish' ) {
            return;
        }
        if ( isset( self::$queued[ OrchaSync_Settings::post_event( $after->post_type, 'published' ) . ':post:' . $id ] ) ) {
            return;
        }
        self::queue( OrchaSync_Settings::post_event( $after->post_type, 'updated' ), 'post', $id );
    }

    /** Deleting a published item straight away (without the trash). */
    public static function on_post_deleting( $id, $post = null ) {
        $post = $post ?: get_post( $id );
        if ( self::watches( $post ) && $post->post_status === 'publish' ) {
            $event = OrchaSync_Settings::post_event( $post->post_type, 'deleted' );
            if ( OrchaSync_Settings::event_enabled( $event ) ) {
                self::queue( $event, '', $id, self::post_payload( $post, 'deleted' ) );
            }
        }
    }

    /**
     * The item's custom fields (meta not starting with _, which WordPress
     * and plugins use for internal data), and ACF fields when ACF is active.
     */
    private static function custom_fields( $post ) {
        $meta = [];
        foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
            if ( is_string( $key ) && $key !== '' && $key[0] !== '_' ) {
                $values       = array_map( 'maybe_unserialize', (array) $values );
                $meta[ $key ] = count( $values ) === 1 ? $values[0] : $values;
            }
        }
        $out = [ 'meta' => (object) $meta ];
        if ( function_exists( 'get_fields' ) ) {
            $acf = get_fields( $post->ID );
            if ( is_array( $acf ) && $acf ) {
                $out['acf'] = $acf;
            }
        }
        return $out;
    }

    /** @param WP_Post $post */
    public static function post_payload( $post, $status = null ) {
        $terms = [];
        foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
            $names = wp_get_post_terms( $post->ID, $tax, [ 'fields' => 'names' ] );
            if ( ! is_wp_error( $names ) && $names ) {
                $terms[ $tax ] = $names;
            }
        }
        $author = get_userdata( (int) $post->post_author );
        $thumb  = get_post_thumbnail_id( $post );

        return [
            'id'             => (int) $post->ID,
            'post_type'      => $post->post_type,
            'status'         => $status ?: $post->post_status,
            'title'          => get_the_title( $post ),
            'slug'           => $post->post_name,
            'url'            => (string) get_permalink( $post ),
            'excerpt'        => (string) $post->post_excerpt,
            'content'        => (string) $post->post_content,
            'author'         => $author ? [ 'id' => (int) $author->ID, 'name' => $author->display_name ] : null,
            'featured_image' => $thumb ? (string) wp_get_attachment_url( $thumb ) : null,
            'terms'          => (object) $terms,
            'parent_id'      => (int) $post->post_parent,
            'menu_order'     => (int) $post->menu_order,
            'date'           => get_post_time( DATE_ATOM, true, $post ),
            'modified'       => get_post_modified_time( DATE_ATOM, true, $post ),
        ] + self::custom_fields( $post );
    }

    // ── Users ────────────────────────────────────────────────────────────────

    public static function on_user_registered( $id ) { self::queue( 'user.registered', 'user', $id ); }
    public static function on_user_updated( $id ) {
        if ( isset( self::$queued[ 'user.registered:user:' . $id ] ) ) {
            return;
        }
        self::queue( 'user.updated', 'user', $id );
    }
    public static function on_user_deleted( $id ) {
        $user = get_userdata( $id );
        if ( $user ) {
            self::queue( 'user.deleted', '', $id, self::user_payload( $user ) );
        }
    }

    /** @param WP_User $user */
    public static function user_payload( $user ) {
        return [
            'id'           => (int) $user->ID,
            'login'        => $user->user_login,
            'email'        => $user->user_email,
            'first_name'   => (string) get_user_meta( $user->ID, 'first_name', true ),
            'last_name'    => (string) get_user_meta( $user->ID, 'last_name', true ),
            'display_name' => $user->display_name,
            'url'          => $user->user_url,
            'roles'        => array_values( (array) $user->roles ),
            'registered'   => $user->user_registered ? gmdate( DATE_ATOM, strtotime( $user->user_registered . ' UTC' ) ) : null,
        ];
    }

    // ── Forms ────────────────────────────────────────────────────────────────

    /** Contact Form 7 */
    public static function on_cf7( $form ) {
        if ( ! class_exists( 'WPCF7_Submission' ) ) {
            return;
        }
        $submission = WPCF7_Submission::get_instance();
        if ( ! $submission ) {
            return;
        }
        $fields = [];
        foreach ( (array) $submission->get_posted_data() as $name => $value ) {
            if ( strpos( (string) $name, '_' ) === 0 ) {
                continue; // CF7's own hidden fields.
            }
            $fields[ $name ] = is_array( $value ) ? implode( ', ', $value ) : $value;
        }
        self::form( 'contact_form_7', $form->id(), $form->title(), $fields, (string) $submission->get_meta( 'url' ) );
    }

    /** WPForms */
    public static function on_wpforms( $fields, $entry, $form_data, $entry_id ) {
        $out = [];
        foreach ( (array) $fields as $field ) {
            $label         = isset( $field['name'] ) && $field['name'] !== '' ? $field['name'] : 'field_' . ( $field['id'] ?? '' );
            $out[ $label ] = isset( $field['value'] ) ? $field['value'] : '';
        }
        $title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '';
        self::form( 'wpforms', isset( $form_data['id'] ) ? $form_data['id'] : 0, $title, $out, '', (int) $entry_id );
    }

    /** Gravity Forms */
    public static function on_gravity( $entry, $form ) {
        $out = [];
        foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
            $fid   = is_object( $field ) ? $field->id : ( $field['id'] ?? '' );
            $label = is_object( $field ) ? $field->label : ( $field['label'] ?? '' );
            if ( $fid === '' ) {
                continue;
            }
            $value = ( is_array( $entry ) && isset( $entry[ (string) $fid ] ) ? $entry[ (string) $fid ] : '' );
            if ( $value === '' || $value === null ) {
                // Multi-part fields (name, address, checkboxes) are stored as 1.3, 1.6…
                $parts = [];
                foreach ( (array) $entry as $k => $v ) {
                    if ( strpos( (string) $k, $fid . '.' ) === 0 && $v !== '' ) {
                        $parts[] = $v;
                    }
                }
                $value = implode( ' ', $parts );
            }
            $out[ $label !== '' ? $label : 'field_' . $fid ] = $value;
        }
        self::form( 'gravity_forms', $form['id'] ?? 0, $form['title'] ?? '', $out, (string) ( $entry['source_url'] ?? '' ), (int) ( $entry['id'] ?? 0 ) );
    }

    private static function form( $plugin, $form_id, $title, array $fields, $page_url = '', $entry_id = 0 ) {
        $only = OrchaSync_Settings::form_ids( $plugin );
        if ( $only && ! in_array( (int) $form_id, $only, true ) ) {
            return;
        }
        // contact_form_7.submitted, wpforms.submitted, gravity_forms.submitted
        self::queue( $plugin . '.submitted', '', 0, [
            'id'           => (int) $entry_id,
            'form_plugin'  => $plugin,
            'form_id'      => (int) $form_id,
            'form_title'   => (string) $title,
            'fields'       => (object) $fields,
            'page_url'     => $page_url,
            'submitted_at' => gmdate( DATE_ATOM ),
        ] );
    }
}

