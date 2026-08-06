/**
 * Order-received / My Account poll for the SaturnShift on-chain payment block.
 *
 * A crypto payment's webhook lands a moment after the redirect, so we briefly
 * poll the plugin's REST endpoint and inject the Payment block in place once the
 * on-chain details arrive. Configuration (REST url, order id, order key, i18n)
 * is provided by PHP via window.SaturnShiftOrderStatus.
 */
( function () {
    var cfg = window.SaturnShiftOrderStatus;
    var el = document.getElementById( 'saturnshift-onchain' );
    if ( ! el || ! cfg || ! cfg.rest ) {
        return;
    }

    var attempts = 0;
    var max = 20; // ~60s at 3s intervals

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
        var pw = [ d.asset || '', d.network ? ( 'on ' + d.network ) : '' ].filter( Boolean ).join( ' ' );
        el.innerHTML =
            '<h2 class="woocommerce-column__title">' + esc( cfg.i18n.payment ) + '</h2>' +
            '<table class="woocommerce-table woocommerce-table--order-details shop_table order_details"><tbody>' +
            ( pw ? '<tr><th>' + esc( cfg.i18n.paid_with ) + '</th><td>' + esc( pw ) + '</td></tr>' : '' ) +
            '<tr><th>' + esc( cfg.i18n.transaction ) + '</th><td>' + link + '</td></tr>' +
            '</tbody></table>';
    }

    function poll() {
        if ( attempts++ >= max ) {
            el.innerHTML = '';
            return;
        }
        fetch( cfg.rest + '?order=' + encodeURIComponent( cfg.order ) + '&key=' + encodeURIComponent( cfg.key ), { headers: { 'Accept': 'application/json' } } )
            .then( function ( r ) { return r.ok ? r.json() : null; } )
            .then( function ( d ) {
                if ( d && d.ready ) { render( d ); return; }
                if ( d && d.final ) { el.innerHTML = ''; return; } // card/ACH: no hash coming
                setTimeout( poll, 3000 );
            } )
            .catch( function () { setTimeout( poll, 3000 ); } );
    }

    setTimeout( poll, 2000 );
} )();
