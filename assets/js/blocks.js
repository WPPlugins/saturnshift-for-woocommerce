/**
 * SaturnShift — WooCommerce Blocks checkout integration.
 *
 * Registers the gateway as a payment method in the block-based checkout. It's a
 * redirect gateway with no on-page fields, so it just renders its title +
 * description; the actual payment is created server-side (process_payment) and
 * the customer is redirected to the hosted SaturnShift checkout.
 *
 * Plain ES5 using the globals WooCommerce/WordPress expose — no build step.
 */
( function ( wc, wp ) {
	if ( ! wc || ! wc.wcBlocksRegistry || ! wc.wcSettings ) {
		return;
	}

	var settings = wc.wcSettings.getSetting( 'saturnshift_data', {} );
	var title = settings.title || 'SaturnShift';
	var decode = ( wp && wp.htmlEntities && wp.htmlEntities.decodeEntities )
		? wp.htmlEntities.decodeEntities
		: function ( s ) { return s; };

	var Description = function () {
		return decode( settings.description || '' );
	};

	wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'saturnshift',
		label: decode( title ),
		ariaLabel: decode( title ),
		content: wp.element.createElement( Description, null ),
		edit: wp.element.createElement( Description, null ),
		canMakePayment: function () { return true; },
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
}( window.wc, window.wp ) );
