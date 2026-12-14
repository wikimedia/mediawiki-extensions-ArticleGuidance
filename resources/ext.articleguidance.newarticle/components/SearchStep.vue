<template>
	<step
		step-name="search"
		:title="$i18n( 'articleguidance-specialnewarticle-title' ).text()"
		:show-back="showOutlines"
		@back="handleHideOutlines"
	>
		<template v-if="!showOutlines">
			<div class="ext-articleguidance-search-bar">
				<cdx-text-input
					ref="searchInput"
					v-model="searchQuery"
					:disabled="selectionPending"
					:clearable="true"
					:placeholder="$i18n(
						'articleguidance-specialnewarticle-search-placeholder'
					).text()"
					class="ext-articleguidance-search-input"
				>
				</cdx-text-input>
			</div>

			<!-- Invalid title error -->
			<cdx-message
				v-if="invalidTitle"
				type="error"
				inline
				class="ext-articleguidance-search-invalid-title"
			>
				{{ invalidTitleErrorText }}
			</cdx-message>
		</template>

		<!-- Inline outlines panel -->
		<outlines v-else @edit-title="handleEditTitle"></outlines>

		<!-- Selection of a result: outline matching and title checks -->
		<div v-if="selectionPending" class="ext-articleguidance-results">
			<cdx-progress-indicator show-label>
				{{ matchingMessage }}
			</cdx-progress-indicator>
		</div>

		<template v-if="!showOutlines && !selectionPending">
			<div class="ext-articleguidance-results">
				<!-- Loading state -->
				<div v-if="isLoading">
					<cdx-progress-indicator show-label>
						{{ checkingMessage }}
					</cdx-progress-indicator>
				</div>

				<!-- Error state -->
				<div v-if="showError" class="ext-articleguidance-inline-error">
					<span class="ext-articleguidance-inline-error-message">
						{{ $i18n( 'articleguidance-specialnewarticle-search-error' ).text() }}
					</span>
					<cdx-button
						class="ext-articleguidance-inline-error-retry"
						weight="quiet"
						action="progressive"
						@click="handleRetry"
					>
						{{ $i18n( 'articleguidance-specialnewarticle-search-retry' ).text() }}
					</cdx-button>
				</div>

				<!-- Results list -->
				<template v-if="showResults">
					<div class="ext-articleguidance-results-heading">
						{{
							$i18n( 'articleguidance-specialnewarticle-results-heading' ).text()
						}}
					</div>
					<p class="ext-articleguidance-results-description">
						{{
							$i18n( 'articleguidance-specialnewarticle-results-description' ).text()
						}}
					</p>
					<p
						v-if="hasFallbackLabels"
						class="ext-articleguidance-language-fallback-notice"
					>
						{{
							$i18n(
								'articleguidance-specialnewarticle-language-fallback-notice'
							).text()
						}}
					</p>
					<div class="ext-articleguidance-results-list">
						<article-card
							v-for="result in visibleResults"
							:key="result.id"
							:title="result.label"
							:description="result.description"
							:thumbnail="result.thumbnail"
							:interactive="true"
							@click="handleSelect( result )"
						>
						</article-card>
						<article-card
							:title="skipSelectionTitle"
							:description="skipSelectionDescription"
							:icon="cdxIconNext"
							:interactive="true"
							class="ext-articleguidance-skip-selection"
							@click="handleSkipSelection"
						>
						</article-card>
					</div>
				</template>

				<!-- No results -->
				<p v-if="showNoResults" class="ext-articleguidance-search-first-to-write">
					{{
						$i18n(
							'articleguidance-specialnewarticle-first-to-write',
							validQuery
						).text()
					}}
				</p>
			</div>

			<!-- Footer: continue without a subject and (for experienced editors) skip guidance -->
			<div
				v-if="showContinue || showSkipGuidance"
				class="ext-articleguidance-search-footer"
			>
				<div
					v-if="showContinue"
					class="ext-articleguidance-search-continue"
				>
					<cdx-button
						weight="primary"
						action="progressive"
						@click="handleContinue"
					>
						{{ $i18n( 'articleguidance-specialnewarticle-continue' ).text() }}
					</cdx-button>
				</div>

				<!-- Skip guidance (experienced editors only) -->
				<div
					v-if="showSkipGuidance"
					class="ext-articleguidance-skip-guidance"
				>
					<a
						class="ext-articleguidance-skip-guidance-info"
						href="https://www.mediawiki.org/wiki/Article_guidance"
						target="_blank"
						rel="noopener"
						:aria-label="$i18n(
							'articleguidance-specialnewarticle-skip-guidance-info-label'
						).text()"
					>
						<cdx-icon
							class="ext-articleguidance-skip-guidance-icon"
							:icon="cdxIconInfo"
						></cdx-icon>
					</a>
					<span class="ext-articleguidance-skip-guidance-prefix">
						{{
							$i18n( 'articleguidance-specialnewarticle-skip-guidance-prefix' ).text()
						}}
					</span>
					<a
						class="ext-articleguidance-skip-guidance-link"
						:href="skipGuidanceUrl"
						@click="handleSkipGuidance"
					>{{
						$i18n( 'articleguidance-specialnewarticle-skip-guidance-link' ).text()
					}}</a>
				</div>
			</div>
		</template>
	</step>
