'use strict';

// config.json is a virtual ResourceLoader module (not on disk), so provide it here.
jest.mock(
	'../../../resources/ext.articleguidance.common/config.json',
	() => ( { ArticleGuidanceMatchViaPrecedence: [ 'P5008', 'P9999' ] } ),
	{ virtual: true }
);

const { getMatchTier } = require( '../../../resources/ext.articleguidance.common/matchTier.js' );

describe( 'getMatchTier', () => {
	it( 'ranks the precedence properties highest, in list order', () => {
		expect( getMatchTier( 'P5008' ) ).toBeGreaterThan( getMatchTier( 'P9999' ) );
		expect( getMatchTier( 'P9999' ) ).toBeGreaterThan( getMatchTier( 'P106' ) );
	} );

	it( 'ranks any other matchVia above the default path', () => {
		expect( getMatchTier( 'P106' ) ).toBeGreaterThan( getMatchTier( null ) );
		expect( getMatchTier( 'P171' ) ).toBe( getMatchTier( 'P106' ) );
	} );

	it( 'gives the same tier to null and undefined', () => {
		expect( getMatchTier( undefined ) ).toBe( getMatchTier( null ) );
	} );
} );
