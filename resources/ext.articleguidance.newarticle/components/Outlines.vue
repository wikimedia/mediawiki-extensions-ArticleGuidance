<template>
	<div class="ext-articleguidance-outlines-panel">
		<div class="ext-articleguidance-outlines-header">
			<h2 class="ext-articleguidance-article-title">
				{{ trimmedQuery }}
			</h2>
			<cdx-button
				weight="quiet"
				:aria-label="$i18n( 'articleguidance-updatetitle-edit-label' ).text()"
				@click="handleEditTitle"
			>
				<cdx-icon :icon="cdxIconEdit"></cdx-icon>
			</cdx-button>
		</div>

		<p class="ext-articleguidance-outlines-intro">
			{{ $i18n( 'articleguidance-specialnewarticle-outlines-intro' ).text() }}
		</p>

		<!-- Loading state -->
		<state-message v-if="loading">
			{{ $i18n( 'articleguidance-specialnewarticle-loading' ).text() }}
		</state-message>

		<!-- Error state -->
		<cdx-message
			v-if="error"
			type="error"
			class="ext-articleguidance-error">
			{{ $i18n( 'articleguidance-specialnewarticle-outlines-error' ).text() }}
		</cdx-message>

		<template v-if="!loading && outlinesList.length > 0">
			<cdx-text-input
				ref="filterInput"
				v-model="filterQuery"
				input-type="search"
				:start-icon="cdxIconSearch"
				:clearable="true"
				:placeholder="$i18n(
					'articleguidance-specialnewarticle-outlines-filter-placeholder'
				).text()"
				class="ext-articleguidance-outlines-filter"
			>
			</cdx-text-input>

			<ul class="ext-articleguidance-outlines-list">
				<li
					v-for="outlineItem in filteredOutlines"
					:key="outlineItem.title"
					class="ext-articleguidance-outlines-item"
				>
					<div class="ext-articleguidance-outlines-item-row">
						<button
							type="button"
							class="ext-articleguidance-outlines-item-select"
							@click="handleSelectOutline( outlineItem )"
						>
							{{ outlineItem.label }}
						</button>
						<cdx-button
							v-if="outlineItem.description"
							weight="quiet"
							action="progressive"
							:aria-label="$i18n(
								'articleguidance-specialnewarticle-outlines-info-label',
								outlineItem.label
							).text()"
							:aria-expanded="expandedTitle === outlineItem.title ? 'true' : 'false'"
							class="ext-articleguidance-outlines-item-info"
							@click="toggleDescription( outlineItem )"
						>
							<cdx-icon :icon="cdxIconInfo"></cdx-icon>
						</cdx-button>
					</div>
					<!-- Mobile shows the description on request, desktop always -->
					<p
						v-if="outlineItem.description"
						class="ext-articleguidance-outlines-item-description"
						:class="{
							'ext-articleguidance-outlines-item-description--expanded':
								expandedTitle === outlineItem.title
						}"
					>
						{{ outlineItem.description }}
					</p>
				</li>
			</ul>

			<state-message v-if="filteredOutlines.length === 0">
				{{
					$i18n( 'articleguidance-specialnewarticle-outlines-filter-no-results' ).text()
				}}
			</state-message>
		</template>

		<!-- The list shows only when the outlines are loaded, and loaded
		outlines always include a generic one. -->
		<div
			v-if="!loading && outlinesList.length > 0"
			class="ext-articleguidance-outlines-actions"
		>
			<cdx-button @click="handleSelectOutline( genericOutline )">
				{{ $i18n( 'articleguidance-specialnewarticle-outlines-skip' ).text() }}
			</cdx-button>
			<div class="ext-articleguidance-outlines-actions-helper">
				{{
					$i18n( 'articleguidance-specialnewarticle-skip-selection-description' ).text()
				}}
			</div>
		</div>

		<!-- Exit path: no matching type -->
		<div
			v-if="!loading && outlinesList.length > 0"
			class="ext-articleguidance-outlines-no-match"
		>
			<span class="ext-articleguidance-outlines-no-match-prefix">
				{{ $i18n( 'articleguidance-specialnewarticle-no-matching-type' ).text() }}
			</span>
			<a
				class="ext-articleguidance-outlines-no-match-link"
				:href="missingTypeFeedbackUrl"
				target="_blank"
				rel="noopener noreferrer"
			>
				{{ $i18n( 'articleguidance-specialnewarticle-missing-type-feedback' ).text() }}
				<cdx-icon :icon="cdxIconLinkExternal"></cdx-icon>
			</a>
		</div>
	</div>
