/**
 * Rank of the matchVia of an article type, for outline matching.
 */

const matchViaPrecedence = require( './config.json' ).ArticleGuidanceMatchViaPrecedence;

/**
 * Rank a matchVia: a match of a higher tier wins over all matches of lower tiers.
 *
 * The properties in ArticleGuidanceMatchViaPrecedence rank highest, in list order.
 * Any other matchVia ranks next, and the default P31/P279 path ranks lowest.
 *
 * @param {string|null|undefined} matchVia Match-via property, or none for the default path
 * @return {number}
 */
function getMatchTier( matchVia ) {
	if ( !matchVia ) {
		return 0;
	}
	const index = matchViaPrecedence.indexOf( matchVia );
	return index === -1 ? 1 : 1 + matchViaPrecedence.length - index;
}

module.exports = { getMatchTier };
