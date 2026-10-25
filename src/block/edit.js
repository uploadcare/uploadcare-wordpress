import { __ } from '@wordpress/i18n';
import {
	useBlockProps,
	InspectorControls,
	BlockControls,
	MediaUpload,
	MediaUploadCheck,
	RichText,
} from '@wordpress/block-editor';
import {
	Placeholder,
	Button,
	PanelBody,
	SelectControl,
	TextControl,
	TextareaControl,
	ToolbarButton,
	ToolbarGroup,
	Spinner,
	__experimentalNumberControl as NumberControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import ServerSideRender from '@wordpress/server-side-render';
import { TransformsPanel, toOps } from '../shared/transforms';
import { LogoMark } from '../shared/logo';

const icon = <LogoMark size={ 24 } />;

export default function Edit( { attributes, setAttributes } ) {
	const {
		id,
		alt,
		caption,
		size,
		width,
		height,
		crop,
		transforms,
		href,
		loading,
	} = attributes;
	const [ busy, setBusy ] = useState( false );
	const blockProps = useBlockProps( { className: 'uploadcare-image-block' } );
	const imageSizes = useSelect(
		( select ) =>
			select( 'core/block-editor' ).getSettings().imageSizes || [],
		[]
	);

	const onSelect = ( media ) => {
		if ( ! media?.id ) {
			return;
		}
		setAttributes( {
			id: media.id,
			uuid: '',
			alt: alt || media.alt || '',
		} );
	};

	const uploadWithUploadcare = async () => {
		setBusy( true );
		try {
			if ( ! window.uploadcareWP ) {
				return;
			}
			const res = await window.uploadcareWP.open( {
				overrides: { multiple: false, imgOnly: true },
				postId:
					window.wp?.data
						?.select( 'core/editor' )
						?.getCurrentPostId?.() || 0,
			} );
			if ( res?.[ 0 ] ) {
				onSelect( res[ 0 ] );
			}
		} catch ( e ) {
			window.uploadcareWP.notify( e.message, 'error' );
		} finally {
			setBusy( false );
		}
	};

	if ( ! id ) {
		return (
			<div { ...blockProps }>
				<Placeholder
					icon={ icon }
					label={ __( 'Uploadcare Image', 'uploadcare' ) }
					instructions={ __(
						'Upload from your device, a URL, Google Drive, Dropbox and more, or pick an existing image.',
						'uploadcare'
					) }
				>
					{ window.uploadcareWP && (
						<Button
							variant="primary"
							onClick={ uploadWithUploadcare }
							isBusy={ busy }
							disabled={ busy }
							__next40pxDefaultSize
						>
							{ __( 'Upload', 'uploadcare' ) }
						</Button>
					) }
					<MediaUploadCheck>
						<MediaUpload
							allowedTypes={ [ 'image' ] }
							onSelect={ onSelect }
							render={ ( { open } ) => (
								<Button
									variant="secondary"
									onClick={ open }
									__next40pxDefaultSize
								>
									{ __( 'Media Library', 'uploadcare' ) }
								</Button>
							) }
						/>
					</MediaUploadCheck>
				</Placeholder>
			</div>
		);
	}

	const sizeOptions = [
		...imageSizes.map( ( s ) => ( { label: s.name, value: s.slug } ) ),
		{ label: __( 'Custom dimensions', 'uploadcare' ), value: 'custom' },
	];
	const isCustom = !! ( width || height );

	return (
		<figure { ...blockProps }>
			<BlockControls>
				<ToolbarGroup>
					<MediaUploadCheck>
						<MediaUpload
							allowedTypes={ [ 'image' ] }
							value={ id }
							onSelect={ onSelect }
							render={ ( { open } ) => (
								<ToolbarButton onClick={ open }>
									{ __( 'Replace', 'uploadcare' ) }
								</ToolbarButton>
							) }
						/>
					</MediaUploadCheck>
					<ToolbarButton
						onClick={ uploadWithUploadcare }
						disabled={ busy }
					>
						{ __( 'Upload new', 'uploadcare' ) }
					</ToolbarButton>
				</ToolbarGroup>
			</BlockControls>
			<InspectorControls>
				<PanelBody title={ __( 'Image settings', 'uploadcare' ) }>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Alternative text', 'uploadcare' ) }
						value={ alt }
						onChange={ ( v ) => setAttributes( { alt: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Size', 'uploadcare' ) }
						value={ isCustom ? 'custom' : size }
						options={ sizeOptions }
						onChange={ ( v ) =>
							v === 'custom'
								? setAttributes( { width: 800, height: 0 } )
								: setAttributes( {
										size: v,
										width: 0,
										height: 0,
										crop: '',
								  } )
						}
					/>
					{ isCustom && (
						<>
							<NumberControl
								label={ __( 'Width (px)', 'uploadcare' ) }
								value={ width }
								min={ 0 }
								max={ 5000 }
								onChange={ ( v ) =>
									setAttributes( {
										width: parseInt( v, 10 ) || 0,
									} )
								}
							/>
							<NumberControl
								label={ __( 'Height (px)', 'uploadcare' ) }
								value={ height }
								min={ 0 }
								max={ 5000 }
								onChange={ ( v ) =>
									setAttributes( {
										height: parseInt( v, 10 ) || 0,
									} )
								}
							/>
							{ width > 0 && height > 0 && (
								<SelectControl
									__nextHasNoMarginBottom
									label={ __( 'Fit', 'uploadcare' ) }
									value={ crop }
									options={ [
										{
											label: __(
												'Fit inside (no crop)',
												'uploadcare'
											),
											value: '',
										},
										{
											label: __(
												'Smart crop (AI)',
												'uploadcare'
											),
											value: 'smart',
										},
										{
											label: __(
												'Smart crop: faces first',
												'uploadcare'
											),
											value: 'smart_faces',
										},
										{
											label: __(
												'Smart crop: objects first',
												'uploadcare'
											),
											value: 'smart_objects',
										},
										{
											label: __(
												'Center crop',
												'uploadcare'
											),
											value: 'center',
										},
									] }
									onChange={ ( v ) =>
										setAttributes( { crop: v } )
									}
								/>
							) }
						</>
					) }
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Link URL', 'uploadcare' ) }
						value={ href }
						type="url"
						onChange={ ( v ) => setAttributes( { href: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Loading', 'uploadcare' ) }
						value={ loading }
						options={ [
							{
								label: __( 'Lazy (recommended)', 'uploadcare' ),
								value: 'lazy',
							},
							{
								label: __(
									'Eager (above the fold / LCP image)',
									'uploadcare'
								),
								value: 'eager',
							},
						] }
						onChange={ ( v ) => setAttributes( { loading: v } ) }
					/>
				</PanelBody>
				<TransformsPanel
					value={ transforms }
					onChange={ ( t ) =>
						setAttributes( { transforms: t, ops: toOps( t ) } )
					}
					initialOpen={ false }
				/>
			</InspectorControls>
			<ServerSideRender
				block="uploadcare/image"
				attributes={ { ...attributes, caption: '' } }
				LoadingResponsePlaceholder={ () => <Spinner /> }
				skipBlockSupportAttributes
			/>
			<RichText
				tagName="figcaption"
				className="wp-element-caption"
				placeholder={ __( 'Add caption', 'uploadcare' ) }
				value={ caption }
				onChange={ ( v ) => setAttributes( { caption: v } ) }
				allowedFormats={ [ 'core/bold', 'core/italic', 'core/link' ] }
			/>
		</figure>
	);
}
