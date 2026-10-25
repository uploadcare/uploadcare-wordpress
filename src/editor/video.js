/**
 * Uploadcare panel on core/video: adaptive streaming status and options.
 */
import { __ } from '@wordpress/i18n';
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	ToggleControl,
	TextControl,
	Button,
	Spinner,
	Notice,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

addFilter(
	'blocks.registerBlockType',
	'uploadcare/core-video-attributes',
	( settings, name ) => {
		if ( name !== 'core/video' ) {
			return settings;
		}
		return {
			...settings,
			attributes: {
				...settings.attributes,
				uploadcareAdaptive: { type: 'boolean', default: true },
				uploadcarePosterOffset: { type: 'string', default: '' },
			},
		};
	}
);

const LABELS = {
	ready: __(
		'Adaptive stream ready. This video plays with the Uploadcare player.',
		'uploadcare'
	),
	unavailable: __(
		'No adaptive stream for this video. It plays the original file from the CDN. Turn on adaptive streaming in your Uploadcare project’s Delivery settings, then check again.',
		'uploadcare'
	),
	unknown: __( 'Checking the stream…', 'uploadcare' ),
};

function VideoPanel( { attributes, setAttributes } ) {
	const { id, uploadcareAdaptive, uploadcarePosterOffset } = attributes;
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const load = ( method = 'GET' ) => {
		setBusy( true );
		return apiFetch( {
			path: `/uploadcare/v1/attachments/${ id }/video-status`,
			method,
		} )
			.then( setState )
			.catch( () => setState( { streamable: false } ) )
			.finally( () => setBusy( false ) );
	};

	useEffect( () => {
		setState( null );
		if ( id ) {
			load();
		}
	}, [ id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! id ) {
		return null;
	}
	return (
		<InspectorControls>
			<PanelBody
				title={ __( 'Uploadcare video', 'uploadcare' ) }
				initialOpen
			>
				{ ! state && <Spinner /> }
				{ state && ! state.streamable && (
					<p>
						{ __(
							'This video isn’t on Uploadcare yet. It will sync automatically, or you can sync it from the Media Library.',
							'uploadcare'
						) }
					</p>
				) }
				{ state && state.streamable && ! state.enabled && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Adaptive streaming is turned off in Uploadcare → Settings → Video.',
							'uploadcare'
						) }
					</Notice>
				) }
				{ state && state.streamable && state.enabled && (
					<>
						<p
							className={ `uploadcare-video-status uploadcare-video-status--${ state.status }` }
						>
							{ LABELS[ state.status ] || LABELS.unknown }
						</p>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'Use adaptive streaming for this video',
								'uploadcare'
							) }
							checked={ uploadcareAdaptive !== false }
							onChange={ ( v ) =>
								setAttributes( { uploadcareAdaptive: v } )
							}
						/>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Poster frame', 'uploadcare' ) }
							help={ __(
								'Time to use as the cover when no poster image is set, e.g. 0:05. Empty uses the site default.',
								'uploadcare'
							) }
							placeholder="0:01"
							value={ uploadcarePosterOffset }
							onChange={ ( v ) =>
								setAttributes( {
									uploadcarePosterOffset: v.trim(),
								} )
							}
						/>
						<Button
							variant="secondary"
							onClick={ () => load( 'POST' ) }
							isBusy={ busy }
							disabled={ busy }
							__next40pxDefaultSize
						>
							{ __( 'Check stream again', 'uploadcare' ) }
						</Button>
					</>
				) }
			</PanelBody>
		</InspectorControls>
	);
}

addFilter(
	'editor.BlockEdit',
	'uploadcare/core-video-panel',
	createHigherOrderComponent(
		( BlockEdit ) => ( props ) => (
			<>
				<BlockEdit { ...props } />
				{ props.name === 'core/video' && props.isSelected && (
					<VideoPanel { ...props } />
				) }
			</>
		),
		'withUploadcareVideoPanel'
	)
);
