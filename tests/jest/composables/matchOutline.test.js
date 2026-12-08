'use strict';

// config.json is a virtual ResourceLoader module (not on disk), so provide it here.
jest.mock(
	'../../../resources/ext.articleguidance.common/config.json',
	() => ( { ArticleGuidanceMatchViaPrecedence: [ 'P5008' ] } ),
	{ virtual: true }
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/api/Wikidata.js',
	() => ( { fetchEntityClaims: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/api/Sparql.js',
	() => ( { checkItemHierarchyMatches: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/logging/search.js',
	() => ( { reportOutlineMatch: jest.fn() } )
);
jest.mock(
	'../../../resources/ext.articleguidance.newarticle/logging/match.js',
	() => ( { reportSuggestedTypeMatch: jest.fn() } )
);

const { fetchEntityClaims } = require(
	'../../../resources/ext.articleguidance.newarticle/api/Wikidata.js'
);
const { checkItemHierarchyMatches } = require(
	'../../../resources/ext.articleguidance.newarticle/api/Sparql.js'
);
const { matchOutline } = require(
	'../../../resources/ext.articleguidance.newarticle/composables/matchOutline.js'
);

const genericOutline = { title: 'Generic', generic: true, articleTypes: [] };
const cityOutline = {
	title: 'City',
	articleTypes: [ { id: 'Q515', matchVia: null, hierarchyDepth: 5 } ]
};
const settlementOutline = {
	title: 'Settlement',
	articleTypes: [ { id: 'Q486972', matchVia: null, hierarchyDepth: 3 } ]
};
const tennisOutline = {
	title: 'Tennis player',
	articleTypes: [ { id: 'Q10833314', matchVia: 'P106', hierarchyDepth: 2 } ]
};
const humanType = { id: 'Q5', matchVia: null, hierarchyDepth: 4 };
const actorType = { id: 'Q33999', matchVia: 'P106', hierarchyDepth: 6 };
const settlementType = { id: 'Q486972', matchVia: null, hierarchyDepth: 3 };
const capitalType = { id: 'Q5119', matchVia: null, hierarchyDepth: 7 };

describe( 'matchOutline', () => {
	beforeEach( () => {
		fetchEntityClaims.mockReset();
		checkItemHierarchyMatches.mockReset();
		fetchEntityClaims.mockResolvedValue( {} );
		checkItemHierarchyMatches.mockResolvedValue( {} );
	} );

	it( 'skips matching when there is no article type to match', async () => {
		expect( await matchOutline( { id: 'Q1492' }, [ genericOutline ], [], 'en' ) )
			.toEqual( { outlineQId: null, suggestedQId: null } );
		expect( fetchEntityClaims ).not.toHaveBeenCalled();
		expect( checkItemHierarchyMatches ).not.toHaveBeenCalled();
	} );

	it( 'queries the outline and suggested types together for the selected item', async () => {
		await matchOutline(
			{ id: 'Q1492' },
			[ genericOutline, cityOutline, tennisOutline ],
			[ humanType, actorType ],
			'en'
		);

		expect( checkItemHierarchyMatches ).toHaveBeenCalledTimes( 1 );
		expect( checkItemHierarchyMatches ).toHaveBeenCalledWith(
			[ 'Q1492' ],
			{ default: [ 'Q515', 'Q5' ], P106: [ 'Q10833314', 'Q33999' ] }
		);
		expect( fetchEntityClaims ).toHaveBeenCalledWith( [ 'Q1492' ], 'en' );
	} );

	it( 'matches a direct P31 value', async () => {
		fetchEntityClaims.mockResolvedValue( {
			Q1492: { claims: { P31: [ 'Q515' ] } }
		} );

		expect( await matchOutline( { id: 'Q1492' }, [ cityOutline ], [], 'en' ) )
			.toEqual( { outlineQId: 'Q515', suggestedQId: null } );
	} );

	it( 'matches an item that is itself an outline type', async () => {
		expect( ( await matchOutline( { id: 'Q515' }, [ cityOutline ], [], 'en' ) ).outlineQId )
			.toBe( 'Q515' );
	} );

	it( 'picks the deepest hierarchy match', async () => {
		checkItemHierarchyMatches.mockResolvedValue( {
			default: { Q1492: new Set( [ 'Q486972', 'Q515' ] ) }
		} );

		const match = await matchOutline(
			{ id: 'Q1492' }, [ settlementOutline, cityOutline ], [], 'en'
		);
		expect( match.outlineQId ).toBe( 'Q515' );
	} );

	it( 'prefers an outline to a more specific suggested type', async () => {
		checkItemHierarchyMatches.mockResolvedValue( {
			default: { Q1492: new Set( [ 'Q515', 'Q5119' ] ) }
		} );

		expect( await matchOutline( { id: 'Q1492' }, [ cityOutline ], [ capitalType ], 'en' ) )
			.toEqual( { outlineQId: 'Q515', suggestedQId: null } );
	} );

	it( 'matches a suggested type when no outline matches', async () => {
		checkItemHierarchyMatches.mockResolvedValue( {
			default: { Q90: new Set( [ 'Q486972', 'Q5119' ] ) }
		} );

		expect( await matchOutline(
			{ id: 'Q90' }, [ tennisOutline ], [ settlementType, capitalType ], 'en'
		) ).toEqual( { outlineQId: null, suggestedQId: 'Q5119' } );
	} );

	it( 'prefers a suggested type matched through its matchVia', async () => {
		fetchEntityClaims.mockResolvedValue( {
			Q42: { claims: { P31: [ 'Q5' ], P106: [ 'Q33999' ] } }
		} );

		expect( await matchOutline(
			{ id: 'Q42' }, [ cityOutline ], [ humanType, actorType ], 'en'
		) ).toEqual( { outlineQId: null, suggestedQId: 'Q33999' } );
	} );

	it( 'returns null when nothing matches', async () => {
		fetchEntityClaims.mockResolvedValue( {
			Q42: { claims: { P31: [ 'Q5' ] } }
		} );

		expect( await matchOutline( { id: 'Q42' }, [ cityOutline ], [ capitalType ], 'en' ) )
			.toEqual( { outlineQId: null, suggestedQId: null } );
	} );
} );
