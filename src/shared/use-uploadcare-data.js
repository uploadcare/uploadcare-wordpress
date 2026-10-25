import { useEffect, useState } from '@wordpress/element';

/**
 * Uploadcare fields for an attachment (from wp_prepare_attachment_for_js), via the wp.media model cache.
 *
 * @param {number} id Attachment ID.
 * @return {Object|null} { uuid, status, cdnUrl, ops, hasLocal, disabled, dashboard } or null.
 */
export default function useUploadcareData( id ) {
	const [ data, setData ] = useState( null );
	useEffect( () => {
		setData( null );
		const media = window.wp?.media;
		if ( ! id || ! media?.attachment ) {
			return;
		}
		const att = media.attachment( id );
		const update = () => setData( att.get( 'uploadcare' ) || { uuid: '' } );
		att.on( 'change:uploadcare', update );
		if ( att.get( 'uploadcare' ) ) {
			update();
		} else {
			att.fetch().then( update, () => setData( { uuid: '' } ) );
		}
		return () => att.off( 'change:uploadcare', update );
	}, [ id ] );
	return data;
}
