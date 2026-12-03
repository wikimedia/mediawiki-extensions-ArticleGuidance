<template>
	<step
		step-name="sources"
		:title="$i18n( 'articleguidance-specialnewarticle-title' ).text()"
		:show-back="true"
		@back="handleBack"
	>
		<article-info></article-info>

		<div class="ext-articleguidance-sources-layout">
			<!-- Left column: form + actions -->
			<div class="ext-articleguidance-sources-main">
				<h3 class="ext-articleguidance-sources-heading">
					{{ $i18n( 'articleguidance-sources-title' ).text() }}
					<span
						v-if="isMandatory"
						class="ext-articleguidance-sources-required-indicator"
					>*</span>
				</h3>
				<p class="ext-articleguidance-sources-subtitle">
					{{ $i18n( 'articleguidance-sources-subtitle' ).text() }}
				</p>

				<!-- URL input field -->
				<div
					class="ext-articleguidance-url-input-wrapper"
					:class="{ 'ext-articleguidance-url-input-wrapper--error': errorMessage }"
				>
					<cdx-text-input
						ref="urlInput"
						v-model="currentUrl"
						:disabled="checking"
						:status="errorMessage ? 'error' : 'default'"
						:clearable="true"
						class="ext-articleguidance-url-input"
						@keyup.enter="handleVerifyUrl"
						@paste="handlePaste"
					>
					</cdx-text-input>
					<cdx-button
						:disabled="!currentUrl.trim() || checking"
						:aria-label="$i18n( 'articleguidance-sources-add-source' ).text()"
						class="ext-articleguidance-add-source-button"
						@click="handleVerifyUrl"
					>
						<cdx-icon :icon="cdxIconAdd"></cdx-icon>
						<span class="ext-articleguidance-add-source-label">{{
							$i18n( 'articleguidance-sources-add-source' ).text()
						}}</span>
					</cdx-button>
				</div>

				<!-- Inline error: not found, duplicate or not accepted -->
				<cdx-message
					v-if="errorMessage"
					type="error"
					:inline="true"
					class="ext-articleguidance-sources-error"
				>
					{{ errorMessage }}
				</cdx-message>

				<!-- Checking state -->
				<div v-if="checking" class="ext-articleguidance-checking">
					<cdx-progress-indicator show-label>
						{{ $i18n( 'articleguidance-specialnewarticle-checking' ).text() }}
					</cdx-progress-indicator>
				</div>

				<!-- Added sources -->
				<ul v-if="verifiedSources.length" class="ext-articleguidance-sources-list">
					<li
						v-for="( source, index ) in verifiedSources"
						:key="source.url"
						class="ext-articleguidance-source"
					>
						<cdx-icon
							:icon="getSourceIcon( source )"
							class="ext-articleguidance-source-icon"
						></cdx-icon>
						<div class="ext-articleguidance-source-body">
							<!-- eslint-disable vue/no-v-html -->
							<div
								v-if="source.citationHtml"
								class="ext-articleguidance-source-citation"
								v-html="source.citationHtml"
							></div>
							<!-- eslint-enable vue/no-v-html -->
							<template v-else>
								<a
									v-if="source.domain"
									:href="source.url"
									target="_blank"
									class="ext-articleguidance-source-domain"
								>{{ source.domain }}</a>
								<p v-else class="ext-articleguidance-source-domain">
									{{ source.url }}
								</p>
								<p v-if="source.title" class="ext-articleguidance-source-title">
									{{ source.title }}
								</p>
							</template>
							<cdx-message
								v-if="source.classification === 'rarely-accepted'"
								type="warning"
								:inline="true"
								class="ext-articleguidance-source-warning"
							>
								{{ rarelyAcceptedMessage }}
							</cdx-message>
						</div>
						<cdx-button
							weight="quiet"
							:aria-label="$i18n( 'articleguidance-sources-remove-source' ).text()"
							:title="$i18n( 'articleguidance-sources-remove-source' ).text()"
							class="ext-articleguidance-source-remove"
							@click="removeSource( index )"
						>
							<cdx-icon :icon="cdxIconTrash"></cdx-icon>
						</cdx-button>
					</li>
				</ul>

				<!-- Tips accordion (mobile only, hidden on desktop) -->
				<cdx-accordion
					v-if="hasTips"
					v-model="tipsOpen"
					class="ext-articleguidance-tips-accordion"
					separation="outline"
				>
					<template #title>
						{{ tipsTitle }}
					</template>
					<source-tips
						:recommended="recommendedSources"
						:discouraged="discouragedSources"
					></source-tips>
				</cdx-accordion>

				<!-- Actions -->
				<div class="ext-articleguidance-sources-actions">
					<div class="ext-articleguidance-sources-helper">
						{{ helperText }}
					</div>
					<div class="ext-articleguidance-sources-actions-right">
						<cdx-button
							class="ext-articleguidance-sources-back-btn"
							weight="quiet"
							@click="handleBack"
						>
							{{ $i18n( 'articleguidance-navigation-back' ).text() }}
						</cdx-button>
						<cdx-button
							weight="primary"
							action="progressive"
							:disabled="!canContinue"
							@click="handleContinue"
						>
							{{ continueLabel }}
						</cdx-button>
					</div>
				</div>
			</div>

			<!-- Right column: static tips block (desktop only) -->
			<div v-if="hasTips" class="ext-articleguidance-sources-tips-static">
				<h4 class="ext-articleguidance-sources-tips-header">
					{{ tipsTitle }}
				</h4>
				<source-tips
					class="ext-articleguidance-sources-tips-body"
					:recommended="recommendedSources"
					:discouraged="discouragedSources"
				></source-tips>
			</div>
		</div>
	</step>
