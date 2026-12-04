/**
 * Placeholder fitter for the instant-search input.
 *
 * The input renders with the longest placeholder wording; this picks the longest of its variants
 * (placeholder, data-ph-1, data-ph-2) that actually fits the input's own content box, and if even
 * the shortest would clip it tightens letter-spacing a step at a time. Font size is never touched -
 * anything under 16px makes iOS Safari zoom the page on focus.
 *
 * Deliberately its own file with a plain name and handle: the host delays every script whose URL or
 * body matches "instant-search", and this one has to run on load.
 */
( function () {
	var ctx = document.createElement( 'canvas' ).getContext( '2d' );
	var TIGHTEN = [ 0, -0.012, -0.024 ]; // extra em subtracted from the input's own letter-spacing
	var full = new WeakMap();
	var queued = false;

	function widthOf( text, font, letterSpacing ) {
		ctx.font = font;
		return ctx.measureText( text ).width + letterSpacing * text.length;
	}

	function fit( input ) {
		if ( ! full.has( input ) ) { full.set( input, input.placeholder || '' ); }
		var variants = [ full.get( input ), input.getAttribute( 'data-ph-1' ), input.getAttribute( 'data-ph-2' ) ]
			.filter( function ( v ) { return v; } );
		if ( ! variants.length ) { return; }
		input.style.letterSpacing = '';
		var cs = getComputedStyle( input );
		var box = input.clientWidth - parseFloat( cs.paddingLeft ) - parseFloat( cs.paddingRight );
		if ( ! ( box > 0 ) ) { return; }
		var font = cs.font || ( cs.fontStyle + ' ' + cs.fontWeight + ' ' + cs.fontSize + '/' + cs.lineHeight + ' ' + cs.fontFamily );
		var size = parseFloat( cs.fontSize );
		var base = parseFloat( cs.letterSpacing ) || 0;
		for ( var t = 0; t < TIGHTEN.length; t++ ) {
			var ls = base + TIGHTEN[ t ] * size;
			for ( var v = 0; v < variants.length; v++ ) {
				if ( widthOf( variants[ v ], font, ls ) <= box - 1 ) {
					input.placeholder = variants[ v ];
					input.style.letterSpacing = t ? ls.toFixed( 3 ) + 'px' : '';
					return;
				}
			}
		}
		// nothing fits even tightened: shortest wording, tightest tracking
		input.placeholder = variants[ variants.length - 1 ];
		input.style.letterSpacing = ( base + TIGHTEN[ TIGHTEN.length - 1 ] * size ).toFixed( 3 ) + 'px';
	}

	function run() {
		queued = false;
		var inputs = document.querySelectorAll( 'input.dhis-input[data-ph-1]' );
		for ( var i = 0; i < inputs.length; i++ ) { fit( inputs[ i ] ); }
	}

	function schedule() {
		if ( queued ) { return; }
		queued = true;
		requestAnimationFrame( run );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', schedule );
	} else {
		schedule();
	}
	if ( document.fonts && document.fonts.ready ) { document.fonts.ready.then( schedule ); }
	window.addEventListener( 'resize', schedule );
	window.addEventListener( 'orientationchange', schedule );
	window.addEventListener( 'load', schedule );
}() );

/**
 * Lemonade direct link (rides in this file because every cached page already loads it on load, so
 * it reaches the whole site with no page purge; to switch it off, set DIRECT to {} and purge this
 * file's URL at Cloudflare).
 *
 * Page HTML links Lemonade through goodydoggy.com/go/lemonade, which holds bots. On a visitor's
 * real pointer, touch or key event this swaps each of those links for the direct Lemonade link with
 * the same tags, so a real visitor's click is the same request Lemonade got before the go link.
 */
( function () {
	var DIRECT = { '/go/lemonade': 'https://go.lemonade.com/visit/?bta=40859&brand=pet' };

	function swap( e ) {
		if ( ! e || ! e.isTrusted ) { return; }
		var links = document.querySelectorAll( 'a[href*="/go/"]' );
		for ( var i = 0; i < links.length; i++ ) {
			var u;
			try { u = new URL( links[ i ].getAttribute( 'href' ), location.href ); } catch ( err ) { continue; }
			var dest = u.hostname === location.hostname && DIRECT[ u.pathname.replace( /\/+$/, '' ) ];
			if ( dest ) { links[ i ].setAttribute( 'href', dest + ( u.search ? '&' + u.search.slice( 1 ) : '' ) ); }
		}
	}

	[ 'pointerdown', 'touchstart', 'mousedown', 'keydown' ].forEach( function ( t ) {
		document.addEventListener( t, swap, { capture: true, passive: true } );
	} );
} )();

/**
 * Popup mis-tap guard (rides in this file for the same reason as the block above: every cached
 * page already loads it, so it reaches the whole site with no page purge; to switch it off, set
 * GUARD_MS to 0 and purge this file's URL at Cloudflare).
 *
 * The sponsor popup (#chewyPopup) opens in the middle of the screen while a visitor is scrolling or
 * tapping, and 72% of its recorded Lemonade clicks came within two seconds of it opening: taps
 * meant for the page. For GUARD_MS after the popup opens, a click anywhere on it is dropped, so it
 * neither follows the sponsor link, closes the popup, nor reaches the click tracker. The listener
 * sits on window in the capture phase, ahead of the tracker's document listener.
 */
( function () {
	var GUARD_MS = 1500;
	var shownAt = 0;

	function watch() {
		var pop = document.getElementById( 'chewyPopup' );
		if ( ! pop || ! GUARD_MS || ! window.MutationObserver ) { return; }
		var was = pop.classList.contains( 'is-visible' );
		new MutationObserver( function () {
			var now = pop.classList.contains( 'is-visible' );
			if ( now && ! was ) { shownAt = Date.now(); }
			was = now;
		} ).observe( pop, { attributes: true, attributeFilter: [ 'class' ] } );
		window.addEventListener( 'click', function ( e ) {
			if ( shownAt && Date.now() - shownAt < GUARD_MS && pop.contains( e.target ) ) {
				e.preventDefault();
				e.stopImmediatePropagation();
			}
		}, true );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', watch );
	} else {
		watch();
	}
} )();
