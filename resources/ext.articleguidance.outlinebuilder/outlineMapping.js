'use strict';

const { getMatchTier } = require( 'ext.articleguidance.common' );

const PROP_INSTANCE_OF = 'P31';

/**
 * The Wikidata property that carries the article-type value for a given matchVia
 * strategy: the default strategy uses P31 (instance of); any other matchVia
 * (e.g. P106 occupation, P171 parent taxon) uses that property directly.
 *
 * Mirrors propForGroup() in
 * ext.articleguidance.newarticle/composables/outlineMatching.js, minus the
 * P279 subclass path (this builder matches on direct statements via
 * haswbstatement, not hierarchy traversal).
 *
 * @param {string|null} matchVia Outline matchVia, or null for the default strategy
 * @return {string} Property ID
 */
function propForMatchVia( matchVia ) {
	return matchVia || PROP_INSTANCE_OF;
}

/**
 * Group outlines by their matchVia strategy.
 *
 * Same grouping as groupOutlinesByMatchVia() in
 * ext.articleguidance.newarticle/composables/outlineMatching.js, but for flat
 * type entries (see toTypeEntries()) instead of outlines with articleTypes.
 *
 * @param {Array} outlines Type entries with articleType and optional matchVia
 * @return {Object} Map of matchVia key ('default' | 'P106' | ...) → articleType[]
 */
function groupByMatchVia( outlines ) {
	return outlines.reduce( ( groups, outline ) => {
		const key = outline.matchVia || 'default';
		if ( !groups[ key ] ) {
			groups[ key ] = [];
		}
		groups[ key ].push( outline.articleType );
		return groups;
	}, {} );
}

/**
 * Select the outlines that would rank *more specifically* than the target type,
 * i.e. outlines that would claim an item ahead of the target type in the
 * new-article search.
 *
 * Derived (inverted) from selectBestMatches() in
 * ext.articleguidance.newarticle/composables/outlineMatching.js, which ranks an
 * item's candidate outlines in two steps:
 *   1. keep the highest matchVia tier (see getMatchTier());
 *   2. within the surviving tier, keep only the greatest hierarchy depth.
 * Reversing that, another outline out-ranks the target type when:
 *   - the other is in a higher tier (any depth), or
 *   - both are in the same tier and the other is strictly deeper.
 * An item matching any such outline is defined more specifically elsewhere and is
 * dropped from this type's list.
 *
 * @param {Array} outlines All outline objects (articleType, matchVia, hierarchyDepth)
 * @param {string} typeQId Target article type Q ID
 * @param {number} typeDepth Target type hierarchy depth
 * @param {string|null} typeMatchVia Target type matchVia (null = default strategy)
 * @return {Array} Outlines that would out-rank the target type
 */
function selectCompetitors( outlines, typeQId, typeDepth, typeMatchVia ) {
	const targetTier = getMatchTier( typeMatchVia );
	return outlines.filter( ( outline ) => {
		if ( !outline.articleType || outline.articleType === typeQId ) {
			return false;
		}
		const outlineTier = getMatchTier( outline.matchVia );
		return outlineTier > targetTier ||
			( outlineTier === targetTier && ( outline.hierarchyDepth || 0 ) > typeDepth );
	} );
}

/**
 * Make one entry for each type of each outline, because specificity is ranked
 * per article type. The server gives a Q ID to one outline only, and a generic
 * outline has no types.
 *
 * @param {Array} outlines Outlines from the REST API
 * @return {Array} Entries (articleType, matchVia, hierarchyDepth) for selectCompetitors()
 */
function toTypeEntries( outlines ) {
	return outlines.reduce(
		( entries, outline ) => entries.concat(
			outline.articleTypes.map( ( typeEntry ) => ( {
				articleType: typeEntry.id,
				matchVia: typeEntry.matchVia,
				hierarchyDepth: typeEntry.hierarchyDepth
			} ) )
		),
		[]
	);
}

module.exports = {
	propForMatchVia,
	groupByMatchVia,
	selectCompetitors,
	toTypeEntries
};
