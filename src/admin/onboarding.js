/**
 * First-run setup: welcome → connect → defaults → first upload.
 */
import { __, sprintf, _n } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import {
	Button,
	Card,
	CardBody,
	CheckboxControl,
	ExternalLink,
	Notice,
	RadioControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { api } from './api';
import { LogoMark, BRAND } from '../shared/logo';

const STEPS = [
	__( 'Welcome', 'uploadcare' ),
	__( 'Connect', 'uploadcare' ),
	__( 'Defaults', 'uploadcare' ),
	__( 'Try it', 'uploadcare' ),
];

function Steps( { current } ) {
	return (
		<ol className="uploadcare-onboarding__steps">
			{ STEPS.map( ( label, i ) => (
				<li
					key={ label }
					className={ [
						i === current ? 'is-current' : '',
						i < current ? 'is-done' : '',
					].join( ' ' ) }
					aria-current={ i === current ? 'step' : undefined }
				>
					<span className="uploadcare-onboarding__step-number">
						{ i < current ? '✓' : i + 1 }
					</span>
					{ label }
				</li>
			) ) }
		</ol>
	);
}

function Welcome( { onNext } ) {
	const features = [
		[
			__( 'Upload from anywhere', 'uploadcare' ),
			__(
				'Device, link, camera, Google Drive, Dropbox, OneDrive and more, with a built-in image editor.',
				'uploadcare'
			),
		],
		[
			__( 'Faster images automatically', 'uploadcare' ),
			__(
				'AVIF and WebP, smart compression, responsive sizes and smart cropping, served from a global CDN.',
				'uploadcare'
			),
		],
		[
			__( 'Adaptive video', 'uploadcare' ),
			__(
				'Videos stream in the quality that fits each viewer’s screen and connection.',
				'uploadcare'
			),
		],
		[
			__( 'Safe by default', 'uploadcare' ),
			__(
				'Your posts are never rewritten, and a local copy is kept, so turning the plugin off never breaks your site.',
				'uploadcare'
			),
		],
	];
	return (
		<>
			<h2 className="uploadcare-onboarding__title">
				{ __( 'Welcome to Uploadcare', 'uploadcare' ) }
			</h2>
			<p className="uploadcare-onboarding__lead">
				{ __(
					'Set up takes about two minutes. Here is what you get:',
					'uploadcare'
				) }
			</p>
			<ul className="uploadcare-onboarding__features">
				{ features.map( ( [ title, text ] ) => (
					<li key={ title }>
						<strong>{ title }</strong>
						<span>{ text }</span>
					</li>
				) ) }
			</ul>
			<div className="uploadcare-onboarding__actions">
				<Button
					variant="primary"
					onClick={ onNext }
					__next40pxDefaultSize
				>
					{ __( 'Get started', 'uploadcare' ) }
				</Button>
				<ExternalLink href="https://app.uploadcare.com/accounts/signup/">
					{ __( 'Create a free Uploadcare account', 'uploadcare' ) }
				</ExternalLink>
			</div>
		</>
	);
}

function Connect( { settings, update, save, onNext, onBack } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ project, setProject ] = useState( '' );

	const connect = async () => {
		setBusy( true );
		setError( '' );
		try {
			const res = await api.post( '/connection/test', {
				public_key: settings.public_key,
				secret_key: settings.secret_key,
			} );
			// An unverified host is left unset, so the plugin keeps retrying verification.
			await save( {
				project_name: res.project,
				...( res.cdnHost ? { cdn_host_detected: res.cdnHost } : {} ),
			} );
			const host = res.cdnHost || res.projectCdn;
			// The uploader bundle loaded before the keys existed; point it at the new project.
			const cfg = window.uploadcareConfig;
			if ( cfg ) {
				cfg.uploader.pubkey = settings.public_key;
				// Same rule as Uploader::cdn_cname(): the uploader swaps a bare ucarecdn.com for the
				// project subdomain, which older projects don't serve.
				cfg.uploader.cdnCname =
					host === 'https://ucarecdn.com'
						? 'https://ucarecdn.com/'
						: host;
				cfg.cdnBase = host;
				cfg.connected = true;
			}
			setProject( res.project );
		} catch ( e ) {
			setError( e.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			<h2 className="uploadcare-onboarding__title">
				{ __( 'Connect your Uploadcare project', 'uploadcare' ) }
			</h2>
			<p className="uploadcare-onboarding__lead">
				{ __(
					'Copy the public and secret keys from your project’s API keys page. The secret key stays on your server.',
					'uploadcare'
				) }{ ' ' }
				<ExternalLink href="https://app.uploadcare.com/projects/-/api-keys/">
					{ __( 'Open API keys', 'uploadcare' ) }
				</ExternalLink>
			</p>
			{ settings._keys_from_constants ? (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Your keys are set in wp-config.php.',
						'uploadcare'
					) }
				</Notice>
			) : (
				<>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Public key', 'uploadcare' ) }
						value={ settings.public_key }
						onChange={ ( v ) => update( { public_key: v.trim() } ) }
						autoComplete="off"
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Secret key', 'uploadcare' ) }
						type="password"
						value={ settings.secret_key }
						onChange={ ( v ) => update( { secret_key: v.trim() } ) }
						autoComplete="new-password"
					/>
				</>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ project && (
				<Notice status="success" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: Uploadcare project name */
						__( 'Connected to “%s”.', 'uploadcare' ),
						project
					) }
				</Notice>
			) }
			<div className="uploadcare-onboarding__actions">
				{ project ? (
					<Button
						variant="primary"
						onClick={ onNext }
						__next40pxDefaultSize
					>
						{ __( 'Continue', 'uploadcare' ) }
					</Button>
				) : (
					<Button
						variant="primary"
						onClick={ connect }
						isBusy={ busy }
						disabled={
							busy ||
							! settings.public_key ||
							( ! settings.secret_key &&
								! settings._has_secret_key )
						}
						__next40pxDefaultSize
					>
						{ __( 'Connect', 'uploadcare' ) }
					</Button>
				) }
				<Button variant="tertiary" onClick={ onBack }>
					{ __( 'Back', 'uploadcare' ) }
				</Button>
			</div>
		</>
	);
}

