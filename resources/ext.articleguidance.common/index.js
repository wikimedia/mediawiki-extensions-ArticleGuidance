/**
 * Code that the Article Guidance modules share.
 */

const { buildApiUrl, getPageUrl, buildSparqlUrl } = require( './wikidata.js' );
const { fetchOutlines, fetchSuggestedTypes } = require( './outlines.js' );
const { getMatchTier } = require( './matchTier.js' );

module.exports = {
	buildApiUrl,
	getPageUrl,
	buildSparqlUrl,
	fetchOutlines,
	fetchSuggestedTypes,
	getMatchTier
};
