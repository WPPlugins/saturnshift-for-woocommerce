<?php
/**
 * Customer-facing payment details for SaturnShift crypto orders.
 *
 * The plugin stores the on-chain tx hash / network / asset on the order (see the
 * webhook handler). This surfaces it to the CUSTOMER on the order-received page,
 * the "My Account" order view, and the WooCommerce order emails — WooCommerce's
 * own templates don't know about crypto, so we render a small "Payment" block.
 *
 * Only shown for orders paid via the SaturnShift gateway that carry a tx hash
 * (i.e. crypto payments; card/ACH have no on-chain hash).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Order_Display {

    const ASSET_HANDLE = 'saturnshift-order-status';

    public static function register() {
        // Register + conditionally enqueue the front-end assets.
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
        // Order-received (thank-you) page + My Account → order details.
        add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'on_order_details' ) );
        // Customer + admin order emails.
        add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'on_email' ), 10, 4 );
    }

    /**
     * Register the on-chain block's stylesheet and poll script, and enqueue the
     * stylesheet on the order-received and My Account order pages (where the
     * Payment block renders). The poll script is enqueued on demand, with its
     * per-order config, from print_auto_refresh().
     */
    public static function register_assets() {
        self::register_handles();

        $is_order_page = ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
            || ( function_exists( 'is_view_order_page' ) && is_view_order_page() );
        if ( $is_order_page ) {
            wp_enqueue_style( self::ASSET_HANDLE );
        }
    }

    /**
     * Register the stylesheet and poll script once. Called from wp_enqueue_scripts AND from
     * print_auto_refresh(): a block theme renders the page content BEFORE wp_enqueue_scripts
     * runs, so on those themes the handles did not exist yet when the order block asked for
     * them, and the poll never started (the spinner turned forever).
     */
    private static function register_handles() {
        if ( wp_script_is( self::ASSET_HANDLE, 'registered' ) ) {
            return;
        }
        wp_register_style(
            self::ASSET_HANDLE,
            SATURNSHIFT_WC_URL . 'assets/css/order-status.css',
            array(),
            SATURNSHIFT_WC_VERSION
        );
        wp_register_script(
            self::ASSET_HANDLE,
            SATURNSHIFT_WC_URL . 'assets/js/order-status.js',
            array(),
            SATURNSHIFT_WC_VERSION,
            true
        );
    }

    /** Extract the display data, or null if this order has no on-chain hash. */
    private static function data( $order ) {
        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return null;
        }
        if ( $order->get_payment_method() !== SATURNSHIFT_WC_GATEWAY_ID ) {
            return null;
        }
        $hash = $order->get_meta( '_saturnshift_tx_hash' );
        if ( ! $hash ) {
            return null;
        }
        $network = $order->get_meta( '_saturnshift_network' );
        return array(
            'hash'    => $hash,
            'network' => $network,
            'asset'   => $order->get_meta( '_saturnshift_asset' ),
            'url'     => saturnshift_order_explorer_url( $order, $network, $hash ),
        );
    }

    private static function paid_with_label( $d ) {
        $parts = array();
        if ( ! empty( $d['asset'] ) ) {
            $parts[] = $d['asset'];
        }
        if ( ! empty( $d['network'] ) ) {
            /* translators: %s: network name, e.g. Polygon */
            $parts[] = sprintf( __( 'on %s', 'saturnshift-for-woocommerce' ), saturnshift_network_label( $d['network'] ) );
        }
        return implode( ' ', $parts );
    }

    private static function short_hash( $hash ) {
        return strlen( $hash ) > 16 ? substr( $hash, 0, 8 ) . '…' . substr( $hash, -6 ) : $hash;
    }

    /** Thank-you page + My Account order view. */
    public static function on_order_details( $order ) {
        if ( ! $order || ! is_a( $order, 'WC_Order' ) || $order->get_payment_method() !== SATURNSHIFT_WC_GATEWAY_ID ) {
            return;
        }

        $d = self::data( $order );
        if ( ! $d ) {
            // No on-chain hash yet. On the thank-you page, a crypto payment's
            // webhook lands a moment after the redirect, so briefly auto-refresh
            // until the Payment block appears. Only while the order is still
            // pending, and bounded, so card/ACH (which never get a hash) don't
            // loop forever.
            if ( function_exists( 'is_order_received_page' ) && is_order_received_page() && ! $order->is_paid() ) {
                self::print_auto_refresh( $order );
            }
            return;
        }

        $label = self::paid_with_label( $d );
        $short = self::short_hash( $d['hash'] );

        echo '<h2 class="woocommerce-column__title">' . esc_html__( 'Payment', 'saturnshift-for-woocommerce' ) . '</h2>';
        echo '<table class="woocommerce-table woocommerce-table--order-details shop_table order_details"><tbody>';
        if ( '' !== $label ) {
            echo '<tr><th>' . esc_html__( 'Paid with', 'saturnshift-for-woocommerce' ) . '</th><td>' . esc_html( $label ) . '</td></tr>';
        }
        echo '<tr><th>' . esc_html__( 'Transaction', 'saturnshift-for-woocommerce' ) . '</th><td>';
        if ( $d['url'] ) {
            echo '<a href="' . esc_url( $d['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $short ) . '</a>';
        } else {
            echo '<span class="saturnshift-break">' . esc_html( $short ) . '</span>';
        }
        echo '</td></tr>';
        echo '</tbody></table>';
    }

    /**
     * Show a "please wait" notice and silently poll for the on-chain details,
     * injecting the Payment block in place once they arrive — no page reloads.
     * The poll stops when the details are ready, or when the order is paid by a
     * rail with no hash (card/ACH), and is bounded overall (~5 minutes, after
     * which it tells the customer to refresh rather than spinning forever).
     */
    private static function print_auto_refresh( $order ) {
        $config = array(
            'rest'  => esc_url_raw( rest_url( 'saturnshift/v1/order-status' ) ),
            'order' => (int) $order->get_id(),
            'key'   => $order->get_order_key(),
            'i18n'  => array(
                'payment'     => __( 'Payment', 'saturnshift-for-woocommerce' ),
                'paid_with'   => __( 'Paid with', 'saturnshift-for-woocommerce' ),
                'transaction' => __( 'Transaction', 'saturnshift-for-woocommerce' ),
                'still_confirming' => __( 'Your payment is still being confirmed. Refresh this page in a minute to see the transaction details.', 'saturnshift-for-woocommerce' ),
            ),
        );

        // Register here too: on a block theme this runs before wp_enqueue_scripts, when
        // the handles do not exist yet. The order's config travels on the element itself
        // (data-saturnshift-config), so it reaches the script however the theme orders
        // rendering; the inline copy is kept for themes that already worked.
        self::register_handles();
        wp_enqueue_style( self::ASSET_HANDLE );
        wp_enqueue_script( self::ASSET_HANDLE );
        wp_add_inline_script(
            self::ASSET_HANDLE,
            'window.SaturnShiftOrderStatus = ' . wp_json_encode( $config ) . ';',
            'before'
        );

        printf(
            '<div id="saturnshift-onchain" data-saturnshift-config="%s"><div class="saturnshift-onchain-notice"><span class="saturnshift-spinner" aria-hidden="true"></span><span>%s</span></div></div>',
            esc_attr( wp_json_encode( $config ) ),
            esc_html__( 'Please wait. We\'re confirming your payment and retrieving your transaction details. They will appear here automatically; no need to refresh.', 'saturnshift-for-woocommerce' )
        );
    }

    /**
     * REST: GET /saturnshift/v1/order-status?order=&key= — returns the on-chain
     * details for an order, validated by its order key (the same token that
     * gates the order-received page), so no login is required. Used by the
     * thank-you page poll above.
     */
    public static function register_rest() {
        register_rest_route( 'saturnshift/v1', '/order-status', array(
            'methods'             => 'GET',
            'callback'            => array( __CLASS__, 'rest_order_status' ),
            'permission_callback' => '__return_true',
        ) );
    }

    public static function rest_order_status( $request ) {
        $order_id = absint( $request->get_param( 'order' ) );
        $key      = sanitize_text_field( (string) $request->get_param( 'key' ) );
        $order    = $order_id ? wc_get_order( $order_id ) : null;

        if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
            return new WP_REST_Response( array( 'ready' => false ), 404 );
        }
        if ( $order->get_payment_method() !== SATURNSHIFT_WC_GATEWAY_ID ) {
            return new WP_REST_Response( array( 'ready' => false, 'final' => true ), 200 );
        }

        $hash = $order->get_meta( '_saturnshift_tx_hash' );
        if ( ! $hash ) {
            // Not ready. Once the order is paid without a hash (card/ACH), tell the
            // client to stop polling — no on-chain hash is coming.
            return new WP_REST_Response( array( 'ready' => false, 'final' => (bool) $order->is_paid() ), 200 );
        }

        $network = $order->get_meta( '_saturnshift_network' );
        return new WP_REST_Response( array(
            'ready'         => true,
            'hash'          => $hash,
            'network'       => $network,
            'network_label' => saturnshift_network_label( $network ),
            'asset'         => $order->get_meta( '_saturnshift_asset' ),
            'url'           => saturnshift_order_explorer_url( $order, $network, $hash ),
        ), 200 );
    }

    /** Order emails (HTML + plain text). */
    public static function on_email( $order, $sent_to_admin, $plain_text, $email ) {
        $d = self::data( $order );
        if ( ! $d ) {
            return;
        }
        $label = self::paid_with_label( $d );

        if ( $plain_text ) {
            echo "\n" . esc_html__( 'Payment', 'saturnshift-for-woocommerce' ) . "\n";
            if ( '' !== $label ) {
                echo esc_html( $label ) . "\n";
            }
            echo esc_html__( 'Transaction:', 'saturnshift-for-woocommerce' ) . ' '
                . ( $d['url'] ? esc_url( $d['url'] ) : esc_html( $d['hash'] ) ) . "\n";
            return;
        }

        echo '<h2>' . esc_html__( 'Payment', 'saturnshift-for-woocommerce' ) . '</h2>';
        echo '<p>';
        if ( '' !== $label ) {
            echo esc_html( $label ) . '<br/>';
        }
        echo esc_html__( 'Transaction:', 'saturnshift-for-woocommerce' ) . ' ';
        if ( $d['url'] ) {
            echo '<a href="' . esc_url( $d['url'] ) . '" style="word-break:break-all;">' . esc_html( $d['hash'] ) . '</a>';
        } else {
            echo '<span style="word-break:break-all;">' . esc_html( $d['hash'] ) . '</span>';
        }
        echo '</p>';
    }
}