function Defaults( { settings, update, save, meta, onNext, onBack } ) {
	const [ busy, setBusy ] = useState( false );
	const [ syncNow, setSyncNow ] = useState( meta.mediaTotal > 0 );

	const next = async () => {
		setBusy( true );
		try {
			await save();
			if ( syncNow && meta.mediaTotal > 0 ) {
				await api.post( '/sync/start' );
			}
			onNext();
		} finally {
			setBusy( false );
		}
	};

	return (
		<>
			<h2 className="uploadcare-onboarding__title">
				{ __( 'Choose your defaults', 'uploadcare' ) }
			</h2>
			<p className="uploadcare-onboarding__lead">
				{ __(
					'These work well for most sites. You can change any of them later in Settings.',
					'uploadcare'
				) }
			</p>
			<RadioControl
				label={ __( 'Where should originals live?', 'uploadcare' ) }
				selected={ settings.storage_mode }
				options={ [
					{
						label: __(
							'Uploadcare and a local copy (recommended)',
							'uploadcare'
						),
						value: 'cdn_and_local',
					},
					{
						label: __(
							'Uploadcare only (saves disk space)',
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
					'Serve images from the Uploadcare CDN',
					'uploadcare'
				) }
				help={ __(
					'Automatic AVIF/WebP, compression and responsive sizes.',
					'uploadcare'
				) }
				checked={ settings.delivery_enabled }
				onChange={ ( v ) => update( { delivery_enabled: v } ) }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Stream videos with adaptive quality',
					'uploadcare'
				) }
				checked={ settings.video_adaptive }
				onChange={ ( v ) => update( { video_adaptive: v } ) }
			/>
			{ meta.mediaTotal > 0 && (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ sprintf(
						/* translators: %d: number of files in the media library */
						_n(
							'Sync my existing %d file to Uploadcare in the background',
							'Sync my existing %d files to Uploadcare in the background',
							meta.mediaTotal,
							'uploadcare'
						),
						meta.mediaTotal
					) }
					checked={ syncNow }
					onChange={ setSyncNow }
				/>
			) }
			<div className="uploadcare-onboarding__actions">
				<Button
					variant="primary"
					onClick={ next }
					isBusy={ busy }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ __( 'Save and continue', 'uploadcare' ) }
				</Button>
				<Button variant="tertiary" onClick={ onBack }>
					{ __( 'Back', 'uploadcare' ) }
				</Button>
			</div>
		</>
	);
}

