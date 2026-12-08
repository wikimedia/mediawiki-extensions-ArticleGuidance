'use strict';

const { getMatchTier } = require( 'ext.articleguidance.common' );

const PROP_INSTANCE_OF = 'P31';

/**
 * Map a matchVia group key to the Wikidata property it represents.
 *
 * @param {string} key
 * @return {string}
 */
function propForGroup( key ) {
	return key === 'default' ? PROP_INSTANCE_OF : key;
}

/**
 * Keep the outlines that declare at least one article type. This drops the
 * generic outline, which declares none (T428152).
 *
 * @param {Array} outlines
 * @return {Array}
 */
function getTypedOutlines( outlines ) {
	return ( outlines || [] ).filter(
		( outline ) => outline.articleTypes && outline.articleTypes.length > 0
	);
}

/**
 * Group outline article-type Q IDs by their matchVia property value.
 *
 * An outline can list several Q IDs (T421260); each is bucketed by its own
 * matchVia, since e.g. an occupation item and a class item on the same
 * outline must be matched through different property paths.
 *
 * @param {Array} outlines
 * @return {Object} Map of matchVia key → array of Q IDs
 */
function groupOutlinesByMatchVia( outlines ) {
	return outlines.reduce( ( groups, outline ) => {
		outline.articleTypes.forEach( ( typeEntry ) => {
			const key = typeEntry.matchVia || 'default';
			if ( !groups[ key ] ) {
				groups[ key ] = [];
			}
			if ( !groups[ key ].includes( typeEntry.id ) ) {
				groups[ key ].push( typeEntry.id );
			}
		} );
		return groups;
	}, {} );
}

/**
 * Record direct (0-hop) outline-type matches across every matchVia group.
 *
 * For each item, examines the direct property values gathered by wbgetentities
 * (P31, P106, etc.) and records a match when the value is itself the article
 * type of an outline. This complements the SPARQL hierarchy query, which uses
 * `+` (one or more P279 hops) and therefore would miss e.g. an item whose P106
 * is exactly one of an outline's articleTypes.
 *
 * @param {Object} matches Mutable map of { itemQId: outlineQId[] }
 * @param {string[]} itemQIds Item Q IDs to consider
 * @param {Object} directTypesByGroup Map of { groupKey: { itemQId: Set<typeQId> } }
 * @param {Set<string>} outlineQIdSet Set of outline article-type Q IDs
 */
function collectDirectMatches( matches, itemQIds, directTypesByGroup, outlineQIdSet ) {
	Object.values( directTypesByGroup ).forEach( ( itemTypeMap ) => {
		itemQIds.forEach( ( qid ) => {
			const directTypes = itemTypeMap[ qid ];
			if ( !directTypes ) {
				return;
			}
			directTypes.forEach( ( directType ) => {
				if ( !outlineQIdSet.has( directType ) ) {
					return;
				}
				if ( !matches[ qid ] ) {
					matches[ qid ] = [];
				}
				if ( !matches[ qid ].includes( directType ) ) {
					matches[ qid ].push( directType );
				}
			} );
		} );
	} );
}

/**
 * Merge item-level hierarchy match results into the item→outlineQIds matches map.
 *
 * @param {Object} matches Mutable map of { itemQId: outlineQId[] }
 * @param {Object} itemHierarchyMatches Map of { groupKey: { itemQId: Set<outlineQId> } }
 */
function applyHierarchyMatches( matches, itemHierarchyMatches ) {
	Object.values( itemHierarchyMatches ).forEach( ( itemOutlineMap ) => {
		Object.entries( itemOutlineMap ).forEach( ( [ itemQId, outlineSet ] ) => {
			if ( !matches[ itemQId ] ) {
				matches[ itemQId ] = [];
			}
			outlineSet.forEach( ( outlineQId ) => {
				if ( !matches[ itemQId ].includes( outlineQId ) ) {
					matches[ itemQId ].push( outlineQId );
				}
			} );
		} );
	} );
}

/**
 * Select the most specific outline match per item.
 *
 * Specificity is determined in two steps:
 * 1. Keep the matches of the highest matchVia tier (see getMatchTier()). This
 *    prevents a deeply-nested type like Q5 (human) from outranking a shallower
 *    occupation type like Q10833314 (tennis player), and lets an outline for a
 *    WikiProject (P5008) win over an occupation outline.
 * 2. Within the surviving tier, keep only the highest-depth matches.
 *
 * @param {Object} matches Map of { itemQId: string[] }
 * @param {Array} outlines Outline objects with an articleTypes array of
 *   { id, hierarchyDepth, matchVia } entries
 * @return {Object} Filtered map of { itemQId: string[] }
 */
function selectBestMatches( matches, outlines ) {
	const depthByType = {};
	const matchViaByType = {};
	outlines.forEach( ( outline ) => {
		outline.articleTypes.forEach( ( typeEntry ) => {
			depthByType[ typeEntry.id ] = typeEntry.hierarchyDepth || 0;
			matchViaByType[ typeEntry.id ] = typeEntry.matchVia || null;
		} );
	} );

	const result = {};
	Object.entries( matches ).forEach( ( [ itemQId, outlineQIds ] ) => {
		// Step 1: keep the highest matchVia tier
		const maxTier = outlineQIds.reduce(
			( max, qid ) => Math.max( max, getMatchTier( matchViaByType[ qid ] ) ),
			0
		);
		const strategyFiltered = outlineQIds.filter(
			( qid ) => getMatchTier( matchViaByType[ qid ] ) === maxTier
		);

		// Step 2: keep only the highest-depth matches within the surviving group
		const maxDepth = strategyFiltered.reduce(
			( max, qid ) => Math.max( max, depthByType[ qid ] || 0 ),
			0
		);
		result[ itemQId ] = maxDepth > 0 ?
			strategyFiltered.filter( ( qid ) => ( depthByType[ qid ] || 0 ) === maxDepth ) :
			strategyFiltered;
	} );
	return result;
}

module.exports = {
	PROP_INSTANCE_OF,
	propForGroup,
	getTypedOutlines,
	groupOutlinesByMatchVia,
	collectDirectMatches,
	applyHierarchyMatches,
	selectBestMatches
};
