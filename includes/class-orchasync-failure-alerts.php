<?php
/**
 * Optional "something didn't sync" emails for the site owner.
 *
 * OrchaSync emails its own users when a workflow fails, but it can't tell
 * anyone when it never received the data: OrchaSync was unreachable, the
 * request timed out, or it turned the request down (wrong token, listener
 * off). This class watches every request the plugin sends and emails the
 * addresses set in Settings → OrchaSync → Failure emails:
 *
 *   - Right away: failures are collected for a few minutes and sent as one
 *     email, at most one email an hour. When OrchaSync was unreachable and a
 *     request goes through again, one "working again" email follows.
 *   - Daily summary: one email a day listing the failures, if there were any.
 *
 * It also reports results OrchaSync sends back with success: false (the
 * workflow ran but the destination system turned the record down).
 *
 * Off by default. Uses wp_mail(), so it goes through the site's own mail
 * setup (an SMTP plugin if there is one).
 */

defined( 'ABSPATH' ) || exit;

class OrchaSync_Failure_Alerts {

    const BUFFER       = 'orchasync_failure_buffer';
    const STATE        = 'orchasync_failure_state';
    const SEND_HOOK    = 'orchasync_failure_alert';
    const DIGEST_HOOK  = 'orchasync_failure_digest';
    const BATCH_DELAY  = 300;   // collect a burst for 5 minutes
    const MIN_INTERVAL = 3600;  // at most one "right away" email an hour
    const KEEP         = 100;   // failures kept for the next email
    const LIST_IN_MAIL = 25;    // failures listed in one email
    const MAX_TO       = 5;

    public static function init() {
        add_action( 'orchasync_sync_failed',    [ __CLASS__, 'record' ], 10, 5 );
        add_action( 'orchasync_sync_succeeded', [ __CLASS__, 'succeeded' ], 10, 1 );
        add_action( self::SEND_HOOK,      [ __CLASS__, 'send_pending' ] );
        add_action( self::DIGEST_HOOK,    [ __CLASS__, 'send_digest' ] );
        add_action( 'admin_init',         [ __CLASS__, 'schedule_digest' ] );
    }

    // ── Settings ──────────────────────────────────────────────────────────────

    public static function enabled() {
        return (bool) OrchaSync_Settings::get_option( 'alerts_enabled', 0 );
    }

    public static function mode() {
        return OrchaSync_Settings::get_option( 'alerts_mode', 'immediate' ) === 'daily' ? 'daily' : 'immediate';
    }

    /** @return string[] */
    public static function recipients() {
        $list = self::parse_recipients( (string) OrchaSync_Settings::get_option( 'alerts_to', '' ) );
        return $list ? $list : array_filter( [ (string) get_option( 'admin_email' ) ] );
    }

    /** "a@x.com, b@y.com; c@z.com" → valid, unique addresses (up to MAX_TO). */
    public static function parse_recipients( $text ) {
        $out = [];
        foreach ( preg_split( '/[\s,;]+/', (string) $text ) as $email ) {
            $email = sanitize_email( $email );
            if ( $email !== '' && is_email( $email ) && ! in_array( strtolower( $email ), array_map( 'strtolower', $out ), true ) ) {
                $out[] = $email;
            }
        }
        return array_slice( $out, 0, self::MAX_TO );
    }

