const { fetchEntityClaims } = require( '../api/Wikidata.js' );
const { checkItemHierarchyMatches } = require( '../api/Sparql.js' );
const { withRetry } = require( '../utils/retry.js' );
const { reportOutlineMatch } = require( '../logging/search.js' );
const { reportSuggestedTypeMatch } = require( '../logging/match.js' );
const {
	getTypedOutlines,
	propForGroup,
	groupOutlinesByMatchVia,
	collectDirectMatches,
	applyHierarchyMatches,
	selectBestMatches
} = require( './outlineMatching.js' );

/**
 * Find all the article types that a Wikidata item matches.
 *
 * @param {string} itemQId Q ID of the item
 * @param {Array} typedOutlines Outlines that declare at least one article type
 * @param {string} language Language code for the wbgetentities request
 * @return {Promise<string[]>} Article-type Q IDs of the matches
 */
async function findMatchedTypes( itemQId, typedOutlines, language ) {
	const groups = groupOutlinesByMatchVia( typedOutlines );
	const [ entityData, itemHierarchyMatches ] = await Promise.all( [
		withRetry( () => fetchEntityClaims( [ itemQId ], language ) ),
		withRetry( () => checkItemHierarchyMatches( [ itemQId ], groups ) )
	] );

	const outlineQIdSet = new Set();
	typedOutlines.forEach( ( outline ) => {
		outline.articleTypes.forEach( ( typeEntry ) => outlineQIdSet.add( typeEntry.id ) );
	} );

	// Item is itself an outline type (e.g. searching for 'Animalia')
	const matches = {};
	if ( outlineQIdSet.has( itemQId ) ) {
		matches[ itemQId ] = [ itemQId ];
	}

	// The SPARQL query uses `+`, so it misses direct (0-hop) matches
	const entity = entityData[ itemQId ];
	if ( entity ) {
		const directTypesByGroup = {};
		Object.keys( groups ).forEach( ( key ) => {
			const typeValues = entity.claims[ propForGroup( key ) ] || [];
			directTypesByGroup[ key ] = typeValues.length > 0 ?
				{ [ itemQId ]: new Set( typeValues ) } :
				{};
		} );
		collectDirectMatches( matches, [ itemQId ], directTypesByGroup, outlineQIdSet );
	}

	applyHierarchyMatches( matches, itemHierarchyMatches );
	return matches[ itemQId ] || [];
}

/**
 * Select the most specific of the matched types that the given outlines declare.
 *
 * @param {string} itemQId Q ID of the item
 * @param {string[]} matchedQIds Article-type Q IDs that the item matches
 * @param {Array} typedOutlines Outlines that declare at least one article type
 * @return {string[]} Article-type Q IDs of the best matches
 */
function selectBestTypes( itemQId, matchedQIds, typedOutlines ) {
	const typeQIds = new Set();
	typedOutlines.forEach( ( outline ) => {
		outline.articleTypes.forEach( ( typeEntry ) => typeQIds.add( typeEntry.id ) );
	} );
	const matches = { [ itemQId ]: matchedQIds.filter( ( qid ) => typeQIds.has( qid ) ) };
	return selectBestMatches( matches, typedOutlines )[ itemQId ] || [];
}

/**
 * Find the outline article type that a Wikidata item matches. When no outline
 * matches, find the suggested article type with no outline that it matches,
 * to measure the demand for that outline.
 *
 * Both lists are matched in one pass, with the same rules. Runs for the
 * selected search result only, because the SPARQL hierarchy query is slow
 * (T439877).
 *
 * @param {{id: string, label: (string|undefined)}} item Selected item
 * @param {Array} outlines Loaded outlines
 * @param {Array<{id: string, label: (string|null), matchVia: (string|null),
 *   hierarchyDepth: (number|null)}>} suggestedTypes Suggested article types with no outline
 * @param {string} language Language code for the wbgetentities request
 * @return {Promise<{outlineQId: (string|null), suggestedQId: (string|null)}>} Article-type
 *   Q ID of the most specific matching outline, or else of the most specific
 *   matching suggested type
 */
async function matchOutline( item, outlines, suggestedTypes, language ) {
	const itemQId = item.id;
	// The generic outline declares no article type (T428152)
	const typedOutlines = getTypedOutlines( outlines );
	const suggestedOutlines = suggestedTypes.map( ( type ) => ( { articleTypes: [ type ] } ) );
	const allOutlines = typedOutlines.concat( suggestedOutlines );
	if ( allOutlines.length === 0 ) {
		return { outlineQId: null, suggestedQId: null };
	}

	const matchedQIds = await findMatchedTypes( itemQId, allOutlines, language );
	const outlineMatches = selectBestTypes( itemQId, matchedQIds, typedOutlines );
	reportOutlineMatch( item, outlineMatches, typedOutlines );
	if ( outlineMatches.length > 0 ) {
		return { outlineQId: outlineMatches[ 0 ], suggestedQId: null };
	}

	const suggestedMatches = selectBestTypes( itemQId, matchedQIds, suggestedOutlines );
	reportSuggestedTypeMatch( item, suggestedMatches, suggestedTypes );
	return {
		outlineQId: null,
		suggestedQId: suggestedMatches.length > 0 ? suggestedMatches[ 0 ] : null
	};
}

module.exports = { matchOutline };
