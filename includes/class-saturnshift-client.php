<?php
/**
 * SaturnShift Partner API client (Connect / OAuth authorization_code + PKCE).
 *
 * The store connects via the "Connect with SaturnShift" flow, which yields a
 * rotating refresh token stored in options. This client:
 *   - exchanges an authorization code for tokens (exchange_code),
 *   - keeps a short-lived access token cached in a transient, refreshing it from
 *     the refresh token as needed,
 *   - makes authenticated calls: get_config, create_checkout, register_webhook,
 *   - and revokes on disconnect.
 *
 * There is no client_secret — this is a public PKCE client. The client_id is the
 * fixed app id (SATURNSHIFT_APP_CLIENT_ID).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Client {

    const ACCESS_TOKEN_TRANSIENT = 'saturnshift_access_token';
    const REFRESH_TOKEN_OPTION   = 'saturnshift_refresh_token';

    /** @var string */
    private $api_base;

    public function __construct() {
        $this->api_base = saturnshift_api_base();
    }

    public function is_connected() {
        return '' !== (string) get_option( self::REFRESH_TOKEN_OPTION, '' );
    }

    private function client_id() {
        return SATURNSHIFT_APP_CLIENT_ID;
    }

    /**
     * Exchange an authorization code (+ PKCE verifier) for tokens. Stores both.
     *
     * @return true|WP_Error
     */
    public function exchange_code( $code, $code_verifier, $redirect_uri ) {
        $res = $this->token_request( array(
            'grant_type'    => 'authorization_code',
            'client_id'     => $this->client_id(),
            'code'          => $code,
            'code_verifier' => $code_verifier,
            'redirect_uri'  => $redirect_uri,
        ) );
        if ( is_wp_error( $res ) ) {
            return $res;
        }
        $this->store_tokens( $res );
        return true;
    }

    /**
     * Get a valid access token, refreshing from the refresh token if needed.
     *
     * @return string|WP_Error
     */
    public function get_token( $force = false ) {
        if ( ! $force ) {
            $cached = get_transient( self::ACCESS_TOKEN_TRANSIENT );
            if ( is_string( $cached ) && '' !== $cached ) {
                return $cached;
            }
        }

        $refresh = get_option( self::REFRESH_TOKEN_OPTION, '' );
        if ( '' === $refresh ) {
            return new WP_Error( 'saturnshift_not_connected', __( 'Not connected to SaturnShift.', 'saturnshift-for-woocommerce' ) );
        }

        $res = $this->token_request( array(
            'grant_type'    => 'refresh_token',
            'client_id'     => $this->client_id(),
            'refresh_token' => $refresh,
        ) );

        if ( is_wp_error( $res ) ) {
            // A rejected refresh token means the connection is dead (revoked or
            // expired). Clear local state so the UI shows "Connect" again.
            if ( 'invalid_grant' === $res->get_error_code() ) {
                $this->forget_tokens();
            }
            return $res;
        }

        $this->store_tokens( $res );
        return $res['access_token'];
    }

    /**
     * Authenticated request against the partner API. Refreshes once on 401.
     *
     * @return array|WP_Error
     */
    public function request( $method, $path, $body = null, $retry = true ) {
        $token = $this->get_token();
        if ( is_wp_error( $token ) ) {
            return $token;
        }

        $args = array(
            'method'  => $method,
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Accept'        => 'application/json',
            ),
        );
        if ( null !== $body ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode( $body );
        }

        $response = wp_remote_request( $this->api_base . $path, $args );
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 401 === $code && $retry ) {
            $fresh = $this->get_token( true );
            if ( is_wp_error( $fresh ) ) {
                return $fresh;
            }
            return $this->request( $method, $path, $body, false );
        }

        if ( $code < 200 || $code >= 300 ) {
            $desc = isset( $data['error_description'] ) ? $data['error_description'] : ( isset( $data['error'] ) ? $data['error'] : ( 'HTTP ' . $code ) );
            SaturnShift_Logger::error( $method . ' ' . $path . ' failed (' . $code . '): ' . $desc );
            return new WP_Error( 'saturnshift_api_error', $desc, array( 'status' => $code ) );
        }

        return is_array( $data ) ? $data : array();
    }

    /** GET /v1/merchant/config */
    public function get_config() {
        return $this->request( 'GET', '/v1/merchant/config' );
    }

    /** POST /v1/checkout */
    public function create_checkout( $args ) {
        return $this->request( 'POST', '/v1/checkout', $args );
    }

    /**
     * POST /v1/refund — refund a payment by its order reference.
     *
     * @param string     $external_reference The WooCommerce order id.
     * @param float|null $amount Refund amount (null = full).
     * @param string     $reason Optional reason.
     * @return array|WP_Error
     */
    public function refund( $external_reference, $amount = null, $reason = '' ) {
        $body = array( 'external_reference' => (string) $external_reference );
        if ( null !== $amount ) {
            $body['amount'] = (float) $amount;
        }
        if ( '' !== $reason ) {
            $body['reason'] = $reason;
        }
        return $this->request( 'POST', '/v1/refund', $body );
    }

    /** POST /v1/webhooks — idempotent self-registration. */
    public function register_webhook( $url, $events = array() ) {
        return $this->request( 'POST', '/v1/webhooks', array(
            'url'         => $url,
            'events'      => $events,
            'description' => 'WooCommerce connector (' . home_url() . ')',
        ) );
    }

    /**
     * Revoke the refresh token server-side and forget everything locally.
     */
    public function disconnect() {
        $refresh = get_option( self::REFRESH_TOKEN_OPTION, '' );
        if ( '' !== $refresh ) {
            wp_remote_post( $this->api_base . '/oauth/revoke', array(
                'timeout' => 15,
                'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
                'body'    => array( 'token' => $refresh, 'client_id' => $this->client_id() ),
            ) );
        }
        $this->forget_tokens();
    }

    // ---- internals ----------------------------------------------------------

    private function token_request( $body ) {
        $response = wp_remote_post( $this->api_base . '/oauth/token', array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
            'body'    => $body,
        ) );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( 200 !== $code || empty( $data['access_token'] ) ) {
            $err  = isset( $data['error'] ) ? $data['error'] : 'token_error';
            $desc = isset( $data['error_description'] ) ? $data['error_description'] : $err;
            return new WP_Error( $err, $desc, array( 'status' => $code ) );
        }
        return $data;
    }

    private function store_tokens( $data ) {
        $expires = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600;
        set_transient( self::ACCESS_TOKEN_TRANSIENT, $data['access_token'], max( 60, $expires - 60 ) );
        // Refresh tokens rotate on every use — always persist the newest.
        if ( ! empty( $data['refresh_token'] ) ) {
            update_option( self::REFRESH_TOKEN_OPTION, $data['refresh_token'], false );
        }
    }

    private function forget_tokens() {
        delete_transient( self::ACCESS_TOKEN_TRANSIENT );
        delete_option( self::REFRESH_TOKEN_OPTION );
    }
}
