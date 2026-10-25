import { __ } from '@wordpress/i18n';
import { useEffect, useState, useCallback } from '@wordpress/element';
import {
	TabPanel,
	Button,
	Spinner,
	Notice,
	SnackbarList,
} from '@wordpress/components';
import { api } from './api';
import { LogoMark, BRAND } from '../shared/logo';
import ConnectionTab from './tabs/connection';
import UploaderTab from './tabs/uploader';
import DeliveryTab from './tabs/delivery';
import SyncTab from './tabs/sync';
import VideoTab from './tabs/video';
import AdvancedTab from './tabs/advanced';
import Onboarding from './onboarding';

const TABS = [
	{
		name: 'connection',
		title: __( 'Connection', 'uploadcare' ),
		Component: ConnectionTab,
	},
	{
		name: 'uploader',
		title: __( 'Uploader', 'uploadcare' ),
		Component: UploaderTab,
	},
	{
		name: 'delivery',
		title: __( 'Image delivery', 'uploadcare' ),
		Component: DeliveryTab,
	},
	{ name: 'video', title: __( 'Video', 'uploadcare' ), Component: VideoTab },
	{
		name: 'sync',
		title: __( 'Media sync', 'uploadcare' ),
		Component: SyncTab,
	},
	{
		name: 'advanced',
		title: __( 'Advanced', 'uploadcare' ),
		Component: AdvancedTab,
	},
];

function initialTab() {
	const hash = window.location.hash.replace( /^#\/?/, '' );
	return TABS.some( ( t ) => t.name === hash ) ? hash : 'connection';
}

export default function App() {
	const [ settings, setSettings ] = useState( null );
	const [ saved, setSaved ] = useState( null );
	const [ meta, setMeta ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notices, setNotices ] = useState( [] );
	const [ onboarding, setOnboarding ] = useState(
		new URLSearchParams( window.location.search ).get( 'onboarding' ) ===
			'1'
	);

	const toast = useCallback( ( content, status = 'success' ) => {
		const id = String( Date.now() + Math.random() );
		setNotices( ( n ) => [
			...n,
			{ id, content, status, explicitDismiss: status === 'error' },
		] );
		if ( status !== 'error' ) {
			setTimeout(
				() => setNotices( ( n ) => n.filter( ( x ) => x.id !== id ) ),
				4000
			);
		}
	}, [] );

	useEffect( () => {
		api.get( '/settings' )
			.then( ( res ) => {
				setSettings( res.settings );
				setSaved( res.settings );
				setMeta( res.meta );
				if ( res.meta.onboarding ) {
					setOnboarding( true );
				}
			} )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const update = useCallback(
		( patch ) => setSettings( ( s ) => ( { ...s, ...patch } ) ),
		[]
	);
	const dirty =
		settings &&
		saved &&
		JSON.stringify( settings ) !== JSON.stringify( saved );

	const save = async ( extra = {} ) => {
		setSaving( true );
		try {
			const res = await api.post( '/settings', {
				settings: { ...settings, ...extra },
			} );
			setSettings( res.settings );
			setSaved( res.settings );
			setMeta( res.meta );
			toast( __( 'Settings saved.', 'uploadcare' ) );
			return res;
		} catch ( e ) {
			toast( e.message, 'error' );
			throw e;
		} finally {
			setSaving( false );
		}
	};

	useEffect( () => {
		const warn = ( e ) => {
			if ( dirty ) {
				e.preventDefault();
				e.returnValue = '';
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	}
	if ( ! settings ) {
		return <Spinner />;
	}

	const props = { settings, update, save, saving, meta, toast, setMeta };

	if ( onboarding ) {
		const finish = async () => {
			await save( { onboarding_completed: true } );
			const url = new URL( window.location.href );
			url.searchParams.delete( 'onboarding' );
			url.hash = '#/connection';
			window.history.replaceState( null, '', url.toString() );
			setOnboarding( false );
		};
		return (
			<div className="uploadcare-app">
				<Onboarding { ...props } onDone={ finish } />
				<SnackbarList
					className="uploadcare-app__snackbars"
					notices={ notices }
					onRemove={ ( id ) =>
						setNotices( ( n ) => n.filter( ( x ) => x.id !== id ) )
					}
				/>
			</div>
		);
	}

	return (
		<div className="uploadcare-app">
			<header className="uploadcare-app__header">
				<div className="uploadcare-app__brand">
					<LogoMark size={ 28 } color={ BRAND.yellowOnLight } />
					<h1>{ __( 'Uploadcare', 'uploadcare' ) }</h1>
					{ meta.connected ? (
						<span className="uploadcare-badge uploadcare-badge--synced">
							{ settings.project_name
								? settings.project_name
								: __( 'Connected', 'uploadcare' ) }
						</span>
					) : (
						<span className="uploadcare-badge uploadcare-badge--error">
							{ __( 'Not connected', 'uploadcare' ) }
						</span>
					) }
				</div>
				<div className="uploadcare-app__actions">
					<span className="uploadcare-app__version">
						v{ meta.version } ·{ ' ' }
						{ __( 'File Uploader', 'uploadcare' ) }{ ' ' }
						{ meta.uploaderVersion }
					</span>
					<Button
						variant="primary"
						onClick={ () => save() }
						isBusy={ saving }
						disabled={ ! dirty || saving }
						__next40pxDefaultSize
					>
						{ dirty
							? __( 'Save changes', 'uploadcare' )
							: __( 'Saved', 'uploadcare' ) }
					</Button>
				</div>
			</header>
			<TabPanel
				className="uploadcare-app__tabs"
				tabs={ TABS.map( ( { name, title } ) => ( { name, title } ) ) }
				initialTabName={ initialTab() }
				onSelect={ ( name ) =>
					window.history.replaceState( null, '', `#/${ name }` )
				}
			>
				{ ( tab ) => {
					const { Component } = TABS.find(
						( t ) => t.name === tab.name
					);
					return (
						<div className="uploadcare-app__panel">
							<Component { ...props } />
						</div>
					);
				} }
			</TabPanel>
			<SnackbarList
				className="uploadcare-app__snackbars"
				notices={ notices }
				onRemove={ ( id ) =>
					setNotices( ( n ) => n.filter( ( x ) => x.id !== id ) )
				}
			/>
		</div>
	);
}
