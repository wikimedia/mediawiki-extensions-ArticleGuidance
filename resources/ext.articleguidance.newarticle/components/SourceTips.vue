<template>
	<div class="ext-articleguidance-source-tips">
		<template v-for="section in sections" :key="section.name">
			<div
				v-if="section.items.length"
				class="ext-articleguidance-source-tips-section"
				:class="'ext-articleguidance-source-tips-section--' + section.name"
			>
				<div class="ext-articleguidance-source-tips-heading">
					<cdx-icon :icon="section.icon" size="small"></cdx-icon>
					{{ section.heading }}
				</div>
				<ul class="ext-articleguidance-tip-list">
					<!-- eslint-disable vue/no-v-html -->
					<li
						v-for="( item, i ) in section.items"
						:key="i"
						v-html="item"
					></li>
					<!-- eslint-enable vue/no-v-html -->
				</ul>
			</div>
		</template>
	</div>
</template>

<script>
const { defineComponent, computed } = require( 'vue' );
const { CdxIcon } = require( '../codex.js' );
const { cdxIconCheck, cdxIconClose } = require( '../icons.json' );

/**
 * The outline's source tips: which source types are accepted, and which are rarely
 * accepted. Each item is HTML, parsed when the outline was saved.
 */
module.exports = defineComponent( {
	name: 'SourceTips',
	components: {
		CdxIcon
	},
	props: {
		recommended: {
			type: Array,
			default: () => []
		},
		discouraged: {
			type: Array,
			default: () => []
		}
	},
	setup( props ) {
		const sections = computed( () => [
			{
				name: 'accepted',
				icon: cdxIconCheck,
				heading: mw.message( 'articleguidance-sources-tips-accepted' ).text(),
				items: props.recommended
			},
			{
				name: 'rarely-accepted',
				icon: cdxIconClose,
				heading: mw.message( 'articleguidance-sources-tips-rarely-accepted' ).text(),
				items: props.discouraged
			}
		] );

		return {
			sections
		};
	}
} );
</script>

<style lang="less">
@import 'mediawiki.skin.variables.less';

// "UI Text Regular" in the design: medium size, small line height
.ext-articleguidance-source-tips {
	font-size: @font-size-medium;
	line-height: @line-height-small;
}

.ext-articleguidance-source-tips-section + .ext-articleguidance-source-tips-section {
	margin-top: 12px;
}

.ext-articleguidance-source-tips-heading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-bottom: 4px;
	font-weight: @font-weight-bold;

	.ext-articleguidance-source-tips-section--accepted & {
		color: @color-success;
	}

	.ext-articleguidance-source-tips-section--rarely-accepted & {
		color: @color-error;
	}

	.cdx-icon {
		color: inherit;
	}
}

.ext-articleguidance-tip-list {
	margin: 0 0 4px 0;
	// Line the items up with the heading's text, after the icon
	padding-left: 24px;
	color: @color-subtle;
	font-size: inherit;
	line-height: inherit;

	// The items follow each other with no extra space
	li {
		margin: 0;
		line-height: inherit;
		list-style-type: disc;

		p {
			margin: 0;
		}
	}
}
</style>
