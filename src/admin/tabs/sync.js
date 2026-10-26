import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	ProgressBar,
	Notice,
	ToggleControl,
	SelectControl,
	RadioControl,
	CheckboxControl,
	Spinner,
} from '@wordpress/components';
import { api } from '../api';
import { Section, Grid } from '../fields';

export default function SyncTab( { settings: s, update, meta, toast } ) {
	const [ status, setStatus ] = useState( null );
	const [ running, setRunning ] = useState( false );
	const stopRef = useRef( false );

	const refresh = () => api.get( '/sync/status' ).then( setStatus );
	useEffect( () => {
		if ( meta.connected ) {
			refresh();
		}
	}, [ meta.connected ] );

	// Drive the queue from the browser so progress is visible and doesn't depend on WP-Cron.
	const runLoop = async () => {
		setRunning( true );
		stopRef.current = false;
		try {
			while ( ! stopRef.current ) {
				const res = await api.post( '/sync/run' );
				setStatus( res.status );
				if ( ! res.remaining ) {
					break;
				}
				if ( res.locked ) {
					await new Promise( ( r ) => setTimeout( r, 3000 ) );
				}
			}
			if ( ! stopRef.current ) {
				toast( __( 'Sync complete.', 'uploadcare' ) );
			}
		} catch ( e ) {
			toast( e.message, 'error' );
		} finally {
			setRunning( false );
		}
	};

	const start = async () => {
		const res = await api.post( '/sync/start' );
		setStatus( res.status );
		if ( res.queued ) {
			runLoop();
		} else {
			toast( __( 'Everything is already synced.', 'uploadcare' ) );
		}
	};

	const stop = async () => {
		stopRef.current = true;
		const res = await api.post( '/sync/stop' );
		setStatus( res.status );
	};

	const retry = async () => {
		const res = await api.post( '/sync/retry' );
		setStatus( res.status );
		runLoop();
	};

	const bulkStorage = async ( action ) => {
		const msg =
			action === 'offload-all'
				? __(
						'Delete local copies of all synced files? Originals stay safely on Uploadcare and can be restored at any time.',
						'uploadcare'
				  )
				: __(
						'Download local copies of all files from Uploadcare?',
						'uploadcare'
				  );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( msg ) ) {
			return;
		}
		const res = await api.post( `/sync/${ action }` );
		setStatus( res.status );
		runLoop();
	};

	if ( ! meta.connected ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __( 'Connect your Uploadcare project first.', 'uploadcare' ) }
			</Notice>
		);
	}
	if ( ! status ) {
		return <Spinner />;
	}
	const { media, queue } = status;
	const done = media.synced;
	const pct = media.total ? Math.round( ( done / media.total ) * 100 ) : 100;

	return (
		<>
			<Section
				title={ __(
					'Sync your media library to Uploadcare',
					'uploadcare'
				) }
				description={ __(
					'Existing files are uploaded in the background. Your site keeps working throughout; each image switches to the CDN as soon as it is synced.',
					'uploadcare'
				) }
				footer={
					<div className="uploadcare-row">
						{ running ? (
							<Button
								variant="secondary"
								onClick={ stop }
								__next40pxDefaultSize
							>
								{ __( 'Pause', 'uploadcare' ) }
							</Button>
						) : (
							<Button
								variant="primary"
								onClick={ queue.pending ? runLoop : start }
								disabled={
									! media.not_synced &&
									! media.error &&
									! queue.pending
								}
								__next40pxDefaultSize
							>
								{ queue.pending
									? __( 'Resume sync', 'uploadcare' )
									: __( 'Sync all media', 'uploadcare' ) }
							</Button>
						) }
						{ queue.failed > 0 && ! running && (
							<Button
								variant="secondary"
								onClick={ retry }
								__next40pxDefaultSize
							>
								{ sprintf(
									/* translators: %d: count */ __(
										'Retry %d failed',
										'uploadcare'
									),
									queue.failed
								) }
							</Button>
						) }
						{ running && <Spinner /> }
					</div>
				}
			>
				<div className="uploadcare-progress">
					<div className="uploadcare-progress__label">
						<strong>{ pct }%</strong>{ ' ' }
						{ sprintf(
							/* translators: 1: synced, 2: total */ _n(
								'%1$d of %2$d file on Uploadcare',
								'%1$d of %2$d files on Uploadcare',
								media.total,
								'uploadcare'
							),
							done,
							media.total
						) }
					</div>
					<ProgressBar value={ pct } />
					<div className="uploadcare-progress__meta">
						{ sprintf(
							/* translators: %d: files waiting to sync */ __(
								'%d queued',
								'uploadcare'
							),
							queue.pending
						) }
						{ ' · ' }
						{ sprintf(
							/* translators: %d: files that failed to sync */ _n(
								'%d error',
								'%d errors',
								media.error,
								'uploadcare'
							),
							media.error
						) }
					</div>
				</div>
				{ status.cronDisabled && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'WP-Cron is disabled on this site. Keep this page open while syncing, or run "wp uploadcare sync" from the command line.',
							'uploadcare'
						) }
					</Notice>
				) }
				{ status.failures?.length > 0 && (
					<details className="uploadcare-failures">
						<summary>
							{ __( 'Recent errors', 'uploadcare' ) }
						</summary>
						<ul>
							{ status.failures.map( ( f ) => (
								<li key={ f.attachment_id }>
									<a
										href={ `post.php?post=${ f.attachment_id }&action=edit` }
									>
										{ f.title || `#${ f.attachment_id }` }
									</a>
									: { f.error }
								</li>
							) ) }
						</ul>
					</details>
				) }
			</Section>

			<Section
				title={ __( 'Storage', 'uploadcare' ) }
				description={ __(
					'Choose where originals live. You can switch at any time.',
					'uploadcare'
				) }
			>
				<RadioControl
					label={ __(
						'New uploads from the Uploadcare uploader',
						'uploadcare'
					) }
					selected={ s.storage_mode }
					options={ [
						{
							label: __(
								'Uploadcare + local copy (safest: the site works even without the plugin)',
								'uploadcare'
							),
							value: 'cdn_and_local',
						},
						{
							label: __(
								'Uploadcare only (saves disk space; restore local copies anytime)',
								'uploadcare'
							),
							value: 'cdn_only',
						},
					] }
					onChange={ ( v ) => update( { storage_mode: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Remove local copies after syncing existing media',
						'uploadcare'
					) }
					help={ __(
						'Frees disk space. Files can be restored from Uploadcare with one click or "wp uploadcare restore".',
						'uploadcare'
					) }
					checked={ s.sync_offload_local }
					onChange={ ( v ) => update( { sync_offload_local: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Generate local thumbnails for uploads',
						'uploadcare'
					) }
					help={ __(
						'Usually unnecessary: the CDN generates every size on demand.',
						'uploadcare'
					) }
					checked={ s.storage_local_thumbnails }
					onChange={ ( v ) =>
						update( { storage_local_thumbnails: v } )
					}
				/>
				<div className="uploadcare-row">
					<Button
						variant="secondary"
						onClick={ () => bulkStorage( 'offload-all' ) }
						disabled={ running || ! media.synced }
						__next40pxDefaultSize
					>
						{ __( 'Remove all local copies now', 'uploadcare' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ () => bulkStorage( 'restore-all' ) }
						disabled={ running || ! media.synced }
						__next40pxDefaultSize
					>
						{ __( 'Restore all local copies', 'uploadcare' ) }
					</Button>
				</div>
			</Section>

			<Section title={ __( 'Automation', 'uploadcare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Automatically sync files uploaded with the WordPress uploader',
						'uploadcare'
					) }
					checked={ s.sync_auto_new_uploads }
					onChange={ ( v ) => update( { sync_auto_new_uploads: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Delete from Uploadcare when deleted in WordPress',
						'uploadcare'
					) }
					checked={ s.sync_delete_remote }
					onChange={ ( v ) => update( { sync_delete_remote: v } ) }
				/>
				<Grid>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Sync method', 'uploadcare' ) }
						value={ s.sync_method }
						options={ [
							{
								label: __( 'Automatic', 'uploadcare' ),
								value: 'auto',
							},
							{
								label: __(
									'Direct upload from this server',
									'uploadcare'
								),
								value: 'upload',
							},
							{
								label: __(
									'Uploadcare fetches from public URL',
									'uploadcare'
								),
								value: 'from_url',
							},
						] }
						help={ __(
							'Use "Direct upload" for staging or password-protected sites.',
							'uploadcare'
						) }
						onChange={ ( v ) => update( { sync_method: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Files per batch', 'uploadcare' ) }
						value={ String( s.sync_batch_size ) }
						options={ [ '5', '10', '20', '30', '50' ].map(
							( v ) => ( { label: v, value: v } )
						) }
						onChange={ ( v ) =>
							update( { sync_batch_size: parseInt( v, 10 ) } )
						}
					/>
				</Grid>
				<p className="components-base-control__label">
					{ __( 'File types to sync', 'uploadcare' ) }
				</p>
				<div className="uploadcare-checkbox-grid">
					{ [
						[ 'image', __( 'Images', 'uploadcare' ) ],
						[ 'video', __( 'Video', 'uploadcare' ) ],
						[ 'audio', __( 'Audio', 'uploadcare' ) ],
						[ 'application', __( 'Documents', 'uploadcare' ) ],
						[ 'text', __( 'Text', 'uploadcare' ) ],
					].map( ( [ id, label ] ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ id }
							label={ label }
							checked={ s.sync_mime_types.includes( id ) }
							onChange={ ( on ) =>
								update( {
									sync_mime_types: on
										? [ ...s.sync_mime_types, id ]
										: s.sync_mime_types.filter(
												( x ) => x !== id
										  ),
								} )
							}
						/>
					) ) }
				</div>
			</Section>
		</>
	);
}