</template>

<script>
const { defineComponent, ref, onMounted, computed, watch, nextTick } = require( 'vue' );
const { storeToRefs } = require( 'pinia' );
const { CdxTextInput, CdxButton, CdxIcon, CdxProgressIndicator, CdxMessage } = require( '../codex.js' );
const { cdxIconInfo, cdxIconNext } = require( '../icons.json' );
const useSearchDelayed = require( '../composables/useSearchDelayed.js' );
const useArticleGuidanceStore = require( '../stores/useArticleGuidanceStore.js' );
const { getEditArticleUrl } = require( '../utils/articleUrl.js' );
const { outlineEventContext } = require( '../utils/outlineSelection.js' );
const instrument = require( '../logging/instrument.js' );
const { scrollToTop } = require( '../utils/scroll.js' );
const useTitleValidation = require( '../composables/useTitleValidation.js' );
const Step = require( './Step.vue' );
const ArticleCard = require( './ArticleCard.vue' );
const Outlines = require( './Outlines.vue' );

module.exports = defineComponent( {
	name: 'SearchStep',
	components: {
		CdxTextInput,
		CdxButton,
		CdxIcon,
		CdxProgressIndicator,
		CdxMessage,
		Step,
		ArticleCard,
		Outlines
	},
	setup() {
		const selectedLanguage = ref( mw.config.get( 'wgUserLanguage' ) );

		const store = useArticleGuidanceStore();
		const {
			searchQuery, showOutlines, genericOutline, hasTypesToBrowse, selectionPending,
			selectionError, selectedResult, outlinesLoading, outlinesError
		} = storeToRefs( store );

		const searchInput = ref( null );

		const {
			invalidTitle,
			invalidTitleErrorText,
			validTitle: validQuery
		} = useTitleValidation( searchQuery );

		// Initialize search composable with validated query
		const {
			results, loading, error, performSearch, isDelayed
		} = useSearchDelayed( validQuery, selectedLanguage );

		// The loading message based on the delay state.
		const checkingMessage = computed( () => isDelayed.value ?
			mw.msg( 'articleguidance-specialnewarticle-checking-subject-delayed' ) :
			mw.msg( 'articleguidance-specialnewarticle-identifying-subject' ) );

		onMounted( () => {
			// The search step shows the outlines error
			store.loadOutlines().catch( () => {} );
			if ( validQuery.value && validQuery.value.trim().length >= 1 ) {
				performSearch( validQuery.value, 'mount' );
			} else if ( searchInput.value ) {
				searchInput.value.focus();
			}
		} );

		const MAX_TOTAL = 8;

		const visibleResults = computed( () => results.value.slice( 0, MAX_TOTAL ) );

		// A change to the query dismisses the outlines and the selection error
		watch( searchQuery, () => {
			selectionError.value = false;
			if ( showOutlines.value ) {
				store.hideOutlines();
			}
		} );

		// Set when the user leaves the outlines to edit the title
		let focusOnReturn = false;

		watch( showOutlines, ( visible ) => {
			if ( !visible ) {
				// Scroll after the results list has re-rendered (it is hidden
				// while outlines are shown via v-if), so the list lands at the top.
				nextTick( () => {
					scrollToTop();
					if ( focusOnReturn && searchInput.value ) {
						searchInput.value.focus();
					}
					focusOnReturn = false;
				} );
			}
		} );

		const matchingMessage = computed( () => mw.msg(
			'articleguidance-specialnewarticle-matching-outline',
			selectedResult.value ? selectedResult.value.label : validQuery.value
		) );

		// Handle result selection
		const handleSelect = ( result ) => {
			// Ignore clicks while a previous selection is pending
			if ( selectionPending.value ) {
				return;
			}
			instrument.logSelectSuggestedTopic( result.id );
			store.selectArticle( result );
		};

		const continueWithGeneric = ( trigger ) => {
			instrument.logContinueWithGeneric(
				outlineEventContext( genericOutline.value, null ),
				trigger
			);
			store.selectOutline( genericOutline.value );
		};

		// With no types to browse, the panel would only offer the generic
		// outline, so the button continues with it directly (T437432)
		const handleContinue = () => {
			if ( hasTypesToBrowse.value ) {
				store.browseOutlines();
			} else {
				continueWithGeneric( error.value ? 'search_error' : 'no_results' );
			}
		};

		const skipSelectionTitle = computed( () => mw.msg( hasTypesToBrowse.value ?
			'articleguidance-specialnewarticle-skip-selection-topics' :
			'articleguidance-specialnewarticle-skip-selection'
		) );

		const skipSelectionDescription = computed( () => mw.msg( hasTypesToBrowse.value ?
			'articleguidance-specialnewarticle-skip-selection-topics-description' :
			'articleguidance-specialnewarticle-skip-selection-description'
		) );

		// With types, skipping the subject opens the type list (T444788)
		const handleSkipSelection = () => {
			if ( hasTypesToBrowse.value ) {
				store.browseOutlines();
			} else {
				continueWithGeneric( 'skip_selection' );
			}
		};

		// Handle going back from outlines
		const handleHideOutlines = () => {
			store.hideOutlines();
		};

		// The outlines close on popstate, so the watcher above sets the focus
		const handleEditTitle = () => {
			focusOnReturn = true;
			store.hideOutlines();
		};

		// Handle retrying after a search error or an outlines load error
		const handleRetry = () => {
			selectionError.value = false;
			store.loadOutlines().catch( () => {} );
			performSearch( validQuery.value );
		};

		// URL for the skip-guidance link; recomputed when the title changes
		const skipGuidanceUrl = computed( () => getEditArticleUrl( validQuery.value ) );

		// Log the skip event; the link's href handles navigation
		const handleSkipGuidance = () => {
			instrument.logSkipGuidance( validQuery.value );
		};

		// Only experienced editors are offered the skip-guidance bypass
		const isExperiencedEditor = computed( () => {
			const threshold = mw.config.get( 'wgArticleGuidanceJuniorEditorThreshold' );
			return ( mw.config.get( 'wgUserEditCount' ) || 0 ) >= threshold;
		} );

		// Show the skip-guidance strip once a valid title has been entered,
		// regardless of whether the search is still in progress
		const showSkipGuidance = computed(
			() => isExperiencedEditor.value &&
				!!validQuery.value &&
				validQuery.value.trim().length >= 1
		);

		const hasFallbackLabels = computed(
			() => visibleResults.value.some( ( r ) => r.labelFallback )
		);

		// The outlines decide where the user continues, so the results wait for them.
		// The generic outline is set only when the outlines are loaded.
		const outlinesReady = computed( () => !!genericOutline.value );

		const isLoading = computed(
			() => loading.value || ( !!validQuery.value && outlinesLoading.value )
		);

		const showError = computed(
			() => error.value || selectionError.value ||
				( !!validQuery.value && !!outlinesError.value )
		);

		// Show Wikidata results even when a title already exists
		const showResults = computed(
			() => !isLoading.value && outlinesReady.value &&
				!!validQuery.value && results.value.length > 0
		);

		const showNoResults = computed(
			() => !isLoading.value && outlinesReady.value &&
				!!validQuery.value &&
				results.value.length === 0 &&
				!error.value
		);

		// After a search error, the user can still continue without a subject
		const showContinue = computed(
			() => showNoResults.value ||
				( !!error.value && !isLoading.value && outlinesReady.value )
		);

		// Return everything you want to expose to the template
		return {
			searchInput,
			searchQuery,
			validQuery,
			showOutlines,
			selectionPending,
			matchingMessage,
			isLoading,
			showError,
			invalidTitle,
			invalidTitleErrorText,
			visibleResults,
			hasFallbackLabels,
			handleSelect,
			handleContinue,
			handleSkipSelection,
			skipSelectionTitle,
			skipSelectionDescription,
			handleHideOutlines,
			handleEditTitle,
			handleRetry,
			handleSkipGuidance,
			skipGuidanceUrl,
			showResults,
			showNoResults,
			showContinue,
			showSkipGuidance,
			cdxIconInfo,
			cdxIconNext,
			checkingMessage
		};
	}
} );
</script>

