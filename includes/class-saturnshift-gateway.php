<?php
/**
 * SaturnShift payment gateway (redirect model, Connect onboarding).
 *
 * Configuration is minimal: the merchant clicks "Connect with SaturnShift"
 * (OAuth, no keys), and the plugin pulls the merchant's real config and opens
 * hosted checkouts. Order state is driven by inbound webhooks
 * (class-saturnshift-webhook.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Gateway extends WC_Payment_Gateway {

    const CONFIG_OPTION         = 'saturnshift_merchant_config';
    const WEBHOOK_SECRET_OPTION = 'saturnshift_webhook_secret';

    public function __construct() {
        $this->id                 = SATURNSHIFT_WC_GATEWAY_ID;
        $this->method_title       = __( 'SaturnShift', 'saturnshift-for-woocommerce' );
        $this->method_description = __( 'Accept cards, ACH, USDC and USDT via SaturnShift. Refunds, reporting, settlements and payment links are managed in your SaturnShift dashboard, not WordPress.', 'saturnshift-for-woocommerce' );
        $this->has_fields         = false;
        $this->icon               = apply_filters( 'saturnshift_icon_url', SATURNSHIFT_WC_URL . 'assets/img/saturnshift.png' );

        // Refunds can be issued from WooCommerce (routed to SaturnShift's refund
        // engine) OR from the SaturnShift dashboard; either way the payment.refunded
        // webhook keeps them in sync. Disputes/reporting/settlements stay in SaturnShift.
        $this->supports = array( 'products', 'refunds' );

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title' );
        $this->description = $this->get_option( 'description' );
        $this->enabled     = $this->get_option( 'enabled' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    public function init_form_fields() {
        $this->form_fields = array(
            'enabled'     => array(
                'title'   => __( 'Enable/Disable', 'saturnshift-for-woocommerce' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable SaturnShift', 'saturnshift-for-woocommerce' ),
                'default' => 'no',
            ),
            'title'       => array(
                'title'    => __( 'Title', 'saturnshift-for-woocommerce' ),
                'type'     => 'text',
                'default'  => __( 'Card, bank or crypto (SaturnShift)', 'saturnshift-for-woocommerce' ),
                'desc_tip' => true,
            ),
            'description' => array(
                'title'   => __( 'Description', 'saturnshift-for-woocommerce' ),
                'type'    => 'textarea',
                'default' => __( 'Pay securely with a card, bank transfer or stablecoin. You will be redirected to complete your payment.', 'saturnshift-for-woocommerce' ),
            ),
            'debug'       => array(
                'title'   => __( 'Debug logging', 'saturnshift-for-woocommerce' ),
                'type'    => 'checkbox',
                'label'   => __( 'Log API calls and webhooks to WooCommerce > Status > Logs', 'saturnshift-for-woocommerce' ),
                'default' => 'no',
            ),
        );
    }

    private function get_client() {
        return new SaturnShift_Client();
    }

    public static function webhook_url() {
        return get_rest_url( null, 'saturnshift/v1/webhook' );
    }

    private function is_connected() {
        return $this->get_client()->is_connected();
    }

    /** Connection panel + notices above the settings form. */
    public function admin_options() {
        echo '<h2>' . esc_html__( 'SaturnShift', 'saturnshift-for-woocommerce' ) . '</h2>';

        $notice = SaturnShift_Connect::take_notice();
        if ( $notice ) {
            $class = 'success' === $notice['type'] ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p>' . esc_html( $notice['message'] ) . '</p></div>';
        }

        $config = get_option( self::CONFIG_OPTION );
        $connected = $this->is_connected();

        echo '<div style="margin:12px 0;padding:16px;border:1px solid #e2e4e7;border-radius:8px;background:#fff;">';
        if ( $connected ) {
            $name = ( is_array( $config ) && ! empty( $config['merchant']['name'] ) ) ? $config['merchant']['name'] : __( 'your SaturnShift account', 'saturnshift-for-woocommerce' );

            $methods = ( is_array( $config ) && isset( $config['payment_methods'] ) ) ? $config['payment_methods'] : array();
            $on = array();
            foreach ( array( 'card' => 'Cards', 'ach' => 'ACH', 'usdc' => 'USDC', 'usdt' => 'USDT' ) as $key => $label ) {
                if ( ! empty( $methods[ $key ] ) ) {
                    $on[] = $label;
                }
            }

            echo '<p style="margin:0 0 4px;font-weight:600;color:#1a7f37;">✓ ' . esc_html__( 'Connected', 'saturnshift-for-woocommerce' ) . '</p>';
            echo '<p style="margin:0 0 12px;color:#555;">' . esc_html( sprintf(
                /* translators: 1: merchant name, 2: methods */
                __( 'Connected as %1$s. Methods: %2$s.', 'saturnshift-for-woocommerce' ),
                $name,
                $on ? implode( ', ', $on ) : __( 'none yet, finish onboarding in SaturnShift', 'saturnshift-for-woocommerce' )
            ) ) . '</p>';

            // NOTE: this renders INSIDE WooCommerce's settings <form>, so we must
            // NOT nest a <form> here (invalid HTML breaks the outer Save). Use a
            // nonce'd link to admin-post.php instead.
            $disconnect_url = wp_nonce_url( admin_url( 'admin-post.php?action=saturnshift_disconnect' ), 'saturnshift_disconnect' );
            echo '<a href="' . esc_url( $disconnect_url ) . '" class="button">' . esc_html__( 'Disconnect', 'saturnshift-for-woocommerce' ) . '</a>';
        } else {
            echo '<p style="margin:0 0 12px;color:#555;">' . esc_html__( 'Connect your store to SaturnShift in one click. No API keys to copy.', 'saturnshift-for-woocommerce' ) . '</p>';
            $connect_url = wp_nonce_url( admin_url( 'admin-post.php?action=saturnshift_connect_start' ), 'saturnshift_connect' );
            echo '<a href="' . esc_url( $connect_url ) . '" class="button button-primary">' . esc_html__( 'Connect with SaturnShift', 'saturnshift-for-woocommerce' ) . '</a>';
        }
        echo '</div>';

        // Warn if connected but the store currency isn't supported (the gateway
        // will be hidden at checkout until the store uses a supported currency).
        if ( $connected ) {
            $supported = $this->supported_currencies();
            $store_currency = strtoupper( get_woocommerce_currency() );
            if ( ! in_array( $store_currency, $supported, true ) ) {
                echo '<div class="notice notice-warning inline"><p>'
                    . esc_html( sprintf(
                        /* translators: 1: store currency, 2: supported currencies */
                        __( 'Your store currency is %1$s, but SaturnShift currently supports %2$s. SaturnShift will not appear at checkout until your store uses a supported currency.', 'saturnshift-for-woocommerce' ),
                        $store_currency,
                        implode( ', ', $supported )
                    ) )
                    . '</p></div>';
            }
        }

        echo '<table class="form-table">';
        $this->generate_settings_html();
        echo '</table>';
    }

    /** Supported store currencies from the merchant config (defaults to USD). */
    private function supported_currencies() {
        $config = get_option( self::CONFIG_OPTION );
        if ( is_array( $config ) && ! empty( $config['supported_currencies'] ) && is_array( $config['supported_currencies'] ) ) {
            return array_map( 'strtoupper', $config['supported_currencies'] );
        }
        return array( 'USD' );
    }

    /** Available only when enabled, connected, and the store currency is supported. */
    public function is_available() {
        if ( 'yes' !== $this->enabled || ! $this->is_connected() ) {
            return false;
        }
        // SaturnShift settles USD-denominated stablecoin; hide for other currencies.
        return in_array( strtoupper( get_woocommerce_currency() ), $this->supported_currencies(), true );
    }

    /** Open a hosted SaturnShift checkout for this order and redirect to it. */
    public function process_payment( $order_id ) {
        $order = wc_get_order( $order_id );

        if ( ! $this->is_connected() ) {
            wc_add_notice( __( 'This store is not connected to SaturnShift.', 'saturnshift-for-woocommerce' ), 'error' );
            return array( 'result' => 'failure' );
        }

        $supported = $this->supported_currencies();
        if ( ! in_array( strtoupper( $order->get_currency() ), $supported, true ) ) {
            wc_add_notice(
                sprintf(
                    /* translators: 1: store currency, 2: supported currencies */
                    __( 'SaturnShift does not support %1$s payments yet (supported: %2$s). Please choose another payment method.', 'saturnshift-for-woocommerce' ),
                    esc_html( $order->get_currency() ),
                    esc_html( implode( ', ', $supported ) )
                ),
                'error'
            );
            return array( 'result' => 'failure' );
        }

        $config    = get_option( self::CONFIG_OPTION );
        $methods   = ( is_array( $config ) && isset( $config['payment_methods'] ) ) ? $config['payment_methods'] : array();
        $surcharge = ( is_array( $config ) && isset( $config['surcharging']['processing_fee_enabled'] ) )
            ? (bool) $config['surcharging']['processing_fee_enabled']
            : null;

        $args = array(
            'amount'             => wc_format_decimal( $order->get_total(), 2 ),
            'currency'           => $order->get_currency(),
            'external_reference' => (string) $order->get_id(),
            'redirect_url'       => $this->get_return_url( $order ),
            'cancel_url'         => $order->get_cancel_order_url_raw(),
            'customer_email'     => $order->get_billing_email(),
            'description'        => sprintf(
                /* translators: %s: order number */
                __( 'Order %s', 'saturnshift-for-woocommerce' ),
                $order->get_order_number()
            ),
            'title'              => get_bloginfo( 'name' ),
            'idempotency_key'    => 'wc_' . $order->get_id() . '_' . $order->get_order_key(),
        );

        if ( isset( $methods['card'] ) ) { $args['allow_card'] = (bool) $methods['card']; }
        if ( isset( $methods['ach'] ) )  { $args['allow_ach']  = (bool) $methods['ach']; }
        if ( isset( $methods['usdc'] ) || isset( $methods['usdt'] ) ) {
            $args['allow_crypto'] = ! empty( $methods['usdc'] ) || ! empty( $methods['usdt'] );
        }
        if ( null !== $surcharge ) {
            $args['processing_fee_enabled'] = $surcharge;
        }

        $result = $this->get_client()->create_checkout( $args );

        if ( is_wp_error( $result ) ) {
            SaturnShift_Logger::error( 'create_checkout failed: ' . $result->get_error_message() );
            wc_add_notice( __( 'We could not start your payment. Please try again or choose another method.', 'saturnshift-for-woocommerce' ), 'error' );
            return array( 'result' => 'failure' );
        }
        if ( empty( $result['checkout_url'] ) ) {
            wc_add_notice( __( 'Payment could not be initialised.', 'saturnshift-for-woocommerce' ), 'error' );
            return array( 'result' => 'failure' );
        }

        if ( ! empty( $result['id'] ) ) {
            $order->update_meta_data( '_saturnshift_checkout_id', $result['id'] );
        }
        $order->update_meta_data( '_saturnshift_checkout_url', $result['checkout_url'] );
        $order->update_status( 'pending', __( 'Awaiting payment on SaturnShift.', 'saturnshift-for-woocommerce' ) );
        $order->save();

        if ( function_exists( 'WC' ) && WC()->cart ) {
            WC()->cart->empty_cart();
        }

        return array(
            'result'   => 'success',
            'redirect' => $result['checkout_url'],
        );
    }

    /**
     * Refund via SaturnShift (WooCommerce Refund button → POST /v1/refund).
     * Returns true if the refund was accepted (it settles asynchronously; the
     * payment.refunded webhook reconciles the final state), or WP_Error so
     * WooCommerce shows the reason and does not record a refund.
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'saturnshift_refund', __( 'Order not found.', 'saturnshift-for-woocommerce' ) );
        }
        if ( ! $this->is_connected() ) {
            return new WP_Error( 'saturnshift_refund', __( 'This store is not connected to SaturnShift.', 'saturnshift-for-woocommerce' ) );
        }

        $result = $this->get_client()->refund( $order->get_id(), $amount, (string) $reason );
        if ( is_wp_error( $result ) ) {
            SaturnShift_Logger::error( 'refund failed: ' . $result->get_error_message() );
            return new WP_Error( 'saturnshift_refund', sprintf(
                /* translators: %s: error message from SaturnShift */
                __( 'SaturnShift refund failed: %s', 'saturnshift-for-woocommerce' ),
                $result->get_error_message()
            ) );
        }

        $order->add_order_note( sprintf(
            /* translators: %s: refund amount */
            __( 'Refund of %s requested via SaturnShift. Processing.', 'saturnshift-for-woocommerce' ),
            wc_price( null !== $amount ? $amount : $order->get_total(), array( 'currency' => $order->get_currency() ) )
        ) );

        return true;
    }
}
