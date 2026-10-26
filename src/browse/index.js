import {
	createRoot,
	useEffect,
	useState,
	useCallback,
} from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Spinner,
	Notice,
	SelectControl,
	SearchControl,
	CheckboxControl,
} from '@wordpress/components';
import './index.scss';

const sizeFmt = ( b ) => {
	if ( ! b ) {
		return '';
	}
	const u = [ 'B', 'KB', 'MB', 'GB' ];
	let i = 0;
	while ( b >= 1024 && i < u.length - 1 ) {
		b /= 1024;
		i++;
	}
	return `${ b.toFixed( i ? 1 : 0 ) } ${ u[ i ] }`;
};

function Browse() {
	const [ items, setItems ] = useState( [] );
	const [ next, setNext ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ type, setType ] = useState( 'all' );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ selected, setSelected ] = useState( new Set() );
	const [ importing, setImporting ] = useState( false );
	const [ message, setMessage ] = useState( '' );

	const load = useCallback(
		async ( cursor = '' ) => {
			setLoading( true );
			setError( '' );
			try {
				const res = await apiFetch( {
					path: addQueryArgs( '/uploadcare/v1/files', {
						next: cursor,
						type,
						q: query,
						limit: 60,
					} ),
				} );
				setItems( ( prev ) =>
					cursor ? [ ...prev, ...res.items ] : res.items
				);
				setNext( res.next );
			} catch ( e ) {
				setError( e.message );
			} finally {
				setLoading( false );
			}
		},
		[ type, query ]
	);

	// Search runs on Uploadcare; wait for a pause in typing and for at least 4 characters.
	useEffect( () => {
		const t = setTimeout( () => {
			const q = search.trim();
			setQuery( q.length >= 4 ? q : '' );
		}, 400 );
		return () => clearTimeout( t );
	}, [ search ] );

	useEffect( () => {
		setSelected( new Set() );
		load( '' );
	}, [ load ] );

	const toggle = ( uuid ) =>
		setSelected( ( s ) => {
			const n = new Set( s );
			if ( n.has( uuid ) ) {
				n.delete( uuid );
			} else {
				n.add( uuid );
			}
			return n;
		} );

	const importSelected = async () => {
		setImporting( true );
		setMessage( '' );
		try {
			const uuids = [ ...selected ];
			let created = 0;
			for ( let i = 0; i < uuids.length; i += 20 ) {
				const res = await apiFetch( {
					path: '/uploadcare/v1/files/import',
					method: 'POST',
					data: { uuids: uuids.slice( i, i + 20 ) },
				} );
				created += res.created;
				const byUuid = Object.fromEntries(
					res.attachments.map( ( a ) => [ a.uploadcare?.uuid, a.id ] )
				);
				setItems( ( prev ) =>
					prev.map( ( it ) =>
						byUuid[ it.uuid ]
							? { ...it, attachment: byUuid[ it.uuid ] }
							: it
					)
				);
			}
			setSelected( new Set() );
			setMessage(
				sprintf(
					/* translators: %d: number of files */ _n(
						'%d file imported into the Media Library.',
						'%d files imported into the Media Library.',
						created,
						'uploadcare'
					),
					created
				)
			);
		} catch ( e ) {
			setError( e.message );
		} finally {
			setImporting( false );
		}
	};

	const upload = async () => {
		const atts = await window.uploadcareWP.open();
		if ( atts.length ) {
			load( '' );
		}
	};

	const importable = items.filter( ( i ) => ! i.attachment );

	return (
		<div className="uploadcare-browse">
			<div className="uploadcare-browse__header">
				<h1 className="wp-heading-inline">
					{ __( 'Uploadcare files', 'uploadcare' ) }
				</h1>
				<Button
					variant="secondary"
					onClick={ upload }
					__next40pxDefaultSize
				>
					{ __( 'Upload', 'uploadcare' ) }
				</Button>
			</div>
			<p className="description">
				{ __(
					'Files stored in your Uploadcare project. Import them to use in posts; they stay on Uploadcare and are served from the CDN.',
					'uploadcare'
				) }
			</p>
			<div className="uploadcare-browse__toolbar">
				<SearchControl
					__nextHasNoMarginBottom
					label={ __( 'Search files', 'uploadcare' ) }
					placeholder={ __(
						'Search by name or metadata (4+ characters)',
						'uploadcare'
					) }
					value={ search }
					onChange={ setSearch }
					className="uploadcare-browse__search"
				/>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Type', 'uploadcare' ) }
					hideLabelFromVision
					value={ type }
					options={ [
						{
							label: __( 'All files', 'uploadcare' ),
							value: 'all',
						},
						{ label: __( 'Images', 'uploadcare' ), value: 'image' },
						{ label: __( 'Video', 'uploadcare' ), value: 'video' },
						{
							label: __( 'Documents', 'uploadcare' ),
							value: 'document',
						},
					] }
					onChange={ setType }
				/>
				<Button
					variant="tertiary"
					onClick={ () =>
						setSelected(
							new Set( importable.map( ( i ) => i.uuid ) )
						)
					}
					disabled={ ! importable.length }
					__next40pxDefaultSize
				>
					{ __( 'Select all not imported', 'uploadcare' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ importSelected }
					disabled={ ! selected.size || importing }
					isBusy={ importing }
					__next40pxDefaultSize
				>
					{ selected.size
						? sprintf(
								/* translators: %d: count */ __(
									'Import %d selected',
									'uploadcare'
								),
								selected.size
						  )
						: __( 'Import selected', 'uploadcare' ) }
				</Button>
			</div>
			{ error && (
				<Notice
					className="uploadcare-browse__notice"
					status="error"
					onRemove={ () => setError( '' ) }
				>
					{ error }
				</Notice>
			) }
			{ message && (
				<Notice
					className="uploadcare-browse__notice"
					status="success"
					onRemove={ () => setMessage( '' ) }
				>
					{ message }
				</Notice>
			) }
			<ul className="uploadcare-browse__grid">
				{ items.map( ( it ) => (
					<li
						key={ it.uuid }
						className={ `uploadcare-browse__item${
							selected.has( it.uuid ) ? ' is-selected' : ''
						}${ it.attachment ? ' is-imported' : '' }` }
					>
						<button
							type="button"
							className="uploadcare-browse__thumb"
							onClick={ () =>
								! it.attachment && toggle( it.uuid )
							}
							aria-pressed={ selected.has( it.uuid ) }
							disabled={ !! it.attachment }
						>
							{ it.thumb ? (
								<img src={ it.thumb } alt="" loading="lazy" />
							) : (
								<span className="uploadcare-browse__ext">
									{ (
										it.name.split( '.' ).pop() || '?'
									).toUpperCase() }
								</span>
							) }
						</button>
						<div className="uploadcare-browse__meta">
							{ ! it.attachment && (
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ it.name }
									checked={ selected.has( it.uuid ) }
									onChange={ () => toggle( it.uuid ) }
								/>
							) }
							{ it.attachment ? (
								<>
									<span
										className="uploadcare-browse__name"
										title={ it.name }
									>
										{ it.name }
									</span>
									<a
										href={ `post.php?post=${ it.attachment }&action=edit` }
										className="uploadcare-badge uploadcare-badge--synced"
									>
										{ __( 'In library', 'uploadcare' ) }
									</a>
								</>
							) : null }
							<span className="uploadcare-browse__size">
								{ sizeFmt( it.size ) }
								{ it.width
									? ` · ${ it.width }×${ it.height }`
									: '' }
							</span>
						</div>
					</li>
				) ) }
			</ul>
			{ loading && <Spinner /> }
			{ ! loading && ! items.length && ! error && (
				<p>{ __( 'No files found.', 'uploadcare' ) }</p>
			) }
			{ next && ! loading && (
				<p>
					<Button
						variant="secondary"
						onClick={ () => load( next ) }
						__next40pxDefaultSize
					>
						{ __( 'Load more', 'uploadcare' ) }
					</Button>
				</p>
			) }
		</div>
	);
}

domReady( () => {
	const el = document.getElementById( 'uploadcare-browse-root' );
	if ( el ) {
		createRoot( el ).render( <Browse /> );
	}
} );