<style lang="less">
@import 'mediawiki.skin.variables.less';

.ext-articleguidance-search-invalid-title {
	margin-top: @spacing-50;
}

// Mobile: the results scroll behind the search bar
.ext-articleguidance-search-bar {
	position: sticky;
	top: 0;
	z-index: 1;
	padding-bottom: @spacing-25;
	background-color: @background-color-base;
}

.ext-articleguidance-search-input {
	width: 100%;
	font-family: 'Linux Libertine', 'Georgia', 'Times', serif;

	.cdx-text-input {
		&__input {
			font-size: @font-size-x-large;
			line-height: @line-height-x-large;
			caret-color: @color-progressive;

			&,
			&:focus,
			&:hover {
				outline: 0;
				box-shadow: none;
				border-top: 0;
				border-left: 0;
				border-right: 0;
				border-bottom: 1px solid @border-color-base;
			}

			&:focus,
			&:focus-visible {
				border-bottom: 2px solid @color-progressive;
			}

			&::placeholder {
				color: @color-subtle;
				opacity: 0.5;
			}
		}
	}
}

.ext-articleguidance-search-step {
	.ext-articleguidance-step-content {
		display: flex;
		flex-direction: column;
	}
}

.ext-articleguidance-results {
	margin-top: 16px;
	flex-grow: 1;
}

