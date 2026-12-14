/**
 * Evaluation utilities for notability tags.
 * Thresholds are read from mw.config (wgArticleGuidanceJuniorEditorThreshold,
 * wgArticleGuidanceCrossWikiThreshold, wgArticleGuidanceSourcesThreshold).
 * An outline can override the crosswiki and sources thresholds with a "-N" tag suffix.
 */

const DEFAULT_THRESHOLD_CONFIG = {
	crosswiki: 'wgArticleGuidanceCrossWikiThreshold',
	sources: 'wgArticleGuidanceSourcesThreshold'
};

/**
 * Get the threshold for a countable notability tag.
 *
 * @param {Object|null} outline
 * @param {string} tag 'crosswiki' or 'sources'
 * @return {number}
 */
function getThreshold( outline, tag ) {
	const overrides = outline && outline.notabilityThresholds;
	if ( overrides && typeof overrides[ tag ] === 'number' ) {
		return overrides[ tag ];
	}
	return mw.config.get( DEFAULT_THRESHOLD_CONFIG[ tag ] );
}

/**
 * Evaluate a single notability tag against the current state.
 *
 * @param {string} tag
 * @param {Object} state
 * @param {boolean} state.selectedWikidataItem
 * @param {number|null} state.sitelinkCount
 * @param {number} state.userEditCount
 * @param {Object|null} [outline] Supplies per-outline threshold overrides
 * @return {{ active: boolean, detail: string }}
 */
function evaluateTag( tag, state, outline ) {
	switch ( tag ) {
		case 'wikidata': {
			const active = !state.selectedWikidataItem;
			return {
				active,
				detail: active ? 'no Wikidata match selected' : 'Wikidata match present'
			};
		}
		case 'crosswiki': {
			const min = getThreshold( outline, 'crosswiki' );
			const count = state.sitelinkCount;
			const active = count === null || count < min;
			const countLabel = count === null ? 'null' : String( count );
			return {
				active,
				detail: active ?
					`sitelinkCount (${ countLabel }) < threshold (${ min })` :
					`sitelinkCount (${ countLabel }) >= threshold (${ min })`
			};
		}
		case 'junior': {
			const threshold = mw.config.get( 'wgArticleGuidanceJuniorEditorThreshold' );
			const active = state.userEditCount < threshold;
			return {
				active,
				detail: active ?
					`userEditCount (${ state.userEditCount }) < threshold (${ threshold })` :
					`userEditCount (${ state.userEditCount }) >= threshold (${ threshold })`
			};
		}
		case 'draft': {
			return {
				active: true,
				detail: 'Article is created in draft or user space. The notability step is skipped.'
			};
		}
		case 'sources': {
			return {
				active: false,
				detail: `Editor will be required to add at least ${ getThreshold( outline, 'sources' ) } sources.`
			};
		}
		default:
			return { active: false, detail: 'unknown tag' };
	}
}

/**
 * Evaluate all notability tags for an outline.
 *
 * @param {Object|null} outline
 * @param {Object} state Same shape as accepted by evaluateTag
 * @return {Object} tagResults (Array of {tag, active, detail}) and willShow (boolean)
 */
function evaluateNotabilityTags( outline, state ) {
	if ( !outline || !outline.notabilityRisk ) {
		return { tagResults: [], willShow: false };
	}
	const tagResults = outline.notabilityRisk.map( ( tag ) => {
		const evaluation = evaluateTag( tag, state, outline );
		return { tag: tag, active: evaluation.active, detail: evaluation.detail };
	} );
	const juniorResult = tagResults.find( ( r ) => r.tag === 'junior' );
	if ( juniorResult !== undefined && !juniorResult.active ) {
		return { tagResults, willShow: false };
	}
	// The editor can always continue with a draft, so no other restriction blocks them.
	if ( outline.notabilityRisk.includes( 'draft' ) ) {
		return { tagResults, willShow: false };
	}
	const willShow = tagResults.some( ( r ) => r.active && r.tag !== 'junior' );
	return { tagResults, willShow };
}

/**
 * Given a list of active notability tag names, return the highest-priority
 * restriction type that should drive the warning message.
 *
 * Priority: crosswiki > wikidata.
 *
 * @param {string[]} activeTags
 * @return {string|null}
 */
function getBlockingRestrictionType( activeTags ) {
	if ( activeTags.includes( 'crosswiki' ) ) {
		return 'crosswiki';
	}
	if ( activeTags.includes( 'wikidata' ) ) {
		return 'wikidata';
	}
	return null;
}

/**
 * Whether the sources requirement is active for an outline and the current user.
 *
 * The `sources` tag enforces a minimum number of references in the sources
 * step. The `junior` tag, when present in the same notabilityRisk list, gates
 * that requirement to junior editors only — mirroring the willShow gating in
 * evaluateNotabilityTags() for the notability step.
 *
 * @param {Object|null} outline
 * @param {Object} state Same shape as accepted by evaluateTag
 * @return {boolean}
 */
function isSourcesRequired( outline, state ) {
	if ( !outline || !outline.notabilityRisk ) {
		return false;
	}
	if ( !outline.notabilityRisk.includes( 'sources' ) ) {
		return false;
	}
	if ( outline.notabilityRisk.includes( 'junior' ) ) {
		return evaluateTag( 'junior', state ).active;
	}
	return true;
}

module.exports = {
	evaluateTag,
	evaluateNotabilityTags,
	getBlockingRestrictionType,
	getThreshold,
	isSourcesRequired
};
