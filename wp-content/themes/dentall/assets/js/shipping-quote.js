( function () {
	'use strict';

	const blocksCheckout = window.wc && window.wc.blocksCheckout;
	const i18n = window.wp && window.wp.i18n;
	const config = window.dentallShippingQuote || {};

	if ( ! blocksCheckout || ! i18n ) {
		return;
	}

	const { __ } = i18n;

	function cartNeedsQuote( args ) {
		const cart = args?.cart;
		const extensions = args?.extensions ?? cart?.extensions;
		const quote = extensions?.[ 'dentall/shipping-quote' ];

		// 服务端事实不依赖自动运费计算；实体购物车仍需人工报价。
		return quote && typeof quote.required === 'boolean'
			? quote.required
			: Boolean( cart && ( cart.cartNeedsShipping || cart.needsShipping ) );
	}

	blocksCheckout.registerCheckoutFilters( 'dentall/shipping-quote', {
		proceedToCheckoutButtonLabel: ( defaultValue, extensions, args ) => cartNeedsQuote( args )
			? __( 'Request Shipping Quote', 'dentall' ) : defaultValue,
		proceedToCheckoutButtonLink: ( defaultValue, extensions, args ) => cartNeedsQuote( args )
			? config.requestUrl : defaultValue,
		totalLabel: ( defaultValue, extensions, args ) => cartNeedsQuote( args )
			? __( 'Estimated total — shipping pending', 'dentall' ) : defaultValue,
	} );

	if ( config.offerNote && blocksCheckout.ExperimentalOrderMeta ) {
		const { createElement } = window.wp.element;
		const OfferNote = ( props ) => cartNeedsQuote( props )
			? createElement( 'p', { className: 'dentall-quote-offer-note' }, config.offerNote ) : null;
		window.wp.plugins.registerPlugin( 'dentall-shipping-offer', {
			scope: 'woocommerce-checkout',
			render: () => createElement( blocksCheckout.ExperimentalOrderMeta, null, createElement( OfferNote ) ),
		} );
	}
}() );