</template>

<script>
const { defineComponent, onMounted, ref, watch, nextTick, computed } = require( 'vue' );
const { storeToRefs } = require( 'pinia' );
const {
	CdxAccordion, CdxButton, CdxIcon, CdxMessage,
	CdxProgressIndicator, CdxTextInput
} = require( '../codex.js' );
const {
	cdxIconAdd, cdxIconBook, cdxIconBrowser, cdxIconJournal, cdxIconNewspaper,
	cdxIconReference, cdxIconTrash
} = require( '../icons.json' );
const useArticleGuidanceStore = require( '../stores/useArticleGuidanceStore.js' );
const {
	getSourceKind, hasDuplicateIdentifier, isDuplicate, isReferenceCode, isValidUrl, withScheme
} = require( '../utils/sources.js' );

const SOURCE_ICONS = {
	book: cdxIconBook,
	journal: cdxIconJournal,
	news: cdxIconNewspaper,
	website: cdxIconBrowser,
	other: cdxIconReference
};
const { getOutlineLookupQId } = require( '../utils/outlineSelection.js' );
const { validateSource } = require( '../api/Sources.js' );
const { fetchFormattedCitation, getCitoidTypeMap } = require( '../api/Citoid.js' );
const instrument = require( '../logging/instrument.js' );
const ArticleInfo = require( './ArticleInfo.vue' );
const SourceTips = require( './SourceTips.vue' );
const Step = require( './Step.vue' );

