import { migrateV3, deprecated, v3Attributes } from '../legacy';

describe( 'v3 uploadcare/image compatibility', () => {
	it( 'maps v3 attributes onto v4 and keeps the v3 values for the server', () => {
		expect(
			migrateV3( {
				mediaID: 6,
				mediaUid: '8eb27dce-8df6-4a90-b8c0-07b3cb7b1608',
				cdnUrlModifiers: '-/crop/400x300/center/-/preview/',
				alt: 'Chart',
			} )
		).toEqual( {
			id: 6,
			mediaID: 6,
			mediaUid: '8eb27dce-8df6-4a90-b8c0-07b3cb7b1608',
			cdnUrlModifiers: '-/crop/400x300/center/-/preview/',
			alt: 'Chart',
			size: 'large',
		} );
	} );

	it( 'handles empty v3 blocks', () => {
		expect( migrateV3( {} ) ).toMatchObject( { id: 0, alt: '' } );
	} );

	it( 'reads src and alt from the saved markup so any v3 CDN host validates', () => {
		expect( v3Attributes.src ).toMatchObject( {
			source: 'attribute',
			selector: 'img',
			attribute: 'src',
		} );
		expect( v3Attributes.alt ).toMatchObject( {
			source: 'attribute',
			selector: 'img',
			attribute: 'alt',
		} );
	} );

	it( 'only applies to v3 blocks that have not been migrated', () => {
		const { isEligible } = deprecated[ 0 ];
		expect( isEligible( { mediaID: 6 } ) ).toBe( true );
		expect( isEligible( { mediaID: 6, id: 6 } ) ).toBe( false );
		expect( isEligible( { id: 6 } ) ).toBe( false );
	} );
} );