</template>

<script>
const { computed, defineComponent, nextTick, onMounted, ref } = require( 'vue' );
const { storeToRefs } = require( 'pinia' );
const { CdxButton, CdxIcon, CdxMessage, CdxTextInput } = require( '../codex.js' );
const {
	cdxIconEdit, cdxIconInfo, cdxIconLinkExternal, cdxIconSearch
} = require( '../icons.json' );
const { scrollToTop } = require( '../utils/scroll.js' );
const { isMobile } = require( '../utils/mobile.js' );
const useArticleGuidanceStore = require( '../stores/useArticleGuidanceStore.js' );
const { getMissingTypeFeedbackUrl } = require( '../utils/projectFeedback.js' );
const { outlineEventContext } = require( '../utils/outlineSelection.js' );
const instrument = require( '../logging/instrument.js' );
const StateMessage = require( './StateMessage.vue' );

module.exports = defineComponent( {
	name: 'OutlinesStep',
	components: {
		CdxButton,
		CdxIcon,
		CdxMessage,
		CdxTextInput,
		StateMessage
	},
	emits: [ 'edit-title' ],
	setup( props, { emit } ) {
		const store = useArticleGuidanceStore();
		const {
			outlinesList, genericOutline, trimmedQuery,
			outlinesLoading: loading, outlinesError: error
		} = storeToRefs( store );

		const filterInput = ref( null );
		const filterQuery = ref( '' );
		// Title of the outline whose description shows
		const expandedTitle = ref( null );

		const filteredOutlines = computed( () => {
			const filterText = filterQuery.value.trim().toLowerCase();
			if ( !filterText ) {
				return outlinesList.value;
			}
			return outlinesList.value.filter(
				( outline ) => outline.label.toLowerCase().includes( filterText )
			);
		} );

		onMounted( () => {
			// The panel shows the outlines error
			store.loadOutlines().catch( () => {} );
			scrollToTop();
			// On mobile, the focus opens the keyboard over the list
			if ( !isMobile() ) {
				nextTick( () => {
					if ( filterInput.value ) {
						filterInput.value.focus();
					}
				} );
			}
		} );

		const handleSelectOutline = ( outlineItem ) => {
			// The user chose the outline directly, so no Q ID matched.
			instrument.logSelectManualTopic( outlineEventContext( outlineItem, null ) );
			store.selectOutline( outlineItem );
		};

		const toggleDescription = ( outlineItem ) => {
			expandedTitle.value = expandedTitle.value === outlineItem.title ?
				null : outlineItem.title;
		};

		// The title is the query, so the user edits it in the search field
		const handleEditTitle = () => {
			emit( 'edit-title' );
		};

		const missingTypeFeedbackUrl = computed( () => {
			const title = store.articleTitle || store.trimmedQuery;
			return getMissingTypeFeedbackUrl( title );
		} );

		return {
			outlinesList,
			filteredOutlines,
			genericOutline,
			trimmedQuery,
			loading,
			error,
			filterInput,
			filterQuery,
			expandedTitle,
			handleSelectOutline,
			toggleDescription,
			handleEditTitle,
			cdxIconEdit,
			cdxIconInfo,
			cdxIconLinkExternal,
			cdxIconSearch,
			missingTypeFeedbackUrl
		};
	}
} );
</script>

<style lang="less">
@import 'mediawiki.skin.variables.less';

.ext-articleguidance-outlines-header {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}

.ext-articleguidance-outlines-intro {
	margin: 0 0 16px 0;
	color: @color-base;
}

.ext-articleguidance-outlines-filter {
	margin-bottom: 8px;
}

.ext-articleguidance-outlines-list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.ext-articleguidance-outlines-item {
	margin: 0;
	border-bottom: @border-width-base @border-style-base @border-color-subtle;
}

.ext-articleguidance-outlines-item-row {
	display: flex;
	align-items: center;
}

