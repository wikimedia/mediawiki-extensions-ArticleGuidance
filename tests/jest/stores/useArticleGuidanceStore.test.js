'use strict';

// MediaWiki core supplies Pinia, so npm does not install it. A setup store
// without Pinia is its setup function.
jest.mock(
	'pinia',
	() => ( { defineStore: ( id, setup ) => setup } ),
	{ virtual: true }
);
// The jest config maps ext.articleguidance.common to this file
jest.mock(
	'../../../resources/ext.articleguidance.common/index.js',
	() => ( { fetchOutlines: jest.fn(), fetchSuggestedTypes: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/logging/instrument.js',
	() => ( {} )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/composables/matchOutline.js',
	() => ( { matchOutline: jest.fn() } )
);

const { fetchOutlines } = require( '../../../resources/ext.articleguidance.common/index.js' );
const useArticleGuidanceStore = require(
	'../../../resources/ext.articleguidance.newarticle/stores/useArticleGuidanceStore.js'
);

const companyOutline = {
	title: 'Wikipedia:Article guidance/Company',
	label: 'Company',
	generic: false,
	articleTypes: [ { id: 'Q4830453' } ]
};

// The generic outline that the wiki's editors wrote, with article-type="*"
const wikiGenericOutline = {
	title: 'Wikipedia:Article guidance/General',
	label: 'General',
	generic: true,
	articleTypes: []
};

// The generic outline that the server builds when the wiki has none
const defaultGenericOutline = {
	title: 'Article guidance default',
	label: '',
	generic: true,
	default: true,
	articleTypes: []
};

describe( 'useArticleGuidanceStore hasTypedOutlines', () => {
	it( 'is false when the wiki has only its own generic outline', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypedOutlines.value ).toBe( false );
		expect( store.genericOutline.value ).toEqual( wikiGenericOutline );
	} );

	it( 'is false when the wiki has only the default generic outline', async () => {
		fetchOutlines.mockResolvedValue( [ defaultGenericOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypedOutlines.value ).toBe( false );
	} );

	it( 'is true when the wiki has a typed outline', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline, companyOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypedOutlines.value ).toBe( true );
		expect( store.outlinesList.value ).toEqual( [ companyOutline ] );
	} );
} );
