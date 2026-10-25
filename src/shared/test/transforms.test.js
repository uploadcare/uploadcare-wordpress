import { toOps, hasTransforms, EMPTY, FILTERS } from '../transforms';

describe( 'toOps', () => {
	it( 'returns an empty chain for no transforms', () => {
		expect( toOps( {} ) ).toBe( '' );
		expect( toOps( EMPTY ) ).toBe( '' );
		expect( hasTransforms( EMPTY ) ).toBe( false );
	} );

	it( 'builds a ratio crop with alignment', () => {
		expect( toOps( { crop: '16:9', cropAlign: 'bottom' } ) ).toBe(
			'crop/16:9/bottom'
		);
	} );

	it( 'uses face detection for face crops', () => {
		expect( toOps( { crop: '1:1', cropAlign: 'face' } ) ).toBe(
			'crop/face/1:1'
		);
	} );

	it( 'orders operations: crop, zoom, geometry, adjustments, filter, radius, custom', () => {
		expect(
			toOps( {
				crop: '1:1',
				zoomObjects: 40,
				rotate: 90,
				flip: true,
				mirror: true,
				enhance: 50,
				sharp: 3,
				blur: 10,
				grayscale: true,
				invert: true,
				filter: 'vevera',
				filterAmount: 80,
				borderRadius: '50p',
				custom: 'setfill/ffffff',
			} )
		).toBe(
			'crop/1:1/center/-/zoom_objects/40/-/rotate/90/-/flip/-/mirror/-/enhance/50/-/sharp/3/-/blur/10/-/grayscale/-/invert/-/filter/vevera/80/-/border_radius/50p/-/setfill/ffffff'
		);
	} );

	it( 'accepts only well-formed rounded corners', () => {
		expect( toOps( { borderRadius: '24' } ) ).toBe( 'border_radius/24' );
		expect( toOps( { borderRadius: '50p' } ) ).toBe( 'border_radius/50p' );
		expect( toOps( { borderRadius: '10, 20, 30, 40' } ) ).toBe(
			'border_radius/10,20,30,40'
		);
		expect( toOps( { borderRadius: '20px; drop' } ) ).toBe( '' );
		expect( toOps( { borderRadius: 'abc' } ) ).toBe( '' );
	} );

	it( 'keeps commas inside operation arguments', () => {
		expect( toOps( { custom: 'crop/200x200/10,10' } ) ).toBe(
			'crop/200x200/10,10'
		);
		expect( toOps( { borderRadius: '10,20' } ) ).toBe(
			'border_radius/10,20'
		);
	} );

	it( 'splits custom operations written in URL form or one per line', () => {
		expect( toOps( { custom: '-/sharp/3/-/trim/' } ) ).toBe(
			'sharp/3/-/trim'
		);
		expect( toOps( { custom: 'sharp/3\ntrim' } ) ).toBe( 'sharp/3/-/trim' );
	} );

	it( 'ships the 40 Uploadcare filters', () => {
		expect( FILTERS ).toHaveLength( 40 );
		expect( new Set( FILTERS ).size ).toBe( 40 );
	} );
} );
