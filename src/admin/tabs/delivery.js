import { __ } from '@wordpress/i18n';
import {
	ToggleControl,
	SelectControl,
	TextControl,
	TextareaControl,
	RangeControl,
	Notice,
	ExternalLink,
} from '@wordpress/components';
import { Section, Grid } from '../fields';

export default function DeliveryTab( { settings: s, update, meta } ) {
	return (
		<>
			<Section
				title={ __( 'CDN delivery', 'uploadcare' ) }
				description={ __(
					'Files linked to Uploadcare are served from its global CDN. Nothing in your posts is rewritten in the database; turning this off instantly switches back to local URLs.',
					'uploadcare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Serve media from the Uploadcare CDN',
						'uploadcare'
					) }
					checked={ s.delivery_enabled }
					onChange={ ( v ) => update( { delivery_enabled: v } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Custom CDN domain', 'uploadcare' ) }
					help={
						<>
							{ __(
								'Leave empty to use your project CDN:',
								'uploadcare'
							) }{ ' ' }
							<code>{ meta.cdnBase }</code>.{ ' ' }
							<ExternalLink href="https://uploadcare.com/docs/delivery/cdn/#custom-cdn-cname">
								{ __( 'Set up a custom CNAME', 'uploadcare' ) }
							</ExternalLink>
						</>
					}
					placeholder="https://cdn.example.com"
					value={ s.cdn_base }
					onChange={ ( v ) => update( { cdn_base: v.trim() } ) }
				/>
			</Section>

			<Section
				title={ __( 'Optimization', 'uploadcare' ) }
				description={ __(
					'Applied to every image on the fly. Originals are never changed.',
					'uploadcare'
				) }
			>
				<Grid>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Format', 'uploadcare' ) }
						value={ s.delivery_format }
						options={ [
							{
								label: __(
									'Auto: AVIF / WebP when supported (recommended)',
									'uploadcare'
								),
								value: 'auto',
							},
							{ label: 'WebP', value: 'webp' },
							{ label: 'JPEG', value: 'jpeg' },
							{ label: 'PNG', value: 'png' },
							{
								label: __(
									'Keep original format',
									'uploadcare'
								),
								value: 'preserve',
							},
						] }
						onChange={ ( v ) => update( { delivery_format: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Quality', 'uploadcare' ) }
						value={ s.delivery_quality }
						options={ [
							{
								label: __(
									'Smart (recommended)',
									'uploadcare'
								),
								value: 'smart',
							},
							{
								label: __(
									'Smart for retina screens',
									'uploadcare'
								),
								value: 'smart_retina',
							},
							{
								label: __( 'Lightest', 'uploadcare' ),
								value: 'lightest',
							},
							{
								label: __( 'Lighter', 'uploadcare' ),
								value: 'lighter',
							},
							{
								label: __( 'Normal', 'uploadcare' ),
								value: 'normal',
							},
							{
								label: __( 'Better', 'uploadcare' ),
								value: 'better',
							},
							{
								label: __( 'Best', 'uploadcare' ),
								value: 'best',
							},
						] }
						onChange={ ( v ) => update( { delivery_quality: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Strip metadata', 'uploadcare' ) }
						value={ s.delivery_strip_meta }
						options={ [
							{
								label: __(
									'All (smallest files)',
									'uploadcare'
								),
								value: 'all',
							},
							{
								label: __(
									'Sensitive only (GPS, camera serial)',
									'uploadcare'
								),
								value: 'sensitive',
							},
							{
								label: __( 'Keep everything', 'uploadcare' ),
								value: 'none',
							},
						] }
						onChange={ ( v ) =>
							update( { delivery_strip_meta: v } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="number"
						label={ __( 'Max image width (px)', 'uploadcare' ) }
						help={ __(
							'Full-size images are capped to this.',
							'uploadcare'
						) }
						value={ s.delivery_max_width }
						onChange={ ( v ) =>
							update( {
								delivery_max_width: parseInt( v, 10 ) || 2560,
							} )
						}
					/>
				</Grid>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Progressive JPEG', 'uploadcare' ) }
					checked={ s.delivery_progressive }
					onChange={ ( v ) => update( { delivery_progressive: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Auto-rotate by EXIF orientation',
						'uploadcare'
					) }
					checked={ s.delivery_autorotate }
					onChange={ ( v ) => update( { delivery_autorotate: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Smart crop for thumbnails', 'uploadcare' ) }
					help={ __(
						'Hard-cropped sizes (like thumbnail) keep faces and main objects in frame instead of cutting the center.',
						'uploadcare'
					) }
					checked={ s.delivery_smart_crop }
					onChange={ ( v ) => update( { delivery_smart_crop: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Convert animated GIFs to video',
						'uploadcare'
					) }
					help={ __(
						'Often around 90 percent smaller. Requires a plan with GIF-to-video.',
						'uploadcare'
					) }
					checked={ s.delivery_gif2video }
					onChange={ ( v ) => update( { delivery_gif2video: v } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __(
						'Extra operations for every image',
						'uploadcare'
					) }
					help={ __(
						'Advanced. Raw Uploadcare operations appended to all image URLs, e.g. "sharp/3".',
						'uploadcare'
					) }
					value={ s.delivery_custom_ops }
					onChange={ ( v ) => update( { delivery_custom_ops: v } ) }
				/>
			</Section>

			<Section
				title={ __(
					'Responsive images and lazy loading',
					'uploadcare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Generate responsive srcset from the CDN',
						'uploadcare'
					) }
					help={ __(
						'No thumbnails are stored on disk; every width is generated on demand.',
						'uploadcare'
					) }
					checked={ s.delivery_responsive }
					onChange={ ( v ) => update( { delivery_responsive: v } ) }
				/>
				{ s.delivery_responsive && (
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Breakpoint widths (px)', 'uploadcare' ) }
						value={ s.delivery_srcset_widths }
						onChange={ ( v ) =>
							update( { delivery_srcset_widths: v } )
						}
					/>
				) }
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Lazy loading', 'uploadcare' ) }
					value={ s.delivery_lazy_load }
					options={ [
						{
							label: __(
								'Native browser lazy loading (recommended)',
								'uploadcare'
							),
							value: 'native',
						},
						{
							label: __(
								'Native + blurred placeholder (LQIP)',
								'uploadcare'
							),
							value: 'lqip',
						},
						{
							label: __(
								"Don't change WordPress behavior",
								'uploadcare'
							),
							value: 'off',
						},
					] }
					onChange={ ( v ) => update( { delivery_lazy_load: v } ) }
				/>
				{ s.delivery_lazy_load === 'lqip' && (
					<RangeControl
						__nextHasNoMarginBottom
						label={ __( 'Placeholder blur', 'uploadcare' ) }
						min={ 10 }
						max={ 200 }
						value={ s.delivery_lqip_blur }
						onChange={ ( v ) =>
							update( { delivery_lqip_blur: v } )
						}
					/>
				) }
			</Section>

			<Section title={ __( 'Coverage', 'uploadcare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Rewrite images in post content',
						'uploadcare'
					) }
					checked={ s.delivery_rewrite_content }
					onChange={ ( v ) =>
						update( { delivery_rewrite_content: v } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Rewrite the whole page (page builders, CSS backgrounds, widgets)',
						'uploadcare'
					) }
					help={ __(
						'Catches upload URLs anywhere in the HTML, including inline background images from Elementor, Divi and others. Slightly more server work per page.',
						'uploadcare'
					) }
					checked={ s.delivery_rewrite_full_page }
					onChange={ ( v ) =>
						update( { delivery_rewrite_full_page: v } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Append the original filename to CDN URLs (better image SEO)',
						'uploadcare'
					) }
					checked={ s.delivery_append_filename }
					onChange={ ( v ) =>
						update( { delivery_append_filename: v } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Serve video, audio and documents from the CDN too',
						'uploadcare'
					) }
					checked={ s.delivery_video_cdn }
					onChange={ ( v ) => update( { delivery_video_cdn: v } ) }
				/>
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Exclude', 'uploadcare' ) }
					help={ __(
						'One pattern per line, matched against filename or MIME type, e.g. *.svg, logo-*.png, image/gif.',
						'uploadcare'
					) }
					value={ s.delivery_exclude }
					onChange={ ( v ) => update( { delivery_exclude: v } ) }
				/>
				{ s.delivery_rewrite_full_page && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'If you use a page cache, clear it after saving.',
							'uploadcare'
						) }
					</Notice>
				) }
			</Section>

			<Section
				title={ __( 'Signed delivery', 'uploadcare' ) }
				description={ __(
					"Serve files from your project's secure domain with expiring tokens, so links can't be reused after they expire. Find the domain and signing secret in your Uploadcare dashboard under Delivery.",
					'uploadcare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Signed delivery', 'uploadcare' ) }
					checked={ !! s.delivery_signed }
					onChange={ ( v ) => update( { delivery_signed: v } ) }
				/>
				{ s.delivery_signed && (
					<>
						<Grid>
							<TextControl
								__nextHasNoMarginBottom
								label={ __(
									'Signed delivery domain',
									'uploadcare'
								) }
								placeholder="https://abc123defg.s.ucarecd.net"
								value={ s.delivery_signed_domain }
								onChange={ ( v ) =>
									update( {
										delivery_signed_domain: v.trim(),
									} )
								}
							/>
							<TextControl
								__nextHasNoMarginBottom
								label={ __( 'Signing secret', 'uploadcare' ) }
								type="password"
								autoComplete="new-password"
								value={ s.delivery_signed_secret }
								onChange={ ( v ) =>
									update( {
										delivery_signed_secret: v.trim(),
									} )
								}
								help={ __(
									'The signing secret from the Delivery settings. It is not your API secret key.',
									'uploadcare'
								) }
							/>
							<TextControl
								__nextHasNoMarginBottom
								type="number"
								min={ 1 }
								label={ __(
									'Token lifetime (hours)',
									'uploadcare'
								) }
								value={ Math.round(
									( s.delivery_signed_ttl || 86400 ) / 3600
								) }
								onChange={ ( v ) =>
									update( {
										delivery_signed_ttl:
											Math.max(
												1,
												parseInt( v, 10 ) || 24
											) * 3600,
									} )
								}
							/>
						</Grid>
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Page caches serve the tokens that were in the page when it was cached. Set the lifetime longer than your page cache lasts, or visitors may get expired links. Videos play as a signed MP4 instead of adaptive streaming while this is on.',
								'uploadcare'
							) }
						</Notice>
					</>
				) }
			</Section>
		</>
	);
}
