import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { ToggleControl, Button, Notice } from '@wordpress/components';
import { api } from '../api';
import { Section } from '../fields';

export default function AdvancedTab( { settings: s, update, meta, toast } ) {
	const [ log, setLog ] = useState( null );
	const [ hookBusy, setHookBusy ] = useState( false );

	const loadLog = () =>
		api.get( '/log' ).then( ( r ) => setLog( r.entries ) );
	const clearLog = () => api.del( '/log' ).then( () => setLog( [] ) );

	const toggleWebhooks = async ( enable ) => {
		setHookBusy( true );
		try {
			const res = await api.post( '/webhooks/setup', { enable } );
			update( { webhooks_enabled: res.enabled } );
			toast(
				res.enabled
					? __(
							'Webhooks registered in your Uploadcare project.',
							'uploadcare'
					  )
					: __( 'Webhooks removed.', 'uploadcare' )
			);
			if ( res.errors && Object.keys( res.errors ).length ) {
				toast( Object.values( res.errors ).join( ' ' ), 'error' );
			}
		} catch ( e ) {
			toast( e.message, 'error' );
		} finally {
			setHookBusy( false );
		}
	};

	return (
		<>
			<Section
				title={ __( 'Two-way sync with webhooks', 'uploadcare' ) }
				description={ __(
					'Keeps WordPress up to date when files are deleted, updated or flagged by a virus scan in Uploadcare. Requests are verified with a signing secret.',
					'uploadcare'
				) }
				footer={
					<Button
						variant={ s.webhooks_enabled ? 'secondary' : 'primary' }
						onClick={ () => toggleWebhooks( ! s.webhooks_enabled ) }
						isBusy={ hookBusy }
						disabled={ hookBusy || ! meta.connected }
						__next40pxDefaultSize
					>
						{ s.webhooks_enabled
							? __( 'Disable webhooks', 'uploadcare' )
							: __( 'Enable webhooks', 'uploadcare' ) }
					</Button>
				}
			>
				<p>
					{ __( 'Endpoint:', 'uploadcare' ) }{ ' ' }
					<code>{ meta.webhookUrl }</code>
				</p>
				{ meta.webhookUrl &&
					! meta.webhookUrl.startsWith( 'https://' ) && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Uploadcare can only deliver webhooks to HTTPS URLs.',
								'uploadcare'
							) }
						</Notice>
					) }
			</Section>

			<Section title={ __( 'Debugging', 'uploadcare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Keep a debug log', 'uploadcare' ) }
					help={ __(
						'Errors are always logged. This adds informational events.',
						'uploadcare'
					) }
					checked={ s.debug_log }
					onChange={ ( v ) => update( { debug_log: v } ) }
				/>
				<div className="uploadcare-row">
					<Button
						variant="secondary"
						onClick={ loadLog }
						__next40pxDefaultSize
					>
						{ __( 'View log', 'uploadcare' ) }
					</Button>
					{ log && log.length > 0 && (
						<Button
							variant="tertiary"
							isDestructive
							onClick={ clearLog }
							__next40pxDefaultSize
						>
							{ __( 'Clear log', 'uploadcare' ) }
						</Button>
					) }
				</div>
				{ log && (
					<div className="uploadcare-log">
						{ log.length === 0 && (
							<p>{ __( 'The log is empty.', 'uploadcare' ) }</p>
						) }
						{ log.map( ( e, i ) => (
							<div
								key={ i }
								className={ `uploadcare-log__row uploadcare-log__row--${ e.level }` }
							>
								<time>
									{ new Date(
										e.time * 1000
									).toLocaleString() }
								</time>{ ' ' }
								<strong>{ e.level }</strong> { e.message }{ ' ' }
								{ e.context &&
									Object.keys( e.context ).length > 0 && (
										<code>
											{ JSON.stringify( e.context ) }
										</code>
									) }
							</div>
						) ) }
					</div>
				) }
			</Section>

			<Section
				title={ __( 'Setup guide', 'uploadcare' ) }
				description={ __(
					'Walk through connecting, choosing defaults and a first upload again.',
					'uploadcare'
				) }
			>
				<div>
					<Button
						variant="secondary"
						href="admin.php?page=uploadcare&onboarding=1"
						__next40pxDefaultSize
					>
						{ __( 'Run setup again', 'uploadcare' ) }
					</Button>
				</div>
			</Section>

			<Section
				title={ __( 'Uninstall', 'uploadcare' ) }
				description={ __(
					'Deleting the plugin always removes its settings, API keys, logs and sync queue. Files on Uploadcare are never deleted.',
					'uploadcare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Also remove the links between media and Uploadcare',
						'uploadcare'
					) }
					help={ __(
						'Off: reinstalling reconnects your existing images and videos to the CDN. Links are always kept while any file exists only on Uploadcare, so your site cannot lose media.',
						'uploadcare'
					) }
					checked={ s.uninstall_remove_data }
					onChange={ ( v ) => update( { uninstall_remove_data: v } ) }
				/>
			</Section>
		</>
	);
}
