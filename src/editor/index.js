/**
 * Block editor: Uploadcare panel on core/image (per-image CDN transformations).
 */
import { __ } from '@wordpress/i18n';
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, Button, ExternalLink, Notice } from '@wordpress/components';
import { TransformsPanel, toOps } from '../shared/transforms';
import usePreview from '../shared/use-preview';
import useUploadcareData from '../shared/use-uploadcare-data';
import './index.scss';
import './video';

addFilter(
	'blocks.registerBlockType',
	'uploadcare/core-image-attributes',
	( settings, name ) => {
		if ( name !== 'core/image' ) {
			return settings;
		}
		return {
			...settings,
			attributes: {
				...settings.attributes,
				uploadcareOps: { type: 'string', default: '' },
				uploadcareTransforms: { type: 'object', default: {} },
			},
		};
	}
);

function UploadcareImagePanel( { attributes, setAttributes } ) {
	const { id, uploadcareTransforms, uploadcareOps } = attributes;
	const ucData = useUploadcareData( id );
	const preview = usePreview( ucData?.uuid ? id : 0, uploadcareOps );

	if ( ! id ) {
		return null;
	}
	if ( ! ucData ) {
		return null;
	}
	if ( ! ucData.uuid ) {
		return (
			<InspectorControls>
				<PanelBody
					title={ __( 'Uploadcare', 'uploadcare' ) }
					initialOpen={ false }
				>
					<p>
						{ __(
							'This image is not on Uploadcare yet. It will be synced automatically, or you can sync it from the Media Library.',
							'uploadcare'
						) }
					</p>
				</PanelBody>
			</InspectorControls>
		);
	}
	return (
		<InspectorControls>
			<TransformsPanel
				initialOpen={ !! uploadcareOps }
				value={ uploadcareTransforms }
				preview={ uploadcareOps ? preview : '' }
				onChange={ ( t ) =>
					setAttributes( {
						uploadcareTransforms: t,
						uploadcareOps: toOps( t ),
					} )
				}
			/>
			<PanelBody
				title={ __( 'Uploadcare delivery', 'uploadcare' ) }
				initialOpen={ false }
			>
				{ ucData.disabled ? (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This image is served from WordPress, not the CDN.',
							'uploadcare'
						) }
					</Notice>
				) : (
					<p>
						{ __(
							'Served from the Uploadcare CDN with automatic format, quality and responsive sizes.',
							'uploadcare'
						) }
					</p>
				) }
				{ uploadcareOps && (
					<p className="uploadcare-ops-code">
						<code>{ uploadcareOps }</code>
					</p>
				) }
				{ ucData.dashboard && (
					<ExternalLink href={ ucData.dashboard }>
						{ __( 'Open in Uploadcare', 'uploadcare' ) }
					</ExternalLink>
				) }
				{ ucData.cdnUrl && (
					<p>
						<Button
							variant="link"
							onClick={ () =>
								window.navigator.clipboard?.writeText(
									ucData.cdnUrl
								)
							}
						>
							{ __( 'Copy original CDN URL', 'uploadcare' ) }
						</Button>
					</p>
				) }
			</PanelBody>
		</InspectorControls>
	);
}

addFilter(
	'editor.BlockEdit',
	'uploadcare/core-image-panel',
	createHigherOrderComponent(
		( BlockEdit ) => ( props ) => (
			<>
				<BlockEdit { ...props } />
				{ props.name === 'core/image' && props.isSelected && (
					<UploadcareImagePanel { ...props } />
				) }
			</>
		),
		'withUploadcareImagePanel'
	)
);

// Visual hint in the canvas: apply CSS approximations of a few transforms so authors see the effect.
addFilter(
	'editor.BlockListBlock',
	'uploadcare/core-image-canvas-hint',
	createHigherOrderComponent(
		( BlockListBlock ) => ( props ) => {
			if (
				props.name !== 'core/image' ||
				! props.attributes?.uploadcareOps
			) {
				return <BlockListBlock { ...props } />;
			}
			const t = props.attributes.uploadcareTransforms || {};
			const filters = [];
			if ( t.grayscale ) {
				filters.push( 'grayscale(1)' );
			}
			if ( t.invert ) {
				filters.push( 'invert(1)' );
			}
			if ( t.blur ) {
				filters.push( `blur(${ Math.min( 20, t.blur / 5 ) }px)` );
			}
			const transforms = [];
			if ( t.rotate ) {
				transforms.push( `rotate(${ t.rotate }deg)` );
			}
			if ( t.mirror ) {
				transforms.push( 'scaleX(-1)' );
			}
			if ( t.flip ) {
				transforms.push( 'scaleY(-1)' );
			}
			const style = {
				'--uc-filter': filters.join( ' ' ) || 'none',
				'--uc-transform': transforms.join( ' ' ) || 'none',
				'--uc-ratio': t.crop ? t.crop.replace( ':', '/' ) : 'auto',
			};
			const wrapperProps = {
				...( props.wrapperProps || {} ),
				style: { ...( props.wrapperProps?.style || {} ), ...style },
				'data-uploadcare-ops': '1',
			};
			return (
				<BlockListBlock
					{ ...props }
					wrapperProps={ wrapperProps }
					className={ `${
						props.className || ''
					} has-uploadcare-ops` }
				/>
			);
		},
		'withUploadcareCanvasHint'
	)
);
