/* eslint-disable no-console */
/**
 * Console reporter for the suggested-type match, which measures the demand for outlines.
 */

/**
 * Log the suggested-type match of the selected search result to the browser console.
 *
 * @param {{id: string, label: (string|undefined)}} item Selected item
 * @param {string[]} matchedQIds Best-match suggested types; several are flagged with ⚠
 * @param {Array<{id: string, label: (string|null), hierarchyDepth: (number|null)}>}
 *   suggestedTypes Suggested types
 */
function reportSuggestedTypeMatch( item, matchedQIds, suggestedTypes ) {
	const debugParam = mw.util.getParamValue( 'debug' );
	if ( debugParam !== '1' && debugParam !== 'true' ) {
		return;
	}

	const formatType = ( qid ) => {
		const type = suggestedTypes.find( ( t ) => t.id === qid );
		const depth = type && type.hierarchyDepth !== null ? type.hierarchyDepth : '?';
		return ( ( type && type.label ) || qid ) + ' (' + qid + ', depth ' + depth + ')';
	};

	let matchCol = '—';
	if ( matchedQIds.length === 1 ) {
		matchCol = formatType( matchedQIds[ 0 ] );
	} else if ( matchedQIds.length > 1 ) {
		matchCol = '⚠ ' + matchedQIds.map( formatType ).join( ', ' );
	}
	const itemCol = item.label ? item.label + ' (' + item.id + ')' : item.id;
	console.log( '[ArticleGuidance] Suggested type match for ' + itemCol + ': ' + matchCol );
}

module.exports = { reportSuggestedTypeMatch };
