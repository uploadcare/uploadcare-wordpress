import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import { api } from '../api';

function Stat( { label, value, hint } ) {
	return (
		<div className="uploadcare-stat">
			<div className="uploadcare-stat__value">{ value }</div>
			<div className="uploadcare-stat__label">{ label }</div>
			{ hint && <div className="uploadcare-stat__hint">{ hint }</div> }
		</div>
	);
}

export default function Dashboard() {
	const [ data, setData ] = useState( null );
	useEffect( () => {
		api.get( '/dashboard' )
			.then( setData )
			.catch( () => setData( false ) );
	}, [] );
	if ( data === null ) {
		return <Spinner />;
	}
	if ( ! data ) {
		return null;
	}
	const { media, queue } = data;
	const pct = media.total
		? Math.round( ( media.synced / media.total ) * 100 )
		: 0;
	return (
		<div className="uploadcare-dashboard">
			<Stat
				label={ __( 'Media on Uploadcare', 'uploadcare' ) }
				value={ `${ pct }%` }
				hint={ sprintf(
					/* translators: 1: synced, 2: total */ __(
						'%1$d of %2$d files',
						'uploadcare'
					),
					media.synced,
					media.total
				) }
			/>
			<Stat
				label={ __( 'Waiting to sync', 'uploadcare' ) }
				value={ queue.pending }
			/>
			<Stat
				label={ __( 'Sync errors', 'uploadcare' ) }
				value={ media.error }
			/>
			<Stat
				label={ __( 'CDN delivery', 'uploadcare' ) }
				value={
					data.delivery
						? __( 'On', 'uploadcare' )
						: __( 'Off', 'uploadcare' )
				}
				hint={ data.cdnBase.replace( /^https?:\/\//, '' ) }
			/>
		</div>
	);
}