module.exports = defineComponent( {
	name: 'SourcesStep',
	components: {
		ArticleInfo,
		CdxAccordion,
		CdxButton,
		CdxIcon,
		CdxMessage,
		CdxProgressIndicator,
		CdxTextInput,
		SourceTips,
		Step
	},
	setup() {
		const store = useArticleGuidanceStore();
		const {
			selectedOutline, isGenericOutlineSelected, minRequiredSources, hasInstructions
		} = storeToRefs( store );

		onMounted( () => {
			instrument.logSourcesShown();
			// Load the type map now so that the first source does not wait for it
			getCitoidTypeMap();
		} );
		const recommendedSources = computed(
			() => selectedOutline.value.recommendedSources.info || []
		);

		const discouragedSources = computed(
			() => selectedOutline.value.discouragedSources.info || []
		);
		const hasTips = computed(
			() => recommendedSources.value.length > 0 || discouragedSources.value.length > 0
		);
		// The generic outline is not a type of article, so its label does not
		// fit "Tips for $1 articles"
		const tipsTitle = computed( () => isGenericOutlineSelected.value ?
			mw.message( 'articleguidance-sources-tips-title-generic' ).text() :
			mw.message( 'articleguidance-sources-tips-title', selectedOutline.value.label ).text()
		);

		// Ref for the URL text input component
		const urlInput = ref( null );
		// Current URL being entered
		const currentUrl = ref( '' );
		// Whether we are currently checking a URL
		const checking = ref( false );
		// Inline validation error (invalid URL or duplicate)
		const validationError = ref( null );
		// Whether the last source was refused: the outline discourages it, the wiki
		// blocks it, or the reference-risk model refuses its website
		const refused = ref( false );
		// Tips accordion open state: collapsed until a source is not accepted, or
		// added with a warning
		const tipsOpen = ref( false );

		const errorMessage = computed( () => {
			if ( validationError.value ) {
				return validationError.value;
			}
			if ( !refused.value ) {
				return null;
			}
			return isGenericOutlineSelected.value ?
				mw.message( 'articleguidance-sources-not-accepted-generic' ).text() :
				mw.message( 'articleguidance-sources-not-accepted', selectedOutline.value.label ).text();
		} );

		// Show the tips when a source is not accepted, so the editor sees what is
		watch( refused, ( isRefused ) => {
			if ( isRefused ) {
				tipsOpen.value = true;
			}
		} );

		// Clear the refusal when the user changes the input
		watch( currentUrl, () => {
			refused.value = false;
		} );

		// The reference-risk model rates the website low, but not so low that the source
		// is refused. It is added, with a warning that points to the tips.
		const rarelyAcceptedMessage = computed( () => isGenericOutlineSelected.value ?
			mw.message( 'articleguidance-sources-rarely-accepted-generic' ).text() :
			mw.message( 'articleguidance-sources-rarely-accepted', selectedOutline.value.label ).text()
		);

		/**
		 * @param {Object} source An added source
		 * @return {Object} Codex icon
		 */
		const getSourceIcon = ( source ) => SOURCE_ICONS[
			getSourceKind( source.itemType || null, !!source.domain )
		];

		// Initialize from store so back-navigation preserves entered sources
		const verifiedSources = ref( store.references.slice() );

		// Keep store in sync as sources are added/removed
		watch( verifiedSources, ( sources ) => {
			store.setReferences( sources );
		}, { deep: true } );

		/**
		 * Verify and add the current input.
		 * A URL gets a community signal from the API. Citoid formats every
		 * source, and is the only check for input that is not a URL, such as
		 * an ISBN or DOI.
		 */
		const handleVerifyUrl = async () => {
			const url = currentUrl.value.trim();
			if ( !url ) {
				return;
			}

			// Clear any previous validation error
			validationError.value = null;

			// Inline validation: duplicate
			if ( isDuplicate( url, verifiedSources.value ) ) {
				validationError.value = mw.message( 'articleguidance-sources-duplicate' ).text();
				return;
			}

			const isUrl = isValidUrl( url );
			if ( !isUrl && !isReferenceCode( url ) ) {
				validationError.value = mw.message( 'articleguidance-sources-not-found' ).text();
				return;
			}

			checking.value = true;

			try {
				const [ result, citation ] = await Promise.all( [
					isUrl ? validateSource(
						url,
						null,
						// '*' for the generic outline, which the endpoint resolves
						// to the same outline. Its source lists apply like any
						// other outline's. null only when no outline is selected.
						getOutlineLookupQId( selectedOutline.value )
					) : { domain: null, classification: 'neutral', title: null },
					fetchFormattedCitation( url )
				] );
				if ( !isUrl && !citation ) {
					validationError.value = mw.message( 'articleguidance-sources-not-found' ).text();
					return;
				}
				// The same work in a different form, such as an ISBN-10 and an ISBN-13
				const identifiers = citation ? citation.identifiers : [];
				if ( hasDuplicateIdentifier( identifiers, verifiedSources.value ) ) {
					validationError.value = mw.message( 'articleguidance-sources-duplicate' ).text();
					return;
				}
				const mandatory = minRequiredSources.value > 0;
				const itemType = citation && citation.itemType;
				if ( [ 'spam', 'discouraged', 'risky' ].includes( result.classification ) ) {
					instrument.logAddSource(
						false, url, result.domain, result.classification, mandatory, itemType
					);
					refused.value = true;
					if ( urlInput.value ) {
						urlInput.value.blur();
					}
				} else {
					instrument.logAddSource(
						true, url, result.domain, result.classification, mandatory, itemType
					);
					currentUrl.value = '';
					verifiedSources.value.push( {
						// A bare domain needs a scheme, or the link goes to a page on the wiki
						url: isUrl ? withScheme( url ) : url,
						domain: result.domain,
						classification: result.classification || 'neutral',
						title: result.title,
						wikitext: citation && citation.wikitext,
						citationHtml: citation && citation.html,
						itemType,
						identifiers
					} );
					// Show the tips with the warning, as for a refused source
					if ( result.classification === 'rarely-accepted' ) {
						tipsOpen.value = true;
					}
				}
			} catch ( e ) {
				validationError.value = mw.message( 'articleguidance-sources-check-failed' ).text();
			} finally {
				checking.value = false;
			}
		};

		/**
		 * Handle paste event — read pasted text directly from clipboard data
		 * and trigger verification after the input value updates.
		 *
		 * @param {ClipboardEvent} event - The paste event
		 */
		const handlePaste = ( event ) => {
			const pastedText = event.clipboardData && event.clipboardData.getData( 'text' );
			if ( pastedText && pastedText.trim() ) {
				event.preventDefault();
				currentUrl.value = pastedText.trim();
				nextTick( () => {
					handleVerifyUrl();
				} );
			}
		};

		/**
		 * Remove a source from the verified list
		 *
		 * @param {number} index - Index of the source to remove
		 */
		const removeSource = ( index ) => {
			verifiedSources.value.splice( index, 1 );
		};

		const isMandatory = computed(
			() => minRequiredSources.value > 0
		);

		const canContinue = computed(
			() => verifiedSources.value.length >= minRequiredSources.value
		);

		// When the outline has no guidance, the instructions step is skipped and
		// this becomes the final step, so the button leads straight to writing.
		const continueLabel = computed( () => hasInstructions.value ?
			mw.message( 'articleguidance-sources-continue' ).text() :
			mw.message( 'articleguidance-instructions-start-writing' ).text()
		);

		const helperText = computed( () => {
			if ( !isMandatory.value ) {
				return mw.message( 'articleguidance-sources-helper' ).text();
			}
			if ( verifiedSources.value.length === 0 ) {
				if ( isGenericOutlineSelected.value ) {
					return mw.message(
						'articleguidance-sources-helper-required-generic', minRequiredSources.value
					).text();
				}
				const label = selectedOutline.value && selectedOutline.value.label || '';
				return mw.message(
					'articleguidance-sources-helper-required', label, minRequiredSources.value
				).text();
			}
			if ( verifiedSources.value.length < minRequiredSources.value ) {
				return mw.message(
					'articleguidance-sources-helper-progress',
					verifiedSources.value.length,
					minRequiredSources.value
				).text();
			}
			return mw.message( 'articleguidance-sources-helper' ).text();
		} );

		const handleContinue = () => {
			store.confirmSources();
		};

		const handleBack = () => {
			store.goBack();
		};

		return {
			urlInput,
			currentUrl,
			checking,
			isMandatory,
			canContinue,
			continueLabel,
			helperText,
			errorMessage,
			rarelyAcceptedMessage,
			getSourceIcon,
			verifiedSources,
			handleVerifyUrl,
			handlePaste,
			removeSource,
			handleContinue,
			handleBack,
			cdxIconAdd,
			cdxIconTrash,
			tipsOpen,
			recommendedSources,
			discouragedSources,
			hasTips,
			tipsTitle
		};
	}
} );
</script>