.ext-articleguidance-outlines-item-select {
	flex-grow: 1;
	min-height: 48px;
	padding: 12px;
	border: 0;
	background-color: transparent;
	color: @color-base;
	font-family: inherit;
	font-size: inherit;
	font-weight: @font-weight-bold;
	text-align: start;
	cursor: pointer;

	&:hover {
		background-color: @background-color-interactive-subtle;
	}

	&:active {
		background-color: @background-color-interactive;
	}

	&:focus-visible {
		outline: 2px solid @color-progressive;
		outline-offset: -2px;
	}
}

.ext-articleguidance-outlines-item .ext-articleguidance-outlines-item-description {
	display: none;
	margin: 0;
	padding: 0 12px 12px;
	color: @color-subtle;

	&--expanded {
		display: block;
	}
}

.ext-articleguidance-outlines-actions {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
	margin-top: 16px;

	.cdx-button {
		width: 100%;
		max-width: 400px;
	}
}

.ext-articleguidance-outlines-actions-helper {
	color: @color-subtle;
	font-size: @font-size-small;
	text-align: center;
}

.ext-articleguidance-outlines-no-match {
	margin-top: 24px;
	display: flex;
	justify-content: center;
	align-items: center;
	flex-wrap: wrap;
	gap: 4px;
	text-align: center;
}

.ext-articleguidance-outlines-no-match-prefix {
	color: @color-subtle;
}

.ext-articleguidance-outlines-no-match-link {
	.cdx-mixin-link();

	.cdx-icon {
		color: inherit;
	}

	&:visited {
		.cdx-icon {
			color: @color-link--visited;
		}

		&:hover {
			.cdx-icon {
				color: @color-link--visited--hover;
			}
		}

		&:active {
			.cdx-icon {
				color: @color-link--visited--active;
			}
		}
	}
}

.ext-articleguidance-error {
	margin-bottom: 16px;
}

@media screen and ( min-width: @min-width-breakpoint-desktop ) {
	// Desktop view only — Minerva (mobile view) keeps the mobile layout even
	// on wide screens.
	body:not( .skin-minerva ) {
		.ext-articleguidance-outlines-intro,
		.ext-articleguidance-outlines-filter {
			max-width: 40rem;
		}

		// Desktop: the types show as cards in a grid, with their descriptions
		.ext-articleguidance-outlines-list {
			display: grid;
			grid-template-columns: repeat( 3, 1fr );
			gap: 16px;
			margin-top: 8px;
		}

		.ext-articleguidance-outlines-item {
			position: relative;
			min-height: 80px;
			border: @border-width-base @border-style-base @border-color-subtle;
			border-radius: @border-radius-base;

			&:hover {
				background-color: @background-color-interactive-subtle;
			}

			&:active {
				background-color: @background-color-interactive;
			}
		}

		.ext-articleguidance-outlines-item-select {
			min-height: 0;
			padding: 12px 16px 4px;

			// The whole card selects the type
			&::after {
				content: '';
				position: absolute;
				inset: 0;
			}

			&:hover,
			&:active {
				background-color: transparent;
			}

			&:focus-visible {
				outline: 0;

				&::after {
					outline: 2px solid @color-progressive;
					outline-offset: 2px;
					border-radius: @border-radius-base;
				}
			}
		}

		.ext-articleguidance-outlines-item-info {
			display: none;
		}

		.ext-articleguidance-outlines-item .ext-articleguidance-outlines-item-description {
			display: -webkit-box;
			-webkit-line-clamp: 2;
			-webkit-box-orient: vertical;
			overflow: hidden;
			// A margin, not a padding, so that the clamped lines stay hidden
			margin: 0 16px 12px;
			padding: 0;
		}

		.ext-articleguidance-outlines-actions {
			align-items: flex-start;

			.cdx-button {
				width: auto;
			}
		}

		.ext-articleguidance-outlines-actions-helper {
			text-align: start;
		}

		.ext-articleguidance-outlines-no-match {
			justify-content: flex-start;
			text-align: left;
			border-top: @border-width-base @border-style-base @border-color-subtle;
			padding-top: 12px;
			margin-top: 16px;
		}
	}
}
</style>
