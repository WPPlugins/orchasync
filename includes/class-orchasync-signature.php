<?php
defined( 'ABSPATH' ) || exit;

/**
 * HMAC-SHA256 request signing, matching OrchaSync's X-FC-Signature convention.
 *
 * OrchaSync verifies inbound webhooks with:
 *     hash_equals( hash_hmac('sha256', $rawBody, $secret), strtolower($header) )
 *
 * so we sign the exact request body with the shared secret and send the
 * lowercase-hex digest in the X-FC-Signature header. The same helper verifies
 * inbound signatures, keeping both directions byte-for-byte consistent.
 *
 * Pure PHP (no WordPress calls) so the crypto is unit-testable on its own.
 */
class OrchaSync_Signature {

    const HEADER = 'X-FC-Signature';

    /**
     * Compute the lowercase-hex HMAC-SHA256 of a body with a secret.
     *
     * @param string $body
     * @param string $secret
     * @return string  Empty string if no secret (nothing to sign).
     */
    public static function sign( $body, $secret ) {
        $secret = (string) $secret;
        if ( $secret === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', (string) $body, $secret );
    }

    /**
     * Constant-time verification of a provided signature against the body.
     *
     * @param string $body
     * @param string $secret
     * @param string $provided  The signature received (any case).
     * @return bool  False when the secret or provided signature is empty.
     */
    public static function verify( $body, $secret, $provided ) {
        $secret   = (string) $secret;
        $provided = (string) $provided;
        if ( $secret === '' || $provided === '' ) {
            return false;
        }
        $expected = self::sign( $body, $secret );

        return hash_equals( $expected, strtolower( $provided ) );
    }
}