<style lang="less">
@import 'mediawiki.skin.variables.less';

.ext-articleguidance-sources-heading {
	font-size: @font-size-x-large;
	font-weight: @font-weight-bold;
	margin: 0 0 4px 0;
	color: @color-base;
	border: 0;

	.ext-articleguidance-sources-required-indicator {
		color: @color-error;
	}
}

.ext-articleguidance-sources-subtitle {
	margin: 0 0 16px 0;
	color: @color-subtle;
}

.ext-articleguidance-url-input-wrapper {
	display: flex;
	flex-direction: row;
	margin-bottom: 4px;
	border: @border-width-base @border-style-base @border-color-base;
	border-radius: @border-radius-base;
	background-color: @background-color-base;

	&:focus-within {
		border-color: @color-progressive;
	}

	&--error,
	&--error:focus-within {
		border-color: @border-color-error;
	}

	.ext-articleguidance-url-input {
		flex: 1;
		min-width: 0;

		.cdx-text-input__input {
			border: 0;
			border-radius: 0;
			background: transparent;

			&:focus {
				outline: 0;
				box-shadow: none;
			}
		}
	}

	.ext-articleguidance-add-source-button {
		flex-shrink: 0;
		border: 0;
		border-inline-start: @border-width-base @border-style-base @border-color-base;
		border-radius: 0 @border-radius-base @border-radius-base 0;
		background-color: @background-color-neutral-subtle;

		&:hover:not( :disabled ) {
			background-color: @background-color-interactive;
		}

		&:disabled {
			background-color: @background-color-neutral-subtle;
		}
	}
}