    /** Keeps the daily event in step with the chosen mode. */
    public static function schedule_digest() {
        $want = self::enabled() && self::mode() === 'daily';
        $next = wp_next_scheduled( self::DIGEST_HOOK );
        if ( $want && ! $next ) {
            // Around 8am site time.
            $at = strtotime( 'tomorrow 08:00', current_time( 'timestamp' ) ) - ( (int) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
            wp_schedule_event( $at, 'daily', self::DIGEST_HOOK );
        } elseif ( ! $want && $next ) {
            wp_clear_scheduled_hook( self::DIGEST_HOOK );
        }
    }

    // ── Recording ─────────────────────────────────────────────────────────────

    /**
     * @param int    $object_id Order, product, post or user ID (0 if none).
     * @param string $event     The event that was being sent.
     * @param int    $status    HTTP status (0 = no response: unreachable or timed out).
     * @param string $message   What went wrong.
     * @param string $source    'send' (WordPress → OrchaSync) or 'result' (OrchaSync reported a failure).
     */
    public static function record( $object_id, $event, $status, $message, $source = 'send' ) {
        if ( ! self::enabled() || $event === 'connection_test' ) {
            return;
        }

        $buffer = self::buffer();
        $buffer['items'][] = [
            'time'      => time(),
            'object_id' => (int) $object_id,
            'event'     => (string) $event,
            'status'    => (int) $status,
            'message'   => wp_strip_all_tags( (string) $message ),
            'source'    => $source,
        ];
        $buffer['total']++;
        if ( count( $buffer['items'] ) > self::KEEP ) {
            $buffer['items'] = array_slice( $buffer['items'], -self::KEEP );
        }
        update_option( self::BUFFER, $buffer, false );

        // OrchaSync unreachable, timing out or erroring on its side: remember
        // it, so the first request that goes through again can say so.
        if ( $source === 'send' && ( (int) $status === 0 || (int) $status >= 500 ) ) {
            $state         = self::state();
            $state['down'] = $state['down'] ?: time();
            update_option( self::STATE, $state, false );
        }

        if ( self::mode() === 'immediate' && ! wp_next_scheduled( self::SEND_HOOK ) ) {
            $state = self::state();
            $at    = max( time() + self::BATCH_DELAY, (int) $state['last_sent'] + self::MIN_INTERVAL );
            wp_schedule_single_event( $at, self::SEND_HOOK );
        }
    }

    /** A request went through: if OrchaSync had been unreachable, say it's back. */
    public static function succeeded( $event = '' ) {
        if ( $event === 'connection_test' ) {
            return;
        }
        $state = self::state();
        if ( ! $state['down'] ) {
            return;
        }
        $down_since     = (int) $state['down'];
        $was_alerted    = (int) $state['last_sent'] >= $down_since;
        $state['down']  = 0;
        update_option( self::STATE, $state, false );

        // Only worth an email if someone was told it was failing.
        if ( self::enabled() && self::mode() === 'immediate' && $was_alerted && OrchaSync_Settings::get_option( 'alerts_recovery', 1 ) ) {
            self::mail(
                sprintf( /* translators: %s: value */ __( '[%s] OrchaSync syncing works again', 'orchasync' ), self::site_name() ),
                sprintf(
                    /* translators: 1: site name, 2: date and time */
                    __( "Good news: %1\$s reached OrchaSync again at %2\$s.\n\nNew orders and changes are being sent as usual. Items that failed while it was down were not sent again on their own: check the list in the earlier email, and resend orders from the order screen (OrchaSync box → Force Sync).", 'orchasync' ),
                    self::site_name(),
                    wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
                ) . self::footer()
            );
        }
    }

    // ── Sending ───────────────────────────────────────────────────────────────

    public static function send_pending() {
        self::send( false );
    }

    public static function send_digest() {
        if ( self::mode() === 'daily' ) {
            self::send( true );
        }
    }

    /** Emails what's in the buffer, then clears it. Returns false when there was nothing to send. */
    public static function send( $digest = false ) {
        if ( ! self::enabled() ) {
            return false;
        }
        $buffer = self::buffer();
        if ( empty( $buffer['items'] ) ) {
            return false;
        }

        $total   = (int) $buffer['total'];
        $items   = array_reverse( $buffer['items'] ); // newest first
        $subject = $digest
            /* translators: 1: site name, 2: number of failures */
            ? sprintf( _n( '[%1$s] %2$d item did not sync to OrchaSync today', '[%1$s] %2$d items did not sync to OrchaSync today', $total, 'orchasync' ), self::site_name(), $total )
            /* translators: 1: site name, 2: number of failures */
            : sprintf( _n( '[%1$s] %2$d item did not sync to OrchaSync', '[%1$s] %2$d items did not sync to OrchaSync', $total, 'orchasync' ), self::site_name(), $total );

        $lines = [];
        foreach ( array_slice( $items, 0, self::LIST_IN_MAIL ) as $item ) {
            $lines[] = self::describe( $item );
        }
        $more = $total - count( $lines );

        /* translators: %s: site name */
        $body  = sprintf( __( "These items from %s didn't sync through OrchaSync:", 'orchasync' ), self::site_name() ) . "\n\n";
        $body .= implode( "\n\n", $lines ) . "\n";
        if ( $more > 0 ) {
            /* translators: %d: number of failures not listed */
            $body .= "\n" . sprintf( __( '…and %d more. The request log lists every one.', 'orchasync' ), $more ) . "\n";
        }
        $body .= "\n" . self::advice( $items );
        $body .= self::footer();

        self::mail( $subject, $body );

        $state              = self::state();
        $state['last_sent'] = time();
        update_option( self::STATE, $state, false );
        update_option( self::BUFFER, [ 'items' => [], 'total' => 0 ], false );

        return true;
    }

    /** A sample email, from the settings page, so people can check delivery. */
    public static function send_test() {
        $sample = [
            'time' => time(), 'object_id' => 0, 'event' => 'order_created', 'status' => 0,
            'message' => __( 'This is a test. No order was affected.', 'orchasync' ), 'source' => 'send',
        ];
        return self::mail(
            sprintf( /* translators: %s: value */ __( '[%s] Test: OrchaSync failure email', 'orchasync' ), self::site_name() ),
            __( "This is how you'll hear about items that don't sync:", 'orchasync' ) . "\n\n" . self::describe( $sample ) . "\n" . self::footer()
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function describe( $item ) {
        $when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $item['time'] );
        $what = self::label( $item );
        $why  = $item['source'] === 'result'
            ? __( 'OrchaSync reported that the destination turned it down', 'orchasync' )
            : ( (int) $item['status'] === 0
                ? __( "OrchaSync couldn't be reached (down or timed out)", 'orchasync' )
                /* translators: %d: HTTP status */
                : sprintf( __( 'OrchaSync answered HTTP %d', 'orchasync' ), (int) $item['status'] ) );

        $line = "• {$what} ({$item['event']}), {$when}\n  {$why}";
        if ( $item['message'] !== '' ) {
            $line .= ': ' . mb_substr( $item['message'], 0, 300 );
        }
        $link = self::edit_link( $item );
        if ( $link ) {
            $line .= "\n  " . $link;
        }
        return $line;
    }

    private static function label( $item ) {
        $id = (int) $item['object_id'];
        if ( ! $id ) {
            return __( 'An event', 'orchasync' );
        }
        if ( strpos( $item['event'], 'order' ) === 0 && function_exists( 'wc_get_order' ) && ( $order = wc_get_order( $id ) ) ) {
            /* translators: %s: order number */
            return sprintf( __( 'Order #%s', 'orchasync' ), $order->get_order_number() );
        }
        if ( strpos( $item['event'], 'user' ) === 0 ) {
            /* translators: %d: user ID */
            return sprintf( __( 'User #%d', 'orchasync' ), $id );
        }
        $title = get_the_title( $id );
        return $title !== '' ? sprintf( '"%s" (#%d)', $title, $id ) : sprintf( '#%d', $id );
    }

    private static function edit_link( $item ) {
        $id = (int) $item['object_id'];
        if ( ! $id ) {
            return '';
        }
        if ( strpos( $item['event'], 'order' ) === 0 && function_exists( 'wc_get_order' ) && ( $order = wc_get_order( $id ) ) ) {
            return $order->get_edit_order_url();
        }
        if ( strpos( $item['event'], 'user' ) === 0 ) {
            return admin_url( 'user-edit.php?user_id=' . $id );
        }
        return get_post( $id ) ? admin_url( 'post.php?post=' . $id . '&action=edit' ) : '';
    }

    private static function advice( $items ) {
        $statuses = array_map( function ( $i ) { return $i['source'] === 'result' ? -1 : (int) $i['status']; }, $items );
        $tips     = [];
        if ( in_array( 0, $statuses, true ) || array_filter( $statuses, function ( $s ) { return $s >= 500; } ) ) {
            $tips[] = __( '- OrchaSync was unreachable or had a problem. Try "Test Connection" in the plugin settings; if it keeps failing, contact support@orchasync.com.', 'orchasync' );
        }
        if ( array_intersect( [ 401, 403 ], $statuses ) ) {
            $tips[] = __( '- OrchaSync refused the request. Check the listener token and signing secret in the plugin settings match the listener in OrchaSync.', 'orchasync' );
        }
        if ( array_intersect( [ 404, 410 ], $statuses ) ) {
            $tips[] = __( '- The listener URL was not found. Check it in OrchaSync → Listeners.', 'orchasync' );
        }
        if ( in_array( -1, $statuses, true ) ) {
            $tips[] = __( "- For items the destination turned down, open the run in OrchaSync's run history to see why.", 'orchasync' );
        }
        $tips[] = __( '- Orders can be sent again from the order screen (OrchaSync box → Force Sync).', 'orchasync' );

        return __( 'What to do:', 'orchasync' ) . "\n" . implode( "\n", $tips ) . "\n";
    }

    private static function footer() {
        return "\n—\n" . sprintf(
            /* translators: 1: logs URL, 2: settings URL */
            __( "Request log: %1\$s\nTurn these emails off or change who gets them: %2\$s", 'orchasync' ),
            admin_url( 'admin.php?page=orchasync-logs' ),
            admin_url( 'admin.php?page=orchasync-settings' )
        ) . "\n";
    }

    private static function mail( $subject, $body ) {
        $to = self::recipients();
        if ( ! $to ) {
            return false;
        }
        return wp_mail( $to, $subject, $body );
    }

    private static function site_name() {
        return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ?: wp_parse_url( home_url(), PHP_URL_HOST );
    }

    private static function buffer() {
        $b = get_option( self::BUFFER, [] );
        return [
            'items' => isset( $b['items'] ) && is_array( $b['items'] ) ? $b['items'] : [],
            'total' => isset( $b['total'] ) ? (int) $b['total'] : 0,
        ];
    }

    private static function state() {
        $s = get_option( self::STATE, [] );
        return [
            'down'      => isset( $s['down'] ) ? (int) $s['down'] : 0,
            'last_sent' => isset( $s['last_sent'] ) ? (int) $s['last_sent'] : 0,
        ];
    }
}
