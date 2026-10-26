import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import {
	TextControl,
	Button,
	Notice,
	ExternalLink,
	SelectControl,
} from '@wordpress/components';
import { api } from '../api';
import { Section } from '../fields';
import Dashboard from './dashboard';

export default function ConnectionTab( {
	settings,
	update,
	save,
	saving,
	meta,
	toast,
} ) {
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState( null );
	const locked = settings._keys_from_constants;

	const test = async () => {
		setTesting( true );
		setResult( null );
		try {
			const res = await api.post( '/connection/test', {
				public_key: settings.public_key,
				secret_key: settings.secret_key,
			} );
			setResult( { ok: true, ...res } );
		} catch ( e ) {
			setResult( { ok: false, message: e.message } );
		} finally {
			setTesting( false );
		}
	};

	const connect = async () => {
		setTesting( true );
		try {
			const res = await api.post( '/connection/test', {
				public_key: settings.public_key,
				secret_key: settings.secret_key,
			} );
			setResult( { ok: true, ...res } );
			// An unverified host is left unset, so the plugin keeps retrying verification.
			await save( {
				project_name: res.project,
				...( res.cdnHost ? { cdn_host_detected: res.cdnHost } : {} ),
			} );
			toast( __( 'Connected to Uploadcare.', 'uploadcare' ) );
		} catch ( e ) {
			setResult( { ok: false, message: e.message } );
		} finally {
			setTesting( false );
		}
	};

	return (
		<>
			{ meta.connected && <Dashboard toast={ toast } /> }
			<Section
				title={ __( 'API keys', 'uploadcare' ) }
				description={ __(
					'Find these in your Uploadcare dashboard under API keys. The secret key never leaves your server.',
					'uploadcare'
				) }
				footer={
					<div className="uploadcare-row">
						<Button
							variant="primary"
							onClick={ connect }
							isBusy={ testing || saving }
							disabled={
								locked || testing || ! settings.public_key
							}
							__next40pxDefaultSize
						>
							{ meta.connected
								? __( 'Save and reconnect', 'uploadcare' )
								: __( 'Connect', 'uploadcare' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ test }
							isBusy={ testing }
							disabled={ testing || ! settings.public_key }
							__next40pxDefaultSize
						>
							{ __( 'Test connection', 'uploadcare' ) }
						</Button>
						<ExternalLink href="https://app.uploadcare.com/projects/-/api-keys/">
							{ __( 'Get your API keys', 'uploadcare' ) }
						</ExternalLink>
					</div>
				}
			>
				{ locked && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Keys are defined in wp-config.php (UPLOADCARE_PUBLIC_KEY / UPLOADCARE_SECRET_KEY) and cannot be edited here.',
							'uploadcare'
						) }
					</Notice>
				) }
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Public key', 'uploadcare' ) }
					value={ settings.public_key }
					onChange={ ( v ) => update( { public_key: v.trim() } ) }
					disabled={ locked }
					autoComplete="off"
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Secret key', 'uploadcare' ) }
					type="password"
					value={ settings.secret_key }
					onChange={ ( v ) => update( { secret_key: v.trim() } ) }
					disabled={ locked }
					autoComplete="new-password"
					help={
						settings._has_secret_key
							? __(
									'A secret key is saved. Type a new one to replace it.',
									'uploadcare'
							  )
							: __(
									'Required for media sync, deletes, imports and signed uploads.',
									'uploadcare'
							  )
					}
				/>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'REST API authentication', 'uploadcare' ) }
					value={ settings.auth_scheme }
					options={ [
						{
							label: __(
								'Signed requests (recommended)',
								'uploadcare'
							),
							value: 'signed',
						},
						{
							label: __(
								'Simple (debugging only)',
								'uploadcare'
							),
							value: 'simple',
						},
					] }
					onChange={ ( v ) => update( { auth_scheme: v } ) }
				/>
				{ result && result.ok && (
					<Notice status="success" isDismissible={ false }>
						{ __( 'Connected to project', 'uploadcare' ) }{ ' ' }
						<strong>{ result.project }</strong>.{ ' ' }
						{ __( 'CDN:', 'uploadcare' ) }{ ' ' }
						<code>{ result.cdnHost || result.projectCdn }</code>
						{ ! result.cdnHost && (
							<>
								{ ' ' }
								{ __(
									'(not verified yet; the plugin checks again automatically)',
									'uploadcare'
								) }
							</>
						) }
						{ ! result.autostore && (
							<>
								{ ' ' }
								·{ ' ' }
								{ __(
									'Autostore is off in this project; uploads from WordPress are stored explicitly.',
									'uploadcare'
								) }
							</>
						) }
					</Notice>
				) }
				{ result &&
					result.ok &&
					result.cdnHost === 'https://ucarecdn.com' && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'This project serves files from the legacy ucarecdn.com domain. Its new CDN subdomain',
								'uploadcare'
							) }{ ' ' }
							<code>{ result.projectCdn }</code>{ ' ' }
							{ __(
								"doesn't serve them yet, so the plugin uses ucarecdn.com to keep images working. Once the project is moved to the new CDN, click Connect again and the plugin will switch automatically.",
								'uploadcare'
							) }
						</Notice>
					) }
				{ result && ! result.ok && (
					<Notice status="error" isDismissible={ false }>
						{ result.message }
					</Notice>
				) }
			</Section>
		</>
	);
}
