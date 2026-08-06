<?php
/**
 * WooCommerce Blocks integration for the SaturnShift gateway.
 *
 * Registers the gateway with the block-based cart/checkout so it renders there
 * (a classic WC_Payment_Gateway alone only appears in the shortcode checkout).
 * The gateway is a redirect gateway with no on-page fields, so the block method
 * just shows its title + description; process_payment() still runs server-side
 * via the Store API and returns the redirect.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class SaturnShift_Blocks_Support extends AbstractPaymentMethodType {

    protected $name = SATURNSHIFT_WC_GATEWAY_ID;

    public function initialize() {
        $this->settings = get_option( 'woocommerce_' . SATURNSHIFT_WC_GATEWAY_ID . '_settings', array() );
    }

    /** Show in the block checkout only when enabled AND connected. */
    public function is_active() {
        $enabled   = isset( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
        $connected = '' !== (string) get_option( 'saturnshift_refresh_token', '' );
        return $enabled && $connected;
    }

    public function get_payment_method_script_handles() {
        $handle = 'saturnshift-blocks';
        wp_register_script(
            $handle,
            SATURNSHIFT_WC_URL . 'assets/js/blocks.js',
            array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
            SATURNSHIFT_WC_VERSION,
            true
        );
        return array( $handle );
    }

    /** Data exposed to the block JS as wc.wcSettings.getSetting('saturnshift_data'). */
    public function get_payment_method_data() {
        return array(
            'title'       => $this->get_setting( 'title', __( 'Card, bank or crypto (SaturnShift)', 'saturnshift-for-woocommerce' ) ),
            'description' => $this->get_setting( 'description', __( 'Pay securely with a card, bank transfer or stablecoin. You will be redirected to complete your payment.', 'saturnshift-for-woocommerce' ) ),
            'supports'    => array( 'products' ),
        );
    }
}
