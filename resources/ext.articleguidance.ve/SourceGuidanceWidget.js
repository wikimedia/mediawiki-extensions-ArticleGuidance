/* global ve */
const SourceGuidanceDialog = require( './SourceGuidanceDialog.js' );

/**
 * Window managers for the full-screen tips on mobile, by the element they are in
 *
 * @type {WeakMap<HTMLElement,OO.ui.WindowManager>}
 */
const windowManagers = new WeakMap();

/**
 * Get a window manager for the full-screen tips
 *
 * It is separate from the editor's own, which may already be showing the window the
 * widget is in. It goes inside that window: as a sibling, the editor's window manager
 * would hide it from assistive technology and make it inert.
 *
 * @param {HTMLElement} container Where to attach it
 * @return {OO.ui.WindowManager}
 */
function getWindowManager( container ) {
	let windowManager = windowManagers.get( container );
	if ( !windowManager ) {
		windowManager = new OO.ui.WindowManager();
		windowManager.addWindows( [ new SourceGuidanceDialog() ] );
		$( container ).append( windowManager.$element );
		windowManagers.set( container, windowManager );
	}
	return windowManager;
}

/**
 * The guidance about sources under a citation's URL field: a short line, e.g. "Check
 * accepted sources for Musician articles", whose link opens the outline's source tips.
 * The tips are in a popup, or in a full-screen dialog on mobile.
 *
 * @class
 * @extends OO.ui.Widget
 *
 * @constructor
 * @param {Object} guidance From the articleguidancesourcetips API
 * @param {string} guidance.message Message HTML, with a link that opens the tips
 * @param {string} guidance.title Title of the tips
 * @param {string} guidance.html Tips HTML
 * @param {Object} [config] Configuration options
 * @param {jQuery} [config.$overlay] Overlay to render the popup in
 */
function SourceGuidanceWidget( guidance, config = {} ) {
	SourceGuidanceWidget.super.call( this, config );

	this.guidance = guidance;
	this.$overlay = config.$overlay;
	this.popup = null;

	// The API returns parsed, sanitised HTML
	const message = document.createElement( 'p' );
	message.innerHTML = guidance.message;
	this.$link = $( message ).find( '.ext-articleguidance-sourceGuidance-link' );
	// The link that opened the tips: the widget's own, or one in a reason
	this.$activeLink = this.$link;

	if ( !OO.ui.isMobile() ) {
		const content = document.createElement( 'div' );
		content.innerHTML = guidance.html;
		this.popup = new OO.ui.PopupWidget( {
			classes: [ 'ext-articleguidance-sourceGuidance-popup' ],
			$content: $( content ),
			$floatableContainer: this.$link,
			$overlay: this.$overlay,
			head: true,
			label: guidance.title,
			padded: true,
			width: 400,
			align: 'forwards',
			autoClose: true,
			$autoCloseIgnore: this.$link
		} );
		this.popup.connect( this, { toggle: 'onDetailToggle' } );
		( this.$overlay || this.$element ).append( this.popup.$element );
	}

	this.$link
		.attr( 'aria-expanded', 'false' )
		.on( 'click', ( e ) => {
			e.preventDefault();
			this.toggleDetail();
		} );

	this.$element
		.addClass( 'ext-articleguidance-sourceGuidance' )
		.append( $( message ) );
}

OO.inheritClass( SourceGuidanceWidget, OO.ui.Widget );

/**
 * @private
 * @param {boolean} visible
 */
SourceGuidanceWidget.prototype.onDetailToggle = function ( visible ) {
	this.$activeLink.attr( 'aria-expanded', String( visible ) );
};

/**
 * Open the tips, or close them if they are open
 *
 * @private
 */
SourceGuidanceWidget.prototype.toggleDetail = function () {
	if ( this.popup && this.popup.isVisible() && this.$activeLink === this.$link ) {
		this.popup.toggle( false );
		return;
	}
	this.openDetail();
};

/**
 * Open the tips
 *
 * @param {jQuery} [$link] Link that opens them, if not the one in the guidance line.
 *  The popup points to it, and focus comes back to it when the dialog closes.
 */
SourceGuidanceWidget.prototype.openDetail = function ( $link = this.$link ) {
	if ( $link !== this.$activeLink ) {
		this.$activeLink.attr( 'aria-expanded', 'false' );
		this.$activeLink = $link;
	}
	if ( this.popup ) {
		this.popup.setFloatableContainer( $link );
		this.popup.toggle( true );
		this.onDetailToggle( true );
		return;
	}
	const openWindow = this.getOpenWindow();
	// The dialog hides everything else from assistive technology, so focus must not
	// stay on the link meanwhile. It comes back when the dialog closes.
	$link[ 0 ].blur();
	const instance = getWindowManager(
		openWindow ? openWindow.$overlay[ 0 ] : document.body
	).openWindow( 'articleGuidanceSourceGuidance', {
		title: this.guidance.title,
		html: this.guidance.html,
		// Leave the header of the window underneath in view
		offset: openWindow ? openWindow.$head.outerHeight() : 0
	} );
	this.onDetailToggle( true );
	instance.closed.then( () => {
		this.onDetailToggle( false );
		$link[ 0 ].focus();
	} );
};

/**
 * Remove the popup from the overlay. The overlay can stay after the widget, e.g. when
 * the template dialog opens again.
 */
SourceGuidanceWidget.prototype.destroy = function () {
	if ( this.popup ) {
		this.popup.toggle( false );
		this.popup.$element.remove();
	}
};

/**
 * Get the editor window the widget is in, if any
 *
 * @private
 * @return {OO.ui.Window|null}
 */
SourceGuidanceWidget.prototype.getOpenWindow = function () {
	const surface = ve.init.target && ve.init.target.getSurface();
	if ( !surface ) {
		return null;
	}
	return [ surface.getDialogs(), surface.getContext().getInspectors() ]
		.map( ( windowManager ) => windowManager.getCurrentWindow() )
		.find( ( win ) => win && $.contains( win.$element[ 0 ], this.$element[ 0 ] ) ) || null;
};

module.exports = SourceGuidanceWidget;
