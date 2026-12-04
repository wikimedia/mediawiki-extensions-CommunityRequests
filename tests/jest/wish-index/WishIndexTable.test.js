'use strict';

const { flushPromises, mount } = require( '@vue/test-utils' );
const { CdxTable } = require( '@wikimedia/codex' );
const WishIndexTable = require( '../../../modules/wish-index/WishIndexTable.vue' );

describe( 'WishIndexTable', () => {
	let wrapper, apiGet;

	beforeEach( () => {
		mw.util.$content = $( document.body );
		apiGet = jest.spyOn( mw.Api.prototype, 'get' ).mockResolvedValue( {
			continue: { crwcontinue: '10' },
			query: {
				'communityrequests-wishes': [],
				'communityrequests-wishes-metadata': { count: 30 }
			}
		} );
	} );

	afterEach( () => {
		if ( wrapper ) {
			wrapper.unmount();
			wrapper = null;
		}
		jest.restoreAllMocks();
	} );

	it( 'should send a seed when the sort is random', async () => {
		jest.spyOn( Math, 'random' ).mockReturnValue( 0.5 );
		wrapper = mount( WishIndexTable, { props: { sort: 'random' } } );
		await flushPromises();

		const params = apiGet.mock.calls[ 0 ][ 0 ];
		expect( params.crwsort ).toBe( 'random' );
		expect( params.crwseed ).toBe( 0x80000000 );
	} );

	it( 'should send the same seed for the next page', async () => {
		wrapper = mount( WishIndexTable, { props: { sort: 'random' } } );
		await flushPromises();
		wrapper.findComponent( CdxTable ).vm.$emit( 'load-more', 10, 10 );
		await flushPromises();

		expect( apiGet ).toHaveBeenCalledTimes( 2 );
		const [ firstPage, secondPage ] = apiGet.mock.calls.map( ( call ) => call[ 0 ] );
		expect( secondPage.crwcontinue ).toBe( '10' );
		expect( firstPage.crwseed ).toEqual( expect.any( Number ) );
		expect( secondPage.crwseed ).toBe( firstPage.crwseed );
	} );

	it( 'should not send a seed for other sorts', async () => {
		wrapper = mount( WishIndexTable, { props: { sort: 'created' } } );
		await flushPromises();

		const params = apiGet.mock.calls[ 0 ][ 0 ];
		expect( params.crwsort ).toBe( 'created' );
		expect( params ).not.toHaveProperty( 'crwseed' );
	} );
} );