// Mobile keeps an icon-only add button; the text label is revealed on desktop.
.ext-articleguidance-add-source-label {
	display: none;
}

.ext-articleguidance-sources-error {
	margin: 4px 0 12px;
}

.ext-articleguidance-checking {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 12px 0;
	color: @color-subtle;
	font-size: @font-size-small;
}

.ext-articleguidance-sources-list {
	margin: 12px 0 0;
	padding: 0;
	list-style: none;
}

.ext-articleguidance-source {
	display: flex;
	align-items: flex-start;
	gap: 12px;
	margin: 0;
	padding: 12px 0;
	border-bottom: @border-width-base @border-style-base @border-color-subtle;
	list-style: none;

	.ext-articleguidance-source-icon {
		flex-shrink: 0;
		color: @color-base;
	}

	.ext-articleguidance-source-body {
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;

		p {
			margin: 0;
		}
	}

	.ext-articleguidance-source-title {
		color: @color-subtle;
	}

	.ext-articleguidance-source-warning {
		margin-top: 8px;
		padding-top: 8px;
		border-top: @border-width-base @border-style-base @border-color-subtle;

		// Codex keeps the text of an inline warning in the base color
		.cdx-message__content {
			color: @color-warning;
		}
	}

	.ext-articleguidance-source-remove {
		flex-shrink: 0;
		// The design centers the button in the row, also next to a warning
		align-self: center;
	}
}

// The Codex class makes the margin win over the Codex rule for an outlined accordion,
// whichever stylesheet loads last
.ext-articleguidance-tips-accordion.cdx-accordion {
	margin-top: 16px;

	// Long tips scroll inside the accordion, so the actions stay close
	.cdx-accordion__content {
		max-height: 50vh;
		overflow-y: auto;
	}
}

