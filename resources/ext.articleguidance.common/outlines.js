/**
 * Read the outlines of the wiki from the ArticleGuidance REST API.
 */

// The outlines do not change while the page is open, so they are fetched once
let responsePromise = null;

/**
 * Fetch the outlines response from the ArticleGuidance REST API.
 *
 * @return {Promise<Object>} Promise resolving to the response
 */
function fetchOutlinesResponse() {
	if ( responsePromise === null ) {
		responsePromise = new mw.Rest().get( '/articleguidance/v1/outlines' )
			.catch( ( err ) => {
				// A failure is not kept, so the next call tries again
				responsePromise = null;
				throw err;
			} );
	}
	return responsePromise;
}

/**
 * Fetch outlines from the ArticleGuidance REST API.
 *
 * @return {Promise<Array>} Promise resolving to an array of outline objects
 * @throws {Error} If the API request fails
 */
function fetchOutlines() {
	return fetchOutlinesResponse().then( ( response ) => response.outlines || [] );
}

/**
 * Fetch the suggested article types that have no outline, from the same request
 * as the outlines.
 *
 * @return {Promise<Array>} Promise resolving to { id, label, description, matchVia,
 *   hierarchyDepth } entries
 * @throws {Error} If the API request fails
 */
function fetchSuggestedTypes() {
	return fetchOutlinesResponse().then( ( response ) => response.suggestedTypes || [] );
}

module.exports = {
	fetchOutlines,
	fetchSuggestedTypes
};
