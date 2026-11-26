/**
 * Search for the article types of a new outline on Special:Outlines, then open
 * the outline builder for them. Show two rows of suggested types until the user
 * expands the list.
 */

const Vue = require( 'vue' );
const CustomTypes = require( './CustomTypes.vue' );

const COLLAPSED_ROW_COUNT = 2;

/**
 * @param {HTMLElement} grid
 */
function collapseGrid( grid ) {
	const cards = Array.prototype.slice.call( grid.children );
	const expandButton = document.createElement( 'button' );
	expandButton.type = 'button';
	expandButton.classList.add(
		'cdx-button',
		'cdx-button--weight-quiet',
		'cdx-button--action-progressive',
		'mw-articleguidance-outlines__expand'
	);
	expandButton.textContent = mw.msg( 'articleguidance-outlines-suggested-expand' );

	const hideOverflowCards = () => {
		// The column count changes with the width of the grid
		const columnCount = getComputedStyle( grid ).gridTemplateColumns.split( ' ' ).length;
		const visibleCount = columnCount * COLLAPSED_ROW_COUNT;
		cards.forEach( ( card, index ) => {
			card.hidden = index >= visibleCount;
		} );
		expandButton.hidden = cards.length <= visibleCount;
	};
	const onResize = mw.util.debounce( hideOverflowCards, 100 );

	expandButton.addEventListener( 'click', () => {
		window.removeEventListener( 'resize', onResize );
		const firstHiddenCard = cards.find( ( card ) => card.hidden );
		cards.forEach( ( card ) => {
			card.hidden = false;
		} );
		expandButton.remove();
		// The button disappears, so focus moves to the first card it revealed
		const firstRevealedLink = firstHiddenCard && firstHiddenCard.querySelector( 'a[href]' );
		if ( firstRevealedLink ) {
			firstRevealedLink.focus();
		}
	} );

	grid.after( expandButton );
	hideOverflowCards();
	window.addEventListener( 'resize', onResize );
}

Array.prototype.forEach.call(
	document.querySelectorAll( '.mw-articleguidance-outlines__grid--collapsible' ),
	collapseGrid
);

const customContainer = document.getElementById( 'mw-articleguidance-outlines-custom' );
if ( customContainer ) {
	Vue.createMwApp( {
		render: () => Vue.h( CustomTypes, {
			language: mw.config.get( 'wgUserLanguage' ),
			onContinue: ( qIds ) => {
				window.location.href = mw.util.getUrl( 'Special:Outlines/' + qIds.join( ',' ) );
			}
		} )
	} ).mount( customContainer );
}