.ext-articleguidance-sources-actions {
	display: flex;
	// Mobile: button on top, helper text centered below it.
	flex-direction: column-reverse;
	margin-top: 32px;
	padding-top: 16px;
	gap: 8px;
	border-top: @border-width-base @border-style-base @border-color-subtle;
}

.ext-articleguidance-sources-actions-right {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
	width: 100%;

	.cdx-button {
		width: 100%;
		max-width: 400px;
	}
}

.ext-articleguidance-sources-actions-right > .ext-articleguidance-sources-back-btn {
	display: none;
}

.ext-articleguidance-sources-helper {
	color: @color-placeholder;
	font-size: @font-size-small;
	text-align: center;
}

.ext-articleguidance-sources-tips-static {
	display: none;
}

// Nested to win over the skin's heading spacing, e.g. Vector's `.vector-body h4`
.ext-articleguidance-sources-tips-static .ext-articleguidance-sources-tips-header {
	margin: 0;
	padding: 12px 16px;
	border-bottom: @border-width-base @border-style-base @border-color-subtle;
	font-size: inherit;
	font-weight: @font-weight-bold;
	color: @color-base;
}

.ext-articleguidance-sources-tips-body {
	padding: 16px;
	overflow-y: auto;
}

@media screen and ( min-width: @min-width-breakpoint-desktop ) {
	// Desktop view only — Minerva (mobile view) keeps the mobile layout even
	// on wide screens.
	body:not( .skin-minerva ) {
		.ext-articleguidance-sources-layout {
			display: grid;
			// Main column flexes; the tips box is capped so it doesn't sprawl.
			grid-template-columns: minmax( 0, 1fr ) minmax( 0, 22em );
			gap: 32px;
			align-items: start;
		}

		// Desktop tips render as an enclosed, bordered box (no accordion). The box
		// is never taller than the window: long tips scroll inside it.
		.ext-articleguidance-sources-tips-static {
			display: flex;
			flex-direction: column;
			max-height: calc( 100vh - 32px );
			border: @border-width-base @border-style-base @border-color-subtle;
			border-radius: @border-radius-base;
		}

		.ext-articleguidance-tips-accordion {
			display: none;
		}

		// Desktop has no divider above the Back/Continue row.
		.ext-articleguidance-sources-actions {
			flex-direction: row;
			justify-content: space-between;
			align-items: center;
			padding-top: 0;
			border-top: 0;
		}

		// Separate the add button from the input: each gets its own border,
		// and the button shows its "Add source" text label.
		.ext-articleguidance-url-input-wrapper {
			border: 0;
			background-color: transparent;
			gap: 8px;

			.ext-articleguidance-url-input {
				border: @border-width-base @border-style-base @border-color-base;
				border-radius: @border-radius-base;
				background-color: @background-color-base;

				&:focus-within {
					border-color: @color-progressive;
				}
			}

			.ext-articleguidance-add-source-button {
				border: @border-width-base @border-style-base @border-color-base;
				border-radius: @border-radius-base;
			}
		}

		.ext-articleguidance-url-input-wrapper--error .ext-articleguidance-url-input,
		.ext-articleguidance-url-input-wrapper--error .ext-articleguidance-url-input:focus-within {
			border-color: @border-color-error;
		}

		.ext-articleguidance-add-source-label {
			display: inline;
		}

		.ext-articleguidance-sources-actions-right {
			flex-direction: row;
			width: auto;

			.cdx-button {
				width: auto;
				max-width: none;
			}
		}

		.ext-articleguidance-sources-back-btn {
			display: inline-flex;
		}

		// Desktop: helper sits inline to the left of the buttons, not centered.
		.ext-articleguidance-sources-helper {
			text-align: start;
		}
	}
}
</style>
