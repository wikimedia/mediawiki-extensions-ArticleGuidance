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
	() => ( { logWriteStart: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/logging/notability.js',
	() => ( { reportNotabilityEvaluation: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/utils/articleUrl.js',
	() => ( { getCreateArticleUrl: jest.fn( () => '#' ) } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/composables/matchOutline.js',
	() => ( { matchOutline: jest.fn() } )
);

const {
	fetchOutlines,
	fetchSuggestedTypes
} = require( '../../../resources/ext.articleguidance.common/index.js' );
const {
	getCreateArticleUrl
} = require( '../../../resources/ext.articleguidance.newarticle/utils/articleUrl.js' );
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

const filmType = {
	id: 'Q11424',
	label: 'Film',
	description: 'sequence of images that give the impression of movement',
	matchVia: null,
	hierarchyDepth: 3
};
const bookType = { id: 'Q571', label: 'Book', description: null, matchVia: null, hierarchyDepth: 3 };
const filmItem = {
	label: 'Film',
	description: 'sequence of images that give the impression of movement',
	suggestedQId: 'Q11424'
};

beforeEach( () => {
	fetchSuggestedTypes.mockResolvedValue( [] );
} );

describe( 'useArticleGuidanceStore hasTypesToBrowse', () => {
	it( 'is false when the wiki has only its own generic outline', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypesToBrowse.value ).toBe( false );
		expect( store.genericOutline.value ).toEqual( wikiGenericOutline );
	} );

	it( 'is false when the wiki has only the default generic outline', async () => {
		fetchOutlines.mockResolvedValue( [ defaultGenericOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypesToBrowse.value ).toBe( false );
	} );

	it( 'is true when the wiki has a typed outline', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline, companyOutline ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypesToBrowse.value ).toBe( true );
		expect( store.browseList.value ).toEqual( [ companyOutline ] );
	} );

	it( 'is true when the wiki has only suggested types', async () => {
		fetchOutlines.mockResolvedValue( [ defaultGenericOutline ] );
		fetchSuggestedTypes.mockResolvedValue( [ filmType ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.hasTypesToBrowse.value ).toBe( true );
	} );
} );

describe( 'useArticleGuidanceStore browseList', () => {
	it( 'sorts the outlines and the suggested types by label', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline, companyOutline ] );
		fetchSuggestedTypes.mockResolvedValue( [ filmType, bookType ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.browseList.value ).toEqual( [
			{ label: 'Book', description: null, suggestedQId: 'Q571' },
			companyOutline,
			filmItem
		] );
	} );

	it( 'leaves out a suggested type with no label', async () => {
		fetchOutlines.mockResolvedValue( [ wikiGenericOutline ] );
		fetchSuggestedTypes.mockResolvedValue( [ filmType, { id: 'Q571', label: null } ] );
		const store = useArticleGuidanceStore();

		await store.loadOutlines();

		expect( store.browseList.value ).toEqual( [ filmItem ] );
	} );
} );

describe( 'useArticleGuidanceStore selectOutline', () => {
	it( 'sends the chosen suggested type with the generic outline', async () => {
		const store = useArticleGuidanceStore();

		await store.selectOutline( defaultGenericOutline, 'Q11424' );
		store.startWriting();

		expect( store.selectedOutline.value ).toEqual( defaultGenericOutline );
		expect( getCreateArticleUrl.mock.lastCall[ 5 ] ).toBe( 'Q11424' );
	} );

	it( 'clears the suggested type when the user skips the type selection', async () => {
		const store = useArticleGuidanceStore();

		await store.selectOutline( defaultGenericOutline, 'Q11424' );
		await store.selectOutline( defaultGenericOutline );
		store.startWriting();

		expect( getCreateArticleUrl.mock.lastCall[ 5 ] ).toBeNull();
	} );
} );
