<?php
/**
 * Plugin Name: SaturnShift - Accept Cards, ACH, USDC & USDT for WooCommerce
 * Plugin URI:  https://www.saturnshift.io/woocommerce
 * Description: Accept cards, ACH, USDC and USDT through SaturnShift. A thin connector: checkout, refunds, reporting, settlements and payment links all live in SaturnShift. Connect your store, and nothing is configured twice.
 * Version:     1.0.4
 * Author:      SaturnShift
 * Author URI:  https://www.saturnshift.io
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: saturnshift-for-woocommerce
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 9.3
 *
 * The connector never re-implements checkout. At "Place Order" it opens a hosted
 * SaturnShift checkout (the same one used everywhere else) and redirects the
 * customer there. SaturnShift then POSTs signed webhooks back, which move the
 * WooCommerce order between Pending / Paid / Failed / Expired / Refunded.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // No direct access.
}

define( 'SATURNSHIFT_WC_VERSION', '1.0.4' );
define( 'SATURNSHIFT_WC_FILE', __FILE__ );
define( 'SATURNSHIFT_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'SATURNSHIFT_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'SATURNSHIFT_WC_GATEWAY_ID', 'saturnshift' );

// Default API host (server-to-server). Override per-site with the
// SATURNSHIFT_API_BASE constant or the `saturnshift_api_base` filter.
if ( ! defined( 'SATURNSHIFT_API_BASE_DEFAULT' ) ) {
    define( 'SATURNSHIFT_API_BASE_DEFAULT', 'https://api.saturnshift.io' );
}

// Default app host (where the "Connect with SaturnShift" consent screen lives).
// Override with SATURNSHIFT_APP_BASE or the `saturnshift_app_base` filter.
if ( ! defined( 'SATURNSHIFT_APP_BASE_DEFAULT' ) ) {
    define( 'SATURNSHIFT_APP_BASE_DEFAULT', 'https://app.saturnshift.io' );
}

// The public OAuth app id for this connector (PKCE, no secret).
if ( ! defined( 'SATURNSHIFT_APP_CLIENT_ID' ) ) {
    define( 'SATURNSHIFT_APP_CLIENT_ID', 'woocommerce-connector' );
}

/**
 * Declare High-Performance Order Storage (HPOS) compatibility.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            SATURNSHIFT_WC_FILE,
            true
        );
    }
} );

/**
 * Bootstrap once all plugins are loaded, so WooCommerce classes exist.
 */
add_action( 'plugins_loaded', function () {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>'
                . esc_html__( 'SaturnShift for WooCommerce requires WooCommerce to be installed and active.', 'saturnshift-for-woocommerce' )
                . '</p></div>';
        } );
        return;
    }

    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-logger.php';
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-client.php';
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-connect.php';
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-gateway.php';
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-webhook.php';
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-order-display.php';

    // Register the gateway with WooCommerce.
    add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
        $gateways[] = 'SaturnShift_Gateway';
        return $gateways;
    } );

    // Register the webhook receiver route.
    add_action( 'rest_api_init', array( 'SaturnShift_Webhook', 'register_route' ) );

    // Register the order-status route used by the thank-you page poll.
    add_action( 'rest_api_init', array( 'SaturnShift_Order_Display', 'register_rest' ) );

    // Register the "Connect with SaturnShift" handshake actions.
    SaturnShift_Connect::register();

    // Customer-facing on-chain payment details (order page + emails).
    SaturnShift_Order_Display::register();
}, 11 );

/**
 * WooCommerce Blocks (block-based cart/checkout) support, so the gateway also
 * appears in the modern block checkout, not just the classic shortcode one.
 */
add_action( 'woocommerce_blocks_loaded', function () {
    if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
        return;
    }
    require_once SATURNSHIFT_WC_PATH . 'includes/class-saturnshift-blocks.php';
    add_action( 'woocommerce_blocks_payment_method_type_registration', function ( $registry ) {
        $registry->register( new SaturnShift_Blocks_Support() );
    } );
} );

