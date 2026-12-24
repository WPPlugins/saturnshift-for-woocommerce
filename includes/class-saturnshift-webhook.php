<?php
/**
 * Inbound webhook receiver.
 *
 * SaturnShift POSTs signed events here as a payment moves through its lifecycle.
 * We verify the HMAC signature over the RAW body, dedupe on the event id, then
 * move the WooCommerce order to the matching state. Orders are matched by
 * `data.external_reference`, which the connector sets to the WooCommerce order id
 * at checkout.
 *
 * Signature header: `SaturnShift-Signature: t=<unix>,v1=<hex>`
 * where hex = HMAC-SHA256( "<t>.<raw body>", signing_secret ).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SaturnShift_Webhook {

    /**
     * Register the REST route: POST /wp-json/saturnshift/v1/webhook
     */
    public static function register_route() {
        register_rest_route( 'saturnshift/v1', '/webhook', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle' ),
            // Authentication is the HMAC signature, not a WP capability.
            'permission_callback' => '__return_true',
        ) );
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle( $request ) {
        $raw    = $request->get_body();
        $secret = get_option( SaturnShift_Gateway::WEBHOOK_SECRET_OPTION );

        if ( empty( $secret ) ) {
            SaturnShift_Logger::error( 'Webhook received but no signing secret is stored. Re-save the gateway settings to register.' );
            return new WP_REST_Response( array( 'error' => 'not_configured' ), 400 );
        }

        if ( ! self::verify_signature( $raw, $request->get_header( 'SaturnShift-Signature' ), $secret ) ) {
            SaturnShift_Logger::error( 'Webhook signature verification failed.' );
            return new WP_REST_Response( array( 'error' => 'bad_signature' ), 400 );
        }

        // Dedupe: deliveries can repeat.
        $event_id = $request->get_header( 'SaturnShift-Event-Id' );
        if ( $event_id ) {
            $dedupe_key = 'saturnshift_evt_' . md5( $event_id );
            if ( get_transient( $dedupe_key ) ) {
                return new WP_REST_Response( array( 'ok' => true, 'deduped' => true ), 200 );
            }
            set_transient( $dedupe_key, 1, DAY_IN_SECONDS );
        }

        $event = json_decode( $raw, true );
        if ( ! is_array( $event ) || empty( $event['type'] ) ) {
            return new WP_REST_Response( array( 'error' => 'bad_payload' ), 400 );
        }

        $data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
        $ref  = isset( $data['external_reference'] ) ? $data['external_reference'] : '';

        SaturnShift_Logger::log( 'Webhook ' . $event['type'] . ' for order ref ' . $ref );

        // webhook.test has no order; acknowledge so the "Send test" button passes.
        if ( 'webhook.test' === $event['type'] ) {
            return new WP_REST_Response( array( 'ok' => true ), 200 );
        }

        if ( '' === $ref ) {
            // Nothing to match (e.g. a payment created outside this store). Ack so
            // it isn't retried forever.
            return new WP_REST_Response( array( 'ok' => true, 'unmatched' => true ), 200 );
        }

        $order = wc_get_order( absint( $ref ) );
        if ( ! $order || $order->get_payment_method() !== SATURNSHIFT_WC_GATEWAY_ID ) {
            return new WP_REST_Response( array( 'ok' => true, 'unmatched' => true ), 200 );
        }

        self::apply_event( $order, $event['type'], $data );

        return new WP_REST_Response( array( 'ok' => true ), 200 );
    }

    /**
     * Constant-time verification of the signature header over the raw body.
     */
    private static function verify_signature( $raw, $header, $secret ) {
        if ( empty( $header ) ) {
            return false;
        }
        $t  = '';
        $v1 = '';
        foreach ( explode( ',', $header ) as $part ) {
            $kv = explode( '=', trim( $part ), 2 );
            if ( 2 !== count( $kv ) ) {
                continue;
            }
            if ( 't' === $kv[0] ) {
                $t = $kv[1];
            } elseif ( 'v1' === $kv[0] ) {
                $v1 = $kv[1];
            }
        }
        if ( '' === $t || '' === $v1 ) {
            return false;
        }
        $expected = hash_hmac( 'sha256', $t . '.' . $raw, $secret );
        return hash_equals( $expected, $v1 );
    }

    /**
     * Map an event type to a WooCommerce order transition.
     */
    private static function apply_event( $order, $type, $data ) {
        $ss_id = isset( $data['id'] ) ? $data['id'] : '';
        $note  = function ( $text ) use ( $ss_id ) {
            return $ss_id ? $text . ' (SaturnShift #' . $ss_id . ')' : $text;
        };

        switch ( $type ) {
            case 'payment.pending':
                if ( $order->has_status( array( 'pending', 'failed', 'cancelled' ) ) ) {
                    $order->update_status( 'pending', $note( __( 'Checkout opened; awaiting payment.', 'saturnshift-for-woocommerce' ) ) );
                }
                break;

            case 'payment.succeeded':
                // Customer paid; funds held in SaturnShift's custodial wallet.
                if ( ! $order->is_paid() ) {
                    // Align the order total to what the consumer actually paid
                    // (adds the surcharge as a fee line) BEFORE completing, so the
                    // order is marked Paid at the gross and is fully refundable.
                    self::maybe_add_surcharge_fee( $order, $data );
                    $order->add_order_note( $note( __( 'Payment received via SaturnShift.', 'saturnshift-for-woocommerce' ) ) );
                    $order->payment_complete( $ss_id );
                }
                self::record_payment_details( $order, $data );
                break;

            case 'payment.paid':
                // Funds settled to the merchant's external wallet. If we somehow
                // missed "succeeded", treat this as completion too.
                if ( ! $order->is_paid() ) {
                    self::maybe_add_surcharge_fee( $order, $data );
                    $order->payment_complete( $ss_id );
                }
                $order->add_order_note( $note( __( 'Funds settled to your wallet.', 'saturnshift-for-woocommerce' ) ) );
                self::record_payment_details( $order, $data );
                break;

            case 'payment.failed':
                if ( ! $order->is_paid() ) {
                    $order->update_status( 'failed', $note( __( 'Payment failed on SaturnShift.', 'saturnshift-for-woocommerce' ) ) );
                }
                break;

            case 'payment.expired':
                // A connector checkout can be paid by card, ACH OR crypto. The
                // crypto PaymentIntent always expires for a card/ACH order, so an
                // expiry is NOT a reliable "failed" signal — do NOT cancel the
                // order on it (that would wrongly cancel orders paid by card/ACH).
                // Just note it and leave the order Pending; WooCommerce's own
                // hold-stock setting cancels genuinely-abandoned orders.
                if ( ! $order->is_paid() ) {
                    $order->add_order_note( $note( __( 'A SaturnShift checkout window expired. If the customer paid by another method, the order will still be marked paid.', 'saturnshift-for-woocommerce' ) ) );
                }
                break;

            case 'payment.refunded':
                $status = isset( $data['status'] ) ? $data['status'] : 'refunded';
                if ( 'partially_refunded' === $status ) {
                    // Full refund records live in SaturnShift; reflect a note here.
                    $order->add_order_note( $note( __( 'Partially refunded in SaturnShift.', 'saturnshift-for-woocommerce' ) ) );
                } else {
                    if ( ! $order->has_status( 'refunded' ) ) {
                        $order->update_status( 'refunded', $note( __( 'Refunded in SaturnShift.', 'saturnshift-for-woocommerce' ) ) );
                    }
                }
                break;

            default:
                // Unknown/most-future event types: acknowledge silently.
                break;
        }
    }

    /**
     * Align the WooCommerce order total to what the consumer actually paid, by
     * adding the SaturnShift surcharge (processing + network fee) as an order fee
     * line. Runs ONCE, before payment_complete, so the order is marked Paid at the
     * gross and the FULL amount the consumer paid is refundable (matching the
     * SaturnShift dashboard). Computed as gross − current order total straight from
     * the webhook payload, so it's exact and a no-op when there's no surcharge.
     */
    private static function maybe_add_surcharge_fee( $order, $data ) {
        if ( $order->get_meta( '_saturnshift_surcharge_added' ) ) {
            return;
        }
        $amount = ( isset( $data['amount'] ) && is_array( $data['amount'] ) ) ? $data['amount'] : array();
        $gross  = isset( $amount['gross'] ) ? (float) $amount['gross'] : 0;
        if ( $gross <= 0 ) {
            return;
        }
        $surcharge = round( $gross - (float) $order->get_total(), 2 );
        if ( $surcharge < 0.01 ) {
            return; // no surcharge (fee off, or already aligned)
        }

        /*
          Name the line for what it is. With "pass fees to customer" off, the only
          surcharge is the blockchain network fee, and calling that a processing
          fee told customers the merchant charged them for processing when it had
          not. The surcharge is the network fee when it matches `amount.gas_fee`
          (to the cent); otherwise it also carries the processing fee.
        */
        $gas_fee  = isset( $amount['gas_fee'] ) ? round( (float) $amount['gas_fee'], 2 ) : null;
        $fee_name = ( null !== $gas_fee && abs( $surcharge - $gas_fee ) < 0.01 )
            ? __( 'Network fee', 'saturnshift-for-woocommerce' )
            : __( 'Processing and network fees', 'saturnshift-for-woocommerce' );

        $fee = new WC_Order_Item_Fee();
        $fee->set_name( $fee_name );
        $fee->set_total( (string) $surcharge );
        $fee->set_tax_status( 'none' );
        $order->add_item( $fee );
        $order->calculate_totals( false );
        $order->update_meta_data( '_saturnshift_surcharge_added', (string) $surcharge );
        $order->save();
    }

    /**
     * Capture SaturnShift payment details (transaction id, and for crypto the
     * on-chain tx hash / network / asset) onto the WooCommerce order as meta +
     * a note. WooCommerce's own emails don't include on-chain info, so this puts
     * the settlement reference where the merchant can see it. Idempotent: the
     * on-chain note is only written once.
     */
    private static function record_payment_details( $order, $data ) {
        $ss_id = isset( $data['id'] ) ? $data['id'] : '';
        if ( $ss_id && ! $order->get_meta( '_saturnshift_transaction_id' ) ) {
            $order->update_meta_data( '_saturnshift_transaction_id', $ss_id );
        }

        // Pick the most meaningful on-chain hash available (settlement > source >
        // bridge). Card/ACH payments have none, so we stop after saving the id.
        $hashes = isset( $data['tx_hashes'] ) && is_array( $data['tx_hashes'] ) ? $data['tx_hashes'] : array();
        $hash   = '';
        foreach ( array( 'settlement', 'source', 'bridge' ) as $k ) {
            if ( ! empty( $hashes[ $k ] ) ) {
                $hash = $hashes[ $k ];
                break;
            }
        }
        if ( ! $hash || $order->get_meta( '_saturnshift_tx_hash' ) ) {
            $order->save();
            return;
        }

        $networks = isset( $data['networks'] ) && is_array( $data['networks'] ) ? $data['networks'] : array();
        $network  = ! empty( $networks['settlement'] ) ? $networks['settlement'] : ( ! empty( $networks['payment'] ) ? $networks['payment'] : '' );
        $asset    = isset( $data['asset'] ) ? $data['asset'] : '';

        $order->update_meta_data( '_saturnshift_tx_hash', $hash );
        if ( $network ) { $order->update_meta_data( '_saturnshift_network', $network ); }
        if ( $asset ) { $order->update_meta_data( '_saturnshift_asset', $asset ); }
        // SaturnShift sends the explorer link for the environment the payment was on
        // (mainnet or testnet). Kept only if it is an https URL ending in this hash.
        $sent_url = isset( $data['explorer_url'] ) ? (string) $data['explorer_url'] : '';
        if ( '' !== $sent_url && 0 === strpos( $sent_url, 'https://' ) && false !== stripos( $sent_url, $hash ) ) {
            $order->update_meta_data( '_saturnshift_explorer_url', esc_url_raw( $sent_url ) );
        }

        $explorer = saturnshift_order_explorer_url( $order, $network, $hash );
        $note     = sprintf(
            /* translators: 1: asset (e.g. USDC), 2: network (e.g. Polygon), 3: tx hash */
            __( 'On-chain settlement: %1$s on %2$s. Tx: %3$s', 'saturnshift-for-woocommerce' ),
            $asset ? $asset : __( 'crypto', 'saturnshift-for-woocommerce' ),
            $network ? saturnshift_network_label( $network ) : __( 'network', 'saturnshift-for-woocommerce' ),
            $hash
        );
        if ( $explorer ) {
            $note .= ' ' . $explorer;
        }
        $order->add_order_note( $note );
        $order->save();
    }

    /** Block-explorer URL for a tx hash (delegates to the shared helper). */
    private static function explorer_url( $network, $hash ) {
        return saturnshift_get_explorer_url( $network, $hash );
    }
}
