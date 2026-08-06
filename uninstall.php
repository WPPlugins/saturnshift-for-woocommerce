<?php
/**
 * Runs when the plugin is deleted (not merely deactivated). Removes the
 * connector's stored options. Order data and order meta are left intact.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'woocommerce_saturnshift_settings' );
delete_option( 'saturnshift_merchant_config' );
delete_option( 'saturnshift_webhook_secret' );
delete_option( 'saturnshift_refresh_token' );
delete_transient( 'saturnshift_access_token' );
delete_transient( 'saturnshift_oauth_pkce' );
delete_transient( 'saturnshift_connect_notice' );