/**
 * Settings link on the Plugins screen.
 */
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
    $url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . SATURNSHIFT_WC_GATEWAY_ID );
    array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'saturnshift-for-woocommerce' ) . '</a>' );
    return $links;
} );

/**
 * Best-effort block-explorer URL for a tx hash on a given network. Mainnet
 * defaults; override via the `saturnshift_explorer_url` filter (e.g. testnets).
 * Returns '' when the network is unknown.
 */
function saturnshift_get_explorer_url( $network, $hash ) {
    $map = array(
        'BASE'     => 'https://basescan.org/tx/',
        'ETH'      => 'https://etherscan.io/tx/',
        'ETHEREUM' => 'https://etherscan.io/tx/',
        'ARB'      => 'https://arbiscan.io/tx/',
        'ARBITRUM' => 'https://arbiscan.io/tx/',
        'POLYGON'  => 'https://polygonscan.com/tx/',
        'POLY'     => 'https://polygonscan.com/tx/',
        'MATIC'    => 'https://polygonscan.com/tx/',
        'OPTIMISM' => 'https://optimistic.etherscan.io/tx/',
        'OP'       => 'https://optimistic.etherscan.io/tx/',
    );
    $key  = strtoupper( (string) $network );
    $base = isset( $map[ $key ] ) ? $map[ $key ] : '';
    $url  = ( $base && $hash ) ? $base . $hash : '';
    return apply_filters( 'saturnshift_explorer_url', $url, $network, $hash );
}

/**
 * Explorer URL for an order's on-chain payment. Prefers the link SaturnShift
 * sent with the payment webhook (`explorer_url`), because SaturnShift knows
 * whether the payment was on a testnet and the plugin does not; falls back to
 * the mainnet map above for payments recorded before that field existed.
 */
function saturnshift_order_explorer_url( $order, $network, $hash ) {
    $stored = $order ? (string) $order->get_meta( '_saturnshift_explorer_url' ) : '';
    if ( '' !== $stored && 0 === strpos( $stored, 'https://' ) ) {
        return $stored;
    }
    return saturnshift_get_explorer_url( $network, $hash );
}

/**
 * Customer-facing network name for a SaturnShift network code (POLY -> Polygon).
 * Unknown codes are returned as given.
 */
function saturnshift_network_label( $network ) {
    $labels = array(
        'BASE'     => 'Base',
        'ETH'      => 'Ethereum',
        'ETHEREUM' => 'Ethereum',
        'ARB'      => 'Arbitrum',
        'ARBITRUM' => 'Arbitrum',
        'POLY'     => 'Polygon',
        'POLYGON'  => 'Polygon',
        'MATIC'    => 'Polygon',
        'OP'       => 'Optimism',
        'OPTIMISM' => 'Optimism',
        'AVAX'     => 'Avalanche',
    );
    $key = strtoupper( (string) $network );
    return isset( $labels[ $key ] ) ? $labels[ $key ] : (string) $network;
}

/**
 * Resolve the API base URL (constant > filter > default), no trailing slash.
 */
function saturnshift_api_base() {
    $base = defined( 'SATURNSHIFT_API_BASE' ) ? SATURNSHIFT_API_BASE : SATURNSHIFT_API_BASE_DEFAULT;
    $base = apply_filters( 'saturnshift_api_base', $base );
    return untrailingslashit( $base );
}

/**
 * Resolve the app base URL where the consent screen lives (constant > filter >
 * default), no trailing slash.
 */
function saturnshift_app_base() {
    $base = defined( 'SATURNSHIFT_APP_BASE' ) ? SATURNSHIFT_APP_BASE : SATURNSHIFT_APP_BASE_DEFAULT;
    $base = apply_filters( 'saturnshift_app_base', $base );
    return untrailingslashit( $base );
}