.ext-articleguidance-inline-error {
	display: inline-flex;
	align-items: baseline;
	gap: @spacing-25;
	margin-bottom: @spacing-50;
}

.ext-articleguidance-inline-error-message {
	color: @color-subtle;
	font-size: @font-size-medium;
	font-weight: @font-weight-normal;
}

.ext-articleguidance-inline-error-retry {
	padding: 0;
	min-height: auto;
	font-weight: @font-weight-normal;
}

.ext-articleguidance-results-list {
	display: grid;
	grid-template-columns: repeat( auto-fit, minmax( 280px, 1fr ) );
	gap: 12px;
}

.ext-articleguidance-results-heading {
	margin: 0 0 8px 0;
	font-weight: @font-weight-bold;
	font-size: @font-size-large;
}

.ext-articleguidance-results-description {
	margin: 0 0 12px 0;
	color: @color-base;
}

.ext-articleguidance-search-first-to-write {
	margin: 0;
	font-weight: @font-weight-bold;
	text-align: center;
}

.ext-articleguidance-search-footer {
	margin-top: 24px;
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.ext-articleguidance-search-continue {
	display: flex;
	justify-content: center;

	.cdx-button {
		width: 100%;
		max-width: 400px;
	}
}

// Mobile: subtle full-bleed strip flush with the bottom of the panel so it
// reads as connected to the MediaWiki page footer. The negative margins break
// out of the step body's padding (see Step.vue).
.ext-articleguidance-skip-guidance {
	display: flex;
	align-items: center;
	gap: 4px;
	margin: 0 calc( -1 * clamp( 16px, 3vw, 32px ) ) calc( -1 * clamp( 16px, 3vw, 32px ) );
	padding: 12px clamp( 16px, 3vw, 32px );
	background-color: @background-color-neutral-subtle;
	border-top: 1px solid @border-color-subtle;
	font-size: @font-size-small;
}

.ext-articleguidance-skip-guidance-info {
	display: inline-flex;
	color: @color-subtle;
	text-decoration: none;

	&:hover,
	&:focus {
		color: @color-base;
	}
}

.ext-articleguidance-skip-guidance-icon {
	color: inherit;
}

.ext-articleguidance-skip-guidance-prefix {
	color: @color-base;
}

.ext-articleguidance-skip-guidance-link {
	.cdx-mixin-link();
}

@media only screen and ( min-width: @min-width-breakpoint-desktop ) {
	// Desktop view only — Minerva (mobile view) keeps the mobile layout even
	// on wide screens.
	body:not( .skin-minerva ) {
		.ext-articleguidance-search-bar {
			position: static;
		}

		.ext-articleguidance-results-list {
			grid-template-columns: 1fr;
		}

		.ext-articleguidance-search-first-to-write {
			text-align: start;
		}

		.ext-articleguidance-search-continue .cdx-button {
			width: auto;
		}

		// Desktop: continue and skip share a row, with skip aligned to the right.
		.ext-articleguidance-search-footer {
			flex-direction: row;
			align-items: center;
		}

		.ext-articleguidance-skip-guidance {
			margin: 0 0 0 auto;
			padding: 0;
			background-color: transparent;
			border-top: 0;
		}
	}
}
</style>
