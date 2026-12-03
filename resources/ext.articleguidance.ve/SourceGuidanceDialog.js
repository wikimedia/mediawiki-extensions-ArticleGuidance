/**
 * Full-screen view of the source tips, used on mobile in place of a popup. It can leave
 * the header of the window underneath in view, so it is clear where the tips came from.
 *
 * @class
 * @extends OO.ui.ProcessDialog
 *
 * @constructor
 * @param {Object} [config] Configuration options
 */
function SourceGuidanceDialog( config ) {
	SourceGuidanceDialog.super.call( this, config );

	this.$element.addClass( 'ext-articleguidance-sourceGuidanceDialog' );
}

OO.inheritClass( SourceGuidanceDialog, OO.ui.ProcessDialog );

SourceGuidanceDialog.static.name = 'articleGuidanceSourceGuidance';

SourceGuidanceDialog.static.size = 'full';

SourceGuidanceDialog.static.actions = [
	{
		label: OO.ui.deferMsg( 'ooui-popup-widget-close-button-aria-label' ),
		invisibleLabel: true,
		icon: 'close',
		flags: [ 'safe', 'close' ]
	}
];

/**
 * @inheritdoc
 */
SourceGuidanceDialog.prototype.initialize = function () {
	SourceGuidanceDialog.super.prototype.initialize.call( this );

	this.content = new OO.ui.PanelLayout( {
		classes: [ 'ext-articleguidance-sourceGuidanceDialog-content' ],
		padded: true,
		expanded: false
	} );
	this.$body.append( this.content.$element );
};

/**
 * @inheritdoc
 * @param {Object} data
 * @param {string} data.title Title of the tips
 * @param {string} data.html Tips HTML
 * @param {number} [data.offset=0] Height in pixels to leave in view at the top
 */
SourceGuidanceDialog.prototype.getSetupProcess = function ( data ) {
	return SourceGuidanceDialog.super.prototype.getSetupProcess.call( this, data )
		.next( () => {
			this.title.setLabel( data.title );
			// The API returns parsed, sanitised HTML
			this.content.$element[ 0 ].innerHTML = data.html;
			// The window manager sets the frame's size inline, so the styles use this
			this.$element[ 0 ].style.setProperty(
				'--ext-articleguidance-sourceGuidanceDialog-offset', ( data.offset || 0 ) + 'px'
			);
		} );
};

/**
 * @inheritdoc
 */
SourceGuidanceDialog.prototype.fitLabel = function () {
	SourceGuidanceDialog.super.prototype.fitLabel.call( this );

	// The close button is moved to the end (see styles), so leave its space there
	this.$location
		.css( { paddingLeft: '', paddingRight: '' } )
		.css( this.getDir() === 'rtl' ? 'padding-left' : 'padding-right', this.$safeActions.width() );
	return this;
};

module.exports = SourceGuidanceDialog;
