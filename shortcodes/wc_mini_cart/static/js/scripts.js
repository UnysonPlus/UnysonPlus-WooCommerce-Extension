/**
 * Mini Cart interactions.
 *  - Dropdown (data-panel-style="dropdown" or unset): click toggles a contained
 *    flyout; hover handled by CSS; click-outside closes.
 *  - Drawer  (data-panel-style="drawer"): a right slide-out side-cart. The
 *    .upwc-minicart__drawer clipper is PORTALED to <body> so it's viewport-fixed
 *    (escapes any transformed/backdrop-filtered header ancestor) and its
 *    overflow:hidden contains the off-screen slide (no page overflow). Opens on
 *    click; closes on overlay click, the X button, Esc, or (backdrop off)
 *    click-outside. data-backdrop="yes" dims the page + locks body scroll.
 */
( function () {
	/* Keep a dropdown panel inside the screen. It hangs from the icon's right
	   edge (right: 0), so with the icon away from the right of a phone header it
	   ran off the left side (or the right, for a theme that anchors it left).
	   Measure it with no offset, then slide it back by the overflow plus a 12px
	   gutter. Runs as it opens (click) or is hovered, and on resize while open. */
	var GUTTER = 12;
	function fitPanel( cart ) {
		var panel = cart.querySelector( ':scope > .upwc-minicart__panel' );
		if ( ! panel ) { return; }
		panel.style.right = '';
		panel.style.left  = '';
		var r  = panel.getBoundingClientRect();
		var vw = document.documentElement.clientWidth || window.innerWidth;
		var shift = 0;
		if ( r.left < GUTTER ) {
			shift = GUTTER - r.left;                 // move right
		} else if ( r.right > vw - GUTTER ) {
			shift = ( vw - GUTTER ) - r.right;       // move left (negative)
		}
		if ( shift ) {
			var cs = window.getComputedStyle( panel );
			if ( cs.right !== 'auto' ) {
				panel.style.right = ( ( parseFloat( cs.right ) || 0 ) - shift ) + 'px';
			} else {
				panel.style.left = ( ( parseFloat( cs.left ) || 0 ) + shift ) + 'px';
			}
		}
	}
	function fitOpen() {
		var open = document.querySelectorAll( '.upwc-minicart.is-open:not([data-panel-style="drawer"])' );
		for ( var k = 0; k < open.length; k++ ) { fitPanel( open[ k ] ); }
	}

	function initDropdowns( scope ) {
		var hovers = ( scope || document ).querySelectorAll( '.upwc-minicart[data-trigger="hover"]:not([data-panel-style="drawer"])' );
		for ( var h = 0; h < hovers.length; h++ ) {
			( function ( cart ) {
				if ( cart.__upwcHoverReady ) { return; }
				cart.__upwcHoverReady = true;
				cart.addEventListener( 'mouseenter', function () { fitPanel( cart ); } );
				cart.addEventListener( 'focusin', function () { fitPanel( cart ); } );
			} )( hovers[ h ] );
		}

		var carts = ( scope || document ).querySelectorAll( '.upwc-minicart[data-trigger="click"]:not([data-panel-style="drawer"])' );
		for ( var i = 0; i < carts.length; i++ ) {
			( function ( cart ) {
				var toggle = cart.querySelector( '.upwc-minicart__toggle' );
				if ( ! toggle || cart.__upwcDropdownReady ) { return; }
				cart.__upwcDropdownReady = true;
				toggle.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					var open = cart.classList.toggle( 'is-open' );
					if ( open ) { fitPanel( cart ); }
					toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				} );
			} )( carts[ i ] );
		}
	}

	function closeDropdownsOutside() {
		document.addEventListener( 'click', function ( e ) {
			var open = document.querySelectorAll( '.upwc-minicart.is-open:not([data-panel-style="drawer"])' );
			for ( var j = 0; j < open.length; j++ ) {
				if ( ! open[ j ].contains( e.target ) ) {
					open[ j ].classList.remove( 'is-open' );
					var t = open[ j ].querySelector( '.upwc-minicart__toggle' );
					if ( t ) { t.setAttribute( 'aria-expanded', 'false' ); }
				}
			}
		} );
	}

	function initDrawers( scope ) {
		var carts = ( scope || document ).querySelectorAll( '.upwc-minicart[data-panel-style="drawer"]' );
		for ( var i = 0; i < carts.length; i++ ) {
			( function ( cart ) {
				var toggle = cart.querySelector( '.upwc-minicart__toggle' );
				var drawer = cart.querySelector( '.upwc-minicart__drawer' );
				if ( ! toggle || ! drawer || cart.__upwcDrawerReady ) { return; }
				cart.__upwcDrawerReady = true;

				// Portal the drawer to <body> so it's positioned against the viewport,
				// not a transformed/backdrop-filtered header ancestor.
				if ( drawer.parentNode !== document.body ) {
					document.body.appendChild( drawer );
				}
				var backdrop = drawer.getAttribute( 'data-backdrop' ) !== 'no';
				var overlay  = drawer.querySelector( '.upwc-minicart__overlay' );
				var panel    = drawer.querySelector( '.upwc-minicart__panel' );
				var closeBtn = drawer.querySelector( '.upwc-minicart__close' );

				function open() {
					drawer.classList.add( 'is-open' );
					toggle.setAttribute( 'aria-expanded', 'true' );
					if ( backdrop ) { document.body.classList.add( 'upwc-drawer-open' ); }
				}
				function close() {
					drawer.classList.remove( 'is-open' );
					toggle.setAttribute( 'aria-expanded', 'false' );
					document.body.classList.remove( 'upwc-drawer-open' );
				}

				toggle.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					drawer.classList.contains( 'is-open' ) ? close() : open();
				} );
				if ( overlay ) { overlay.addEventListener( 'click', close ); }
				if ( closeBtn ) { closeBtn.addEventListener( 'click', close ); }
				document.addEventListener( 'keydown', function ( e ) {
					if ( ( e.key === 'Escape' || e.keyCode === 27 ) && drawer.classList.contains( 'is-open' ) ) { close(); }
				} );

				// Backdrop OFF: page stays interactive → close on click outside the
				// panel (and not the toggle). Backdrop ON: the overlay handles it.
				if ( ! backdrop ) {
					document.addEventListener( 'click', function ( e ) {
						if ( ! drawer.classList.contains( 'is-open' ) ) { return; }
						if ( panel && panel.contains( e.target ) ) { return; }
						if ( toggle.contains( e.target ) ) { return; }
						close();
					} );
				}
			} )( carts[ i ] );
		}
	}

	function bind( scope ) {
		initDropdowns( scope );
		initDrawers( scope );
	}

	function init() {
		bind();
		closeDropdownsOutside();
		window.addEventListener( 'resize', fitOpen );
	}

	if ( document.readyState !== 'loading' ) {
		init();
	} else {
		document.addEventListener( 'DOMContentLoaded', init );
	}

	/* Re-init hook for surfaces that insert this element's markup after page load (the
	   block editor's preview, the Elementor editor's re-renders): they call every
	   window.fwShortcodeInit entry with the document or element holding the new markup.
	   The per-element binding skips what it has already wired, so repeated calls are safe;
	   the document-wide listeners are added once, on load. */
	window.fwShortcodeInit = window.fwShortcodeInit || [];
	window.fwShortcodeInit.push( bind );
} )();
