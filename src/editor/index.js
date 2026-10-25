/**
 * Block editor: Uploadcare panel on core/image (per-image CDN transformations).
 */
import { __ } from '@wordpress/i18n';
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { BlockControls, InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	Button,
	ExternalLink,
	Notice,
	ToolbarButton,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { LogoMark } from '../shared/logo';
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
				// Image editor result for this block; replaces the Media Library edit here only.
				uploadcareEditOps: { type: 'string', default: '' },
			},
		};
	}
);

/**
 * CDN URL that shows a block-level edit in the editor canvas. The front end ignores the saved
 * src and renders from the attachment, so this only affects what authors see while editing.
 *
 * @param {string} uuid File UUID.
 * @param {string} ops  Edit ops.
 * @return {string} URL.
 */
function canvasUrl( uuid, ops ) {
	const base = String(
		window.uploadcareWP?.config?.cdnBase || 'https://ucarecdn.com'
	).replace( /\/+$/, '' );
	const edit = ops && ops !== ORIGINAL ? `-/${ ops }/` : '';
	return `${ base }/${ uuid }/${ edit }-/preview/2048x2048/-/format/auto/-/quality/smart/`;
}

/** Block edit value meaning "the untouched original", overriding a Media Library edit. */
const ORIGINAL = 'original';

/**
 * The Media Library URL for the block's size, used when a block edit is removed. Fetched fresh,
 * since the Media Library edit may have changed while this post was open.
 *
 * @param {number} id       Attachment ID.
 * @param {string} sizeSlug Size.
 * @return {Promise<string|undefined>} URL.
 */
async function libraryUrl( id, sizeSlug ) {
	try {
		const m = await apiFetch( {
			path: `/wp/v2/media/${ id }?context=edit&_fields=source_url,media_details`,
		} );
		return (
			m?.media_details?.sizes?.[ sizeSlug || 'full' ]?.source_url ||
			m?.source_url
		);
	} catch ( e ) {
		return undefined;
	}
}

/**
 * Drop a block's own edit so it follows the Media Library version again.
 *
 * @param {Object}   attributes    Block attributes.
 * @param {Function} setAttributes Setter.
 */
async function followLibraryVersion( attributes, setAttributes ) {
	const url = await libraryUrl( attributes.id, attributes.sizeSlug );
	setAttributes( { uploadcareEditOps: '', url: url || attributes.url } );
}

function UploadcareEditButton( { attributes, setAttributes, ucData } ) {
	const [ busy, setBusy ] = useState( false );
	const { uploadcareEditOps } = attributes;
	const startOps = () => {
		if ( uploadcareEditOps === ORIGINAL ) {
			return '';
		}
		return uploadcareEditOps || ucData.ops || '';
	};
	const edit = async () => {
		setBusy( true );
		try {
			const ops = await window.uploadcareWP.editImage( {
				uuid: ucData.uuid,
				// Start from this block's edit, or from the Media Library edit.
				ops: startOps(),
			} );
			if ( ops === null ) {
				return;
			}
			if ( ops === ( ucData.ops || '' ) ) {
				// Same as the Media Library version: no override needed.
				await followLibraryVersion( attributes, setAttributes );
				return;
			}
			// Undoing every edit still has to override the Media Library edit.
			const value = ops || ORIGINAL;
			setAttributes( {
				uploadcareEditOps: value,
				url: canvasUrl( ucData.uuid, value ),
			} );
		} catch ( e ) {
			window.uploadcareWP?.notify?.( e.message || String( e ), 'error' );
		} finally {
			setBusy( false );
		}
	};
	return (
		<BlockControls group="other">
			<ToolbarButton
				icon={ <LogoMark size={ 20 } /> }
				label={ __( 'Edit with Uploadcare', 'uploadcare' ) }
				showTooltip
				isBusy={ busy }
				disabled={ busy }
				onClick={ edit }
			>
				{ __( 'Edit', 'uploadcare' ) }
			</ToolbarButton>
		</BlockControls>
	);
}

function UploadcareImagePanel( { attributes, setAttributes } ) {
	const { id, uploadcareTransforms, uploadcareOps, uploadcareEditOps } =
		attributes;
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
		<>
			{ ucData.editable && (
				<UploadcareEditButton
					attributes={ attributes }
					setAttributes={ setAttributes }
					ucData={ ucData }
				/>
			) }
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
					initialOpen={ !! uploadcareEditOps }
				>
					{ uploadcareEditOps && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'This block has its own edit. Changes made in the Media Library do not apply here.',
								'uploadcare'
							) }
							<p>
								<Button
									variant="link"
									onClick={ () =>
										followLibraryVersion(
											attributes,
											setAttributes
										)
									}
								>
									{ __(
										'Use the Media Library version',
										'uploadcare'
									) }
								</Button>
							</p>
						</Notice>
					) }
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
		</>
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
