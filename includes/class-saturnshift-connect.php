<?php
/**
 * "Connect with SaturnShift" OAuth handshake (authorization_code + PKCE).
 *
 * Three admin-post actions:
 *   saturnshift_connect_start   - generate PKCE + state, redirect to consent.
 *   saturnshift_oauth_callback  - consent returns here with ?code&state; verify
 *                                 state, exchange the code, sync config + webhook.
 *   saturnshift_disconnect      - revoke and forget the connection.
 *
 * There is no client secret in the plugin: PKCE + the state parameter secure the
 * public client. The redirect_uri is this store's own admin-post URL over https.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Connect {

    const PKCE_TRANSIENT   = 'saturnshift_oauth_pkce';
    const NOTICE_TRANSIENT = 'saturnshift_connect_notice';
    const SCOPES           = 'checkout:write config:read transactions:read refunds:write';

    public static function register() {
        add_action( 'admin_post_saturnshift_connect_start', array( __CLASS__, 'start' ) );
        add_action( 'admin_post_saturnshift_oauth_callback', array( __CLASS__, 'callback' ) );
        add_action( 'admin_post_saturnshift_disconnect', array( __CLASS__, 'disconnect' ) );
    }

    private static function settings_url( $args = array() ) {
        return add_query_arg(
            array_merge(
                array( 'page' => 'wc-settings', 'tab' => 'checkout', 'section' => SATURNSHIFT_WC_GATEWAY_ID ),
                $args
            ),
            admin_url( 'admin.php' )
        );
    }

    public static function callback_redirect_uri() {
        // Bound at authorize time and re-sent at token exchange — must match
        // exactly, so keep this stable (no extra query args).
        return admin_url( 'admin-post.php?action=saturnshift_oauth_callback' );
    }

    private static function base64url( $bin ) {
        return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
    }

    private static function set_notice( $type, $message ) {
        set_transient( self::NOTICE_TRANSIENT, array( 'type' => $type, 'message' => $message ), 60 );
    }

    public static function take_notice() {
        $n = get_transient( self::NOTICE_TRANSIENT );
        if ( $n ) {
            delete_transient( self::NOTICE_TRANSIENT );
        }
        return $n ?: null;
    }

    /** Step 1: build PKCE + state and redirect to the consent screen. */
    public static function start() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'saturnshift-for-woocommerce' ) );
        }
        check_admin_referer( 'saturnshift_connect' );

        $verifier  = self::base64url( random_bytes( 32 ) );
        $challenge = self::base64url( hash( 'sha256', $verifier, true ) );
        $state     = self::base64url( random_bytes( 16 ) );
        $redirect  = self::callback_redirect_uri();

        set_transient( self::PKCE_TRANSIENT, array(
            'verifier'     => $verifier,
            'state'        => $state,
            'redirect_uri' => $redirect,
        ), 15 * MINUTE_IN_SECONDS );

        $authorize = saturnshift_app_base() . '/oauth/authorize?' . http_build_query( array(
            'client_id'             => SATURNSHIFT_APP_CLIENT_ID,
            'redirect_uri'          => $redirect,
            'response_type'         => 'code',
            'scope'                 => self::SCOPES,
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
        ) );

        // Redirect to the SaturnShift consent screen, which lives on a fixed,
        // trusted host (saturnshift_app_base()). wp_safe_redirect() is not used on
        // purpose: it limits redirects to the local host and would block this
        // cross-host OAuth handoff. The destination is a constant, not user input.
        wp_redirect( $authorize ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external OAuth authorize URL on a trusted, non-user-controlled host.
        exit;
    }

    /** Step 2: consent returns here with ?code&state. Exchange + sync. */
    public static function callback() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'saturnshift-for-woocommerce' ) );
        }

        $stored = get_transient( self::PKCE_TRANSIENT );
        delete_transient( self::PKCE_TRANSIENT );

        // This handler is the OAuth 2.0 redirect endpoint: the browser arrives
        // here from the SaturnShift consent screen, not from a WordPress form, so
        // a WP nonce cannot be present. CSRF is prevented by the `state` value,
        // which we compare against the stored one with hash_equals() below. The
        // inputs are still unslashed + sanitized before use.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        // Denied or errored at the consent screen.
        if ( isset( $_GET['error'] ) ) {
            self::set_notice( 'error', __( 'Connection was cancelled.', 'saturnshift-for-woocommerce' ) );
            wp_safe_redirect( self::settings_url() );
            exit;
        }

        $code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
        $state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ( ! $stored || empty( $stored['state'] ) || ! hash_equals( $stored['state'], $state ) ) {
            self::set_notice( 'error', __( 'Connection could not be verified (state mismatch). Please try again.', 'saturnshift-for-woocommerce' ) );
            wp_safe_redirect( self::settings_url() );
            exit;
        }
        if ( '' === $code ) {
            self::set_notice( 'error', __( 'No authorization code was returned. Please try again.', 'saturnshift-for-woocommerce' ) );
            wp_safe_redirect( self::settings_url() );
            exit;
        }

        $client = new SaturnShift_Client();
        $exchanged = $client->exchange_code( $code, $stored['verifier'], $stored['redirect_uri'] );
        if ( is_wp_error( $exchanged ) ) {
            self::set_notice( 'error', sprintf(
                /* translators: %s: error message */
                __( 'Could not complete the connection: %s', 'saturnshift-for-woocommerce' ),
                $exchanged->get_error_message()
            ) );
            wp_safe_redirect( self::settings_url() );
            exit;
        }

        // Connected. Pull config + register the webhook (both non-fatal).
        $config = $client->get_config();
        if ( ! is_wp_error( $config ) ) {
            update_option( SaturnShift_Gateway::CONFIG_OPTION, $config );
        }

        $registration = $client->register_webhook( SaturnShift_Gateway::webhook_url() );
        if ( ! is_wp_error( $registration ) && ! empty( $registration['signing_secret'] ) ) {
            update_option( SaturnShift_Gateway::WEBHOOK_SECRET_OPTION, $registration['signing_secret'] );
        }

        // Turn the gateway on now that it's usable.
        $settings = get_option( 'woocommerce_' . SATURNSHIFT_WC_GATEWAY_ID . '_settings', array() );
        if ( is_array( $settings ) ) {
            $settings['enabled'] = 'yes';
            update_option( 'woocommerce_' . SATURNSHIFT_WC_GATEWAY_ID . '_settings', $settings );
        }

        self::set_notice( 'success', __( 'Connected to SaturnShift.', 'saturnshift-for-woocommerce' ) );
        wp_safe_redirect( self::settings_url() );
        exit;
    }

    /** Disconnect: revoke server-side and clear local state. */
    public static function disconnect() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'saturnshift-for-woocommerce' ) );
        }
        check_admin_referer( 'saturnshift_disconnect' );

        $client = new SaturnShift_Client();
        $client->disconnect();
        delete_option( SaturnShift_Gateway::CONFIG_OPTION );
        delete_option( SaturnShift_Gateway::WEBHOOK_SECRET_OPTION );

        self::set_notice( 'success', __( 'Disconnected from SaturnShift.', 'saturnshift-for-woocommerce' ) );
        wp_safe_redirect( self::settings_url() );
        exit;
    }
}
