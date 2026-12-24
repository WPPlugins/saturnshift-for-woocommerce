/**
 * Order-received / My Account poll for the SaturnShift on-chain payment block.
 *
 * A crypto payment's webhook lands a moment after the redirect, so we briefly
 * poll the plugin's REST endpoint and inject the Payment block in place once the
 * on-chain details arrive. Configuration (REST url, order id, order key, i18n)
 * is provided by PHP via window.SaturnShiftOrderStatus.
 */
( function () {
    var el = document.getElementById( 'saturnshift-onchain' );
    if ( ! el ) {
        return;
    }
    // The config rides on the element (works on block themes, where the inline
    // window.SaturnShiftOrderStatus copy can be dropped); the global is the fallback.
    var cfg = null;
    try {
        cfg = JSON.parse( el.getAttribute( 'data-saturnshift-config' ) || 'null' );
    } catch ( e ) {
        cfg = null;
    }
    cfg = cfg || window.SaturnShiftOrderStatus;
    if ( ! cfg || ! cfg.rest ) {
        return;
    }

    /*
     * How long to keep looking. 60s was too short: a Direct Settlement payment
     * confirms on chain and the "paid" webhook is delivered on the next minute
     * tick, so it can land after a minute. The notice promises "no need to
     * refresh", so the poll has to outlast that. 3s for the first minute, then
     * every 10s, up to ~5 minutes in total.
     */
    var started = Date.now();
    var LIMIT_MS = 5 * 60 * 1000;
    function nextDelay() {
        return ( Date.now() - started ) < 60 * 1000 ? 3000 : 10000;
    }

    function esc( s ) {
        var d = document.createElement( 'div' );
        d.textContent = ( s == null ? '' : String( s ) );
        return d.innerHTML;
    }

    function short( h ) {
        return ( h && h.length > 16 ) ? ( h.slice( 0, 8 ) + '…' + h.slice( -6 ) ) : ( h || '' );
    }

    function render( d ) {
        var link = d.url
            ? '<a href="' + esc( d.url ) + '" target="_blank" rel="noopener noreferrer">' + esc( short( d.hash ) ) + '</a>'
            : '<span class="saturnshift-break">' + esc( short( d.hash ) ) + '</span>';
        var net = d.network_label || d.network;
        var pw = [ d.asset || '', net ? ( 'on ' + net ) : '' ].filter( Boolean ).join( ' ' );
        el.innerHTML =
            '<h2 class="woocommerce-column__title">' + esc( cfg.i18n.payment ) + '</h2>' +
            '<table class="woocommerce-table woocommerce-table--order-details shop_table order_details"><tbody>' +
            ( pw ? '<tr><th>' + esc( cfg.i18n.paid_with ) + '</th><td>' + esc( pw ) + '</td></tr>' : '' ) +
            '<tr><th>' + esc( cfg.i18n.transaction ) + '</th><td>' + link + '</td></tr>' +
            '</tbody></table>';
    }

    // Out of time: say so, instead of a spinner that never resolves or a block that silently vanishes.
    function giveUp() {
        var msg = ( cfg.i18n && cfg.i18n.still_confirming ) || 'Your payment is still being confirmed. Refresh this page in a minute to see the transaction details.';
        el.innerHTML = '<div class="saturnshift-onchain-notice"><span>' + esc( msg ) + '</span></div>';
    }

    function poll() {
        if ( Date.now() - started >= LIMIT_MS ) {
            giveUp();
            return;
        }
        fetch( cfg.rest + '?order=' + encodeURIComponent( cfg.order ) + '&key=' + encodeURIComponent( cfg.key ), { headers: { 'Accept': 'application/json' } } )
            .then( function ( r ) { return r.ok ? r.json() : null; } )
            .then( function ( d ) {
                if ( d && d.ready ) { render( d ); return; }
                if ( d && d.final ) { el.innerHTML = ''; return; } // card/ACH: no hash coming
                setTimeout( poll, nextDelay() );
            } )
            .catch( function () { setTimeout( poll, nextDelay() ); } );
    }

    setTimeout( poll, 2000 );
} )();
