<?php
/**
 * Thin wrapper over the WooCommerce logger, gated by the gateway's "debug"
 * setting. Logs land under WooCommerce > Status > Logs, source "saturnshift".
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Logger {

    /** @var \WC_Logger_Interface|null */
    private static $logger = null;

    private static function enabled() {
        $settings = get_option( 'woocommerce_' . SATURNSHIFT_WC_GATEWAY_ID . '_settings', array() );
        return isset( $settings['debug'] ) && 'yes' === $settings['debug'];
    }

    public static function log( $message, $level = 'info' ) {
        if ( ! self::enabled() || ! function_exists( 'wc_get_logger' ) ) {
            return;
        }
        if ( null === self::$logger ) {
            self::$logger = wc_get_logger();
        }
        if ( ! is_string( $message ) ) {
            $message = wp_json_encode( $message );
        }
        self::$logger->log( $level, $message, array( 'source' => 'saturnshift' ) );
    }

    public static function error( $message ) {
        self::log( $message, 'error' );
    }
}
