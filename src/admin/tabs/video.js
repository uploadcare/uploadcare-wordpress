import { __ } from '@wordpress/i18n';
import {
	ToggleControl,
	SelectControl,
	TextControl,
	Notice,
	ExternalLink,
} from '@wordpress/components';
import { Section, Grid } from '../fields';

export default function VideoTab( { settings: s, update } ) {
	return (
		<>
			<Section
				title={ __( 'Adaptive video streaming', 'uploadcare' ) }
				description={ __(
					'Videos in the Video block and [video] shortcode play with the Uploadcare video player. It streams HLS from the CDN, picking the best quality for each viewer’s screen and connection, with a quality picker and picture-in-picture.',
					'uploadcare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Stream videos with the Uploadcare player',
						'uploadcare'
					) }
					help={ __(
						'Each video is checked for an adaptive stream. Videos without one keep playing the original file from the CDN in the standard player, so nothing breaks.',
						'uploadcare'
					) }
					checked={ s.video_adaptive }
					onChange={ ( v ) => update( { video_adaptive: v } ) }
				/>
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Adaptive bitrate streaming is on by default for projects created after September 2025. For older projects, turn it on in your project’s Delivery settings first.',
						'uploadcare'
					) }{ ' ' }
					<ExternalLink href="https://app.uploadcare.com/projects/-/settings/#delivery">
						{ __( 'Delivery settings', 'uploadcare' ) }
					</ExternalLink>
				</Notice>
			</Section>

			<Section title={ __( 'Player', 'uploadcare' ) }>
				<Grid>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Preload', 'uploadcare' ) }
						value={ s.video_preload }
						options={ [
							{
								label: __(
									'Metadata only (recommended)',
									'uploadcare'
								),
								value: 'metadata',
							},
							{
								label: __( 'Nothing until play', 'uploadcare' ),
								value: 'none',
							},
							{
								label: __(
									'Start buffering immediately',
									'uploadcare'
								),
								value: 'auto',
							},
						] }
						onChange={ ( v ) => update( { video_preload: v } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Poster frame', 'uploadcare' ) }
						help={ __(
							'Time in the video to use as the cover image when none is set, e.g. 0:01 or 1:30. Leave empty for no poster.',
							'uploadcare'
						) }
						placeholder="0:01"
						value={ s.video_poster_offset }
						onChange={ ( v ) =>
							update( { video_poster_offset: v.trim() } )
						}
					/>
				</Grid>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Show the Uploadcare logo in the player',
						'uploadcare'
					) }
					checked={ s.video_show_logo }
					onChange={ ( v ) => update( { video_show_logo: v } ) }
				/>
			</Section>
		</>
	);
}
