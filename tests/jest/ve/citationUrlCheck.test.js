'use strict';

const { isCitationUrlParameter, createCheck } = require( '../../../resources/ext.articleguidance.ve/citationUrlCheck.js' );

const URL = 'https://example.org/new';
const REASON = { message: 'Not here', handler: 'someextension' };

/**
 * @param {Object|Error} response What the request gives, or an error to fail with
 * @return {Object} The check, and mocks of its request and show
 */
function makeCheck( response ) {
	const request = jest.fn( () => response instanceof Error ?
		Promise.reject( response ) :
		Promise.resolve( response ) );
	const show = jest.fn();
	return { check: createCheck( { request, show } ), request, show };
}

/**
 * A template specification with only what isCitationUrlParameter needs
 *
 * @param {Object|undefined} maps TemplateData maps
 * @return {Object}
 */
function makeSpec( maps ) {
	const aliases = { URL: 'url' };
	return {
		getMaps: () => maps,
		getPrimaryParameterName: ( name ) => aliases[ name ] || name
	};
}

describe( 'isCitationUrlParameter', () => {
	const citoidMap = { citoid: { url: 'url' } };

	it( 'finds the parameter that the Citoid map puts the URL in', () => {
		expect( isCitationUrlParameter( makeSpec( citoidMap ), 'url' ) ).toBe( true );
	} );

	it( 'finds an alias of it', () => {
		expect( isCitationUrlParameter( makeSpec( citoidMap ), 'URL' ) ).toBe( true );
	} );

	it( 'ignores another parameter', () => {
		expect( isCitationUrlParameter( makeSpec( citoidMap ), 'title' ) ).toBe( false );
	} );

	it( 'ignores templates without a Citoid map for the URL', () => {
		expect( isCitationUrlParameter( makeSpec( undefined ), 'url' ) ).toBe( false );
		expect( isCitationUrlParameter( makeSpec( {} ), 'url' ) ).toBe( false );
		expect( isCitationUrlParameter( makeSpec( { citoid: { title: 'title' } } ), 'url' ) ).toBe( false );
	} );
} );

describe( 'createCheck', () => {
	it( 'does not check an empty URL', async () => {
		const { check, request } = makeCheck( { verdict: 'blocked', reason: REASON } );

		await expect( check( '' ) ).resolves.toBe( true );
		expect( request ).not.toHaveBeenCalled();
	} );

	it( 'allows an allowed URL', async () => {
		const { check, request, show } = makeCheck( { verdict: 'allowed' } );

		await expect( check( URL ) ).resolves.toBe( true );
		expect( request ).toHaveBeenCalledWith( URL );
		expect( show ).toHaveBeenCalledWith( null );
	} );

	it( 'refuses a blocked URL each time', async () => {
		const { check, show } = makeCheck( { verdict: 'blocked', reason: REASON } );

		await expect( check( URL ) ).resolves.toBe( false );
		await expect( check( URL ) ).resolves.toBe( false );
		expect( show ).toHaveBeenCalledWith( { type: 'error', reason: REASON } );
	} );

	it( 'refuses a blocked URL without a reason', async () => {
		const { check, show } = makeCheck( { verdict: 'blocked' } );

		await expect( check( URL ) ).resolves.toBe( false );
		expect( show ).toHaveBeenCalledWith( { type: 'error', reason: undefined } );
	} );

	it( 'warns once about a discouraged URL, then allows it', async () => {
		const { check, show } = makeCheck( { verdict: 'discouraged', reason: REASON } );

		await expect( check( URL ) ).resolves.toBe( false );
		expect( show ).toHaveBeenLastCalledWith( { type: 'warning', reason: REASON } );

		await expect( check( URL ) ).resolves.toBe( true );
		expect( show ).toHaveBeenLastCalledWith( null );
	} );

	it( 'warns again about another discouraged URL', async () => {
		const { check } = makeCheck( { verdict: 'discouraged', reason: REASON } );

		await expect( check( URL ) ).resolves.toBe( false );
		await expect( check( URL + '/other' ) ).resolves.toBe( false );
	} );

	it( 'allows a discouraged URL without a reason', async () => {
		const { check } = makeCheck( { verdict: 'discouraged' } );

		await expect( check( URL ) ).resolves.toBe( true );
	} );

	it( 'allows the URL when the check fails', async () => {
		const { check, show } = makeCheck( new Error( 'http' ) );

		await expect( check( URL ) ).resolves.toBe( true );
		expect( show ).toHaveBeenCalledWith( null );
	} );
} );
