import { cleanOps } from '../ops';

describe( 'cleanOps', () => {
	it( 'drops the bare preview the image editor appends', () => {
		expect(
			cleanOps( '-/crop/1200x800/100,50/-/enhance/50/-/preview/' )
		).toBe( 'crop/1200x800/100,50/-/enhance/50' );
	} );

	it( 'keeps sized previews and filters with arguments', () => {
		expect( cleanOps( '-/filter/adaris/80/-/preview/300x200/' ) ).toBe(
			'filter/adaris/80/-/preview/300x200'
		);
	} );

	it( 'returns an empty chain when nothing was edited', () => {
		expect( cleanOps( '-/preview/' ) ).toBe( '' );
		expect( cleanOps( '' ) ).toBe( '' );
		expect( cleanOps( undefined ) ).toBe( '' );
	} );

	it( 'accepts ops without the leading separator', () => {
		expect( cleanOps( 'rotate/90/-/mirror' ) ).toBe( 'rotate/90/-/mirror' );
	} );
} );
