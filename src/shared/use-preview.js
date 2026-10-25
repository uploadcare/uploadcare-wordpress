import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';

/**
 * Debounced CDN preview URL for an attachment with ops.
 *
 * @param {number} id    Attachment ID.
 * @param {string} ops   Ops.
 * @param {number} width Preview width.
 * @return {string} URL or ''.
 */
export default function usePreview( id, ops, width = 560 ) {
	const [ url, setUrl ] = useState( '' );
	useEffect( () => {
		if ( ! id ) {
			setUrl( '' );
			return;
		}
		let cancelled = false;
		const t = setTimeout( () => {
			apiFetch( {
				path: addQueryArgs( '/uploadcare/v1/url', { id, ops, width } ),
			} )
				.then( ( res ) => ! cancelled && setUrl( res.url ) )
				.catch( () => ! cancelled && setUrl( '' ) );
		}, 300 );
		return () => {
			cancelled = true;
			clearTimeout( t );
		};
	}, [ id, ops, width ] );
	return url;
}
