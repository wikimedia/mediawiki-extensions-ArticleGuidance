/**
 * Whether a parameter is the one Citoid puts a citation's URL in, according to the
 * template's TemplateData. Parameter names and types say nothing reliable about it
 * across wikis.
 *
 * @param {Object} spec Specification of the template, a ve.dm.MWTemplateSpecModel
 * @param {string} name Name of the parameter
 * @return {boolean}
 */
function isCitationUrlParameter( spec, name ) {
	const maps = spec.getMaps();
	const urlParameter = maps && maps.citoid && maps.citoid.url;
	return typeof urlParameter === 'string' &&
		spec.getPrimaryParameterName( urlParameter ) === spec.getPrimaryParameterName( name );
}

/**
 * The check of a citation's URL in the Manual form, which runs when the editor applies
 * the template.
 *
 * VisualEditor runs it only for a URL that changed since the dialog opened, so editing
 * an existing citation stays possible. A blocked URL keeps the dialog open. A
 * discouraged URL keeps it open once, so the editor sees the warning. Applying the
 * template again with the same URL inserts it. A check that cannot complete lets the
 * URL through.
 *
 * @param {Object} options
 * @param {Function} options.request Gets the verdict for a URL. Returns a promise of
 *  { verdict: string, reason: Object|undefined }
 * @param {Function} options.show Shows a result under the field: { type: 'error' or
 *  'warning', reason: Object|undefined }, or null to remove it
 * @return {Function} The check: called with the URL, returns a promise. It is resolved
 *  with false when the dialog must stay open.
 */
function createCheck( { request, show } ) {
	// The discouraged URL that the editor has already been warned about
	let warnedUrl = null;

	return ( url ) => {
		if ( !url ) {
			show( null );
			return Promise.resolve( true );
		}
		return Promise.resolve( request( url ) ).then( ( { verdict, reason } ) => {
			if ( verdict === 'blocked' ) {
				show( { type: 'error', reason } );
				return false;
			}
			// There is no generic warning, so a warning needs a reason
			if ( verdict === 'discouraged' && reason && url !== warnedUrl ) {
				warnedUrl = url;
				show( { type: 'warning', reason } );
				return false;
			}
			show( null );
			return true;
		}, () => {
			show( null );
			return true;
		} );
	};
}

module.exports = { isCitationUrlParameter, createCheck };