function TryIt( { onFinish } ) {
	const [ uploaded, setUploaded ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const upload = async () => {
		setBusy( true );
		try {
			const atts = await window.uploadcareWP.open( {
				overrides: { multiple: false },
			} );
			if ( atts[ 0 ] ) {
				setUploaded( atts[ 0 ] );
			}
		} catch ( e ) {
			window.uploadcareWP.notify( e.message, 'error' );
		} finally {
			setBusy( false );
		}
	};

	const tips = [
		[
			__( 'Media Library', 'uploadcare' ),
			__(
				'“Upload with Uploadcare” sits next to “Add Media File”, and the media modal’s Upload tab uses Uploadcare too.',
				'uploadcare'
			),
		],
		[
			__( 'Block editor', 'uploadcare' ),
			__(
				'Add the Uploadcare Image block for smart crops and filters, or use the Uploadcare panel on any Image or Video block.',
				'uploadcare'
			),
		],
		[
			__( 'Existing images', 'uploadcare' ),
			__(
				'Sync your library under Uploadcare → Media sync. Each image switches to the CDN as soon as it is synced.',
				'uploadcare'
			),
		],
	];

	return (
		<>
			<h2 className="uploadcare-onboarding__title">
				{ __( 'You’re all set. Try your first upload', 'uploadcare' ) }
			</h2>
			{ uploaded ? (
				<div className="uploadcare-onboarding__result">
					{ uploaded.type === 'image' && (
						<img
							src={ uploaded.sizes?.medium?.url || uploaded.url }
							alt=""
						/>
					) }
					<div>
						<strong>{ uploaded.title }</strong>
						<p>
							{ __(
								'Added to your Media Library and served from the Uploadcare CDN:',
								'uploadcare'
							) }
						</p>
						<code>{ uploaded.url }</code>
					</div>
				</div>
			) : (
				<p className="uploadcare-onboarding__lead">
					{ __(
						'Pick any file. It is added to your Media Library and served from the CDN straight away.',
						'uploadcare'
					) }
				</p>
			) }
			<div className="uploadcare-onboarding__actions">
				<Button
					variant={ uploaded ? 'secondary' : 'primary' }
					onClick={ upload }
					isBusy={ busy }
					disabled={ busy || ! window.uploadcareWP }
					__next40pxDefaultSize
				>
					{ uploaded
						? __( 'Upload another', 'uploadcare' )
						: __( 'Upload a file', 'uploadcare' ) }
				</Button>
				<Button
					variant={ uploaded ? 'primary' : 'tertiary' }
					onClick={ onFinish }
					__next40pxDefaultSize
				>
					{ uploaded
						? __( 'Finish', 'uploadcare' )
						: __( 'Skip and finish', 'uploadcare' ) }
				</Button>
			</div>
			<h3 className="uploadcare-onboarding__subtitle">
				{ __( 'Where to find things', 'uploadcare' ) }
			</h3>
			<ul className="uploadcare-onboarding__features">
				{ tips.map( ( [ title, text ] ) => (
					<li key={ title }>
						<strong>{ title }</strong>
						<span>{ text }</span>
					</li>
				) ) }
			</ul>
		</>
	);
}

export default function Onboarding( props ) {
	const { meta, onDone } = props;
	const [ step, setStep ] = useState( meta.connected ? 2 : 0 );
	const next = () => setStep( ( s ) => Math.min( s + 1, STEPS.length - 1 ) );
	const back = () => setStep( ( s ) => Math.max( s - 1, 0 ) );

	return (
		<div className="uploadcare-onboarding">
			<div className="uploadcare-onboarding__brand">
				<LogoMark size={ 32 } color={ BRAND.yellowOnLight } />
				<span>Uploadcare</span>
			</div>
			<Steps current={ step } />
			<Card className="uploadcare-onboarding__card">
				<CardBody>
					{ 0 === step && <Welcome onNext={ next } /> }
					{ 1 === step && (
						<Connect { ...props } onNext={ next } onBack={ back } />
					) }
					{ 2 === step && (
						<Defaults
							{ ...props }
							onNext={ next }
							onBack={ back }
						/>
					) }
					{ 3 === step && <TryIt onFinish={ onDone } /> }
				</CardBody>
			</Card>
			<p className="uploadcare-onboarding__skip">
				<Button variant="link" onClick={ onDone }>
					{ __( 'Skip setup and go to settings', 'uploadcare' ) }
				</Button>
			</p>
		</div>
	);
}
