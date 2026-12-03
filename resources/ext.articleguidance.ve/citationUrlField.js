const SourceGuidanceWidget = require( './SourceGuidanceWidget.js' );
const { isCitationUrlParameter, createCheck } = require( './citationUrlCheck.js' );

// Name of the handler in the verdicts of Article Guidance. See EditCheckReferenceUrlHandler.
const HANDLER = 'articleguidance';

/**
 * Get the guidance about sources for the page being edited
 *
 * @return {Promise} Resolves with the guidance, or null when the page has no outline.
 *  The guidance has the label of the outline, and the message, title and html of the
 *  tips when there are tips.
 */
function getGuidance() {
	return Promise.resolve( new mw.Api().get( {
		action: 'articleguidancesourcetips',
		page: mw.config.get( 'wgRelevantPageName' ),
		formatversion: 2
	} ) ).then( ( response ) => {
		const guidance = response.articleguidancesourcetips;
		return guidance && guidance.label !== undefined ? guidance : null;
	} );
}

/**
 * Get the verdict of editcheckreferenceurl for a citation's URL
 *
 * @param {string} url
 * @return {jQuery.Promise} Resolves with { verdict, reason }
 */
function getVerdict( url ) {
	return new mw.Api().get( {
		action: 'editcheckreferenceurl',
		url,
		page: mw.config.get( 'wgRelevantPageName' ),
		source: 'citation',
		formatversion: 2
	} ).then( ( response ) => ( {
		verdict: OO.getProp( response, 'editcheckreferenceurl', url ),
		reason: OO.getProp( response, 'editcheckreferenceurl-reasons', url )
	} ) );
}

/**
 * Show the guidance line, when the outline has tips
 *
 * @param {jQuery} $container
 * @param {jQuery} $overlay Overlay for the popup with the tips
 * @param {Promise} guidancePromise See #getGuidance
 * @return {Promise} Resolves with the widget, or null without tips
 */
function addGuidanceLine( $container, $overlay, guidancePromise ) {
	return guidancePromise.then( ( guidance ) => {
		if ( !guidance || !guidance.message ) {
			return null;
		}
		const widget = new SourceGuidanceWidget( guidance, { $overlay } );
		$container.append( widget.$element );
		return widget;
	} );
}

/**
 * Show the guidance under Citoid's lookup field. Citoid shows the reasons itself, and
 * the link after a reason of Article Guidance opens the tips.
 *
 * @param {Object} field See Citoid's ve.ui.CitoidInspector#setUpLookupField
 * @param {Promise} guidancePromise See #getGuidance
 */
function setUpLookupField( field, guidancePromise ) {
	let guidanceWidget = null;
	addGuidanceLine( field.$container, field.$overlay, guidancePromise ).then( ( widget ) => {
		guidanceWidget = widget;
		if ( widget ) {
			field.updateSize();
		}
	} );
	field.onReasonLinkClick( HANDLER, ( $link ) => {
		if ( guidanceWidget ) {
			guidanceWidget.openDetail( $link );
		}
	} );
}

/**
 * Get the text of a result in the Manual form. For a verdict of Article Guidance, the
 * guidance line under it links to the tips, so the text is short.
 *
 * @param {Object} result
 * @param {string} result.type 'error' or 'warning'
 * @param {Object} [result.reason] From editcheckreferenceurl
 * @param {Object|null} guidance See #getGuidance
 * @return {string|OO.ui.HtmlSnippet}
 */
function getResultText( result, guidance ) {
	if ( !result.reason ) {
		// A block list of the wiki, which gives no reason
		return mw.msg( 'articleguidance-editcheck-blocked-generic' );
	}
	if ( result.reason.handler !== HANDLER ) {
		// The verdict of another extension. The API parses its message.
		return new OO.ui.HtmlSnippet( result.reason.message );
	}
	if ( result.type === 'warning' ) {
		return mw.msg( 'articleguidance-editcheck-rarely-accepted-short' );
	}
	return guidance && guidance.label ?
		mw.msg( 'articleguidance-editcheck-not-accepted-short', guidance.label ) :
		mw.msg( 'articleguidance-editcheck-not-accepted-short-generic' );
}

/**
 * Show the guidance under the citation's URL field in the template dialog, and check a
 * new URL when the editor applies the template. The result goes under the field, above
 * the guidance.
 *
 * @param {Object} field See ve.init.mw.Target#templateParameterPageSetup in VisualEditor
 * @param {Promise} guidancePromise See #getGuidance
 * @return {Function} Removes what the field added to the overlay. See
 *  ve.init.mw.Target#templateParameterPageTeardown in VisualEditor.
 */
function setUpTemplateField( field, guidancePromise ) {
	let guidance = null;
	let guidanceWidget = null;
	let removed = false;
	const $result = $( '<div>' );
	const $guidance = $( '<div>' );
	field.$container.append( $result, $guidance );

	guidancePromise.then( ( loaded ) => {
		guidance = loaded;
	} );
	// After the page is removed, the guidance line does not show
	const shownGuidance = guidancePromise.then( ( loaded ) => removed ? null : loaded );
	addGuidanceLine( $guidance, field.$overlay, shownGuidance ).then( ( widget ) => {
		guidanceWidget = widget;
	} );

	field.addCheck( createCheck( {
		request: getVerdict,
		show: ( result ) => {
			$result.empty();
			field.setInvalid( !!result && result.type === 'error' );
			if ( result ) {
				$result.append( new OO.ui.MessageWidget( {
					classes: [ 'ext-articleguidance-citationUrlResult' ],
					type: result.type,
					inline: true,
					label: getResultText( result, guidance )
				} ).$element );
			}
		}
	} ) );

	return () => {
		removed = true;
		if ( guidanceWidget ) {
			guidanceWidget.destroy();
		}
	};
}

/**
 * Show the guidance in the citation tools of a target, and check new URLs in the Manual
 * form
 *
 * @param {Object} target VisualEditor target, a ve.init.mw.Target
 */
function setUpCitationTools( target ) {
	// The guidance does not change during an edit. Get it again for the next edit.
	let guidancePromise = null;
	const getCachedGuidance = () => {
		if ( !guidancePromise ) {
			const request = getGuidance();
			guidancePromise = request;
			// The next field tries again after a request that fails
			request.catch( () => {
				if ( guidancePromise === request ) {
					guidancePromise = null;
				}
			} );
		}
		return guidancePromise.catch( () => null );
	};
	target.on( 'surfaceReady', () => {
		guidancePromise = null;
	} );

	target.on( 'citoidLookupFieldSetup', ( field ) => {
		setUpLookupField( field, getCachedGuidance() );
	} );
	// The template dialog keeps its overlay, so remove what a field added to it
	const tearDowns = new Map();
	const tearDownTemplateField = ( parameter ) => {
		const tearDown = tearDowns.get( parameter );
		if ( tearDown ) {
			tearDowns.delete( parameter );
			tearDown();
		}
	};
	target.on( 'templateParameterPageSetup', ( field ) => {
		if ( isCitationUrlParameter( field.spec, field.parameter.getName() ) ) {
			tearDownTemplateField( field.parameter );
			tearDowns.set( field.parameter, setUpTemplateField( field, getCachedGuidance() ) );
		}
	} );
	target.on( 'templateParameterPageTeardown', ( field ) => {
		tearDownTemplateField( field.parameter );
	} );
}

module.exports = { setUpCitationTools };
