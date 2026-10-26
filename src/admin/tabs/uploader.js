import { __ } from '@wordpress/i18n';
import {
	ToggleControl,
	CheckboxControl,
	TextControl,
	SelectControl,
	Button,
	ColorPalette,
	BaseControl,
} from '@wordpress/components';
import { Section, Grid } from '../fields';

const SOURCES = [
	[ 'local', __( 'Device', 'uploadcare' ) ],
	[ 'url', __( 'Link (URL)', 'uploadcare' ) ],
	[ 'camera', __( 'Camera', 'uploadcare' ) ],
	[ 'dropbox', 'Dropbox' ],
	[ 'dropboxchooser', __( 'Dropbox Chooser', 'uploadcare' ) ],
	[ 'gdrive', 'Google Drive' ],
	[ 'gphotos', 'Google Photos' ],
	[ 'onedrive', 'OneDrive' ],
	[ 'box', 'Box' ],
	[ 'facebook', 'Facebook' ],
];

export default function UploaderTab( { settings: s, update, meta } ) {
	const toggleSource = ( id, on ) => {
		const list = new Set( s.uploader_sources );
		if ( on ) {
			list.add( id );
		} else {
			list.delete( id );
		}
		update( {
			uploader_sources: SOURCES.map( ( [ k ] ) => k ).filter( ( k ) =>
				list.has( k )
			),
		} );
	};

	const preview = () => {
		const overrides = {
			sourceList: s.uploader_sources.join( ', ' ),
			multiple: s.uploader_multiple,
			imgOnly: s.uploader_img_only,
			accept: s.uploader_accept,
			maxLocalFileSizeBytes: s.uploader_max_file_size_mb
				? s.uploader_max_file_size_mb * 1024 * 1024
				: 0,
			imageShrink: s.uploader_image_shrink,
			cropPreset: s.uploader_crop_preset,
			useCloudImageEditor: s.uploader_cloud_editor,
			cloudImageEditorTabs: s.uploader_cloud_editor_tabs,
			cameraMirror: s.uploader_camera_mirror,
			removeCopyright: s.uploader_remove_copyright,
		};
		// Preview with unsaved settings; files uploaded here are added to the Media Library.
		window.uploadcareWP.open( { overrides } ).then( ( atts ) => {
			if ( atts.length ) {
				window.uploadcareWP.notify(
					__(
						'Uploaded files were added to the Media Library.',
						'uploadcare'
					),
					'success'
				);
			}
		} );
	};

	return (
		<>
			<Section
				title={ __( 'Where the uploader appears', 'uploadcare' ) }
				footer={
					<Button
						variant="secondary"
						onClick={ preview }
						disabled={ ! s.public_key }
						__next40pxDefaultSize
					>
						{ __(
							'Try the uploader with these settings',
							'uploadcare'
						) }
					</Button>
				}
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Enable the Uploadcare uploader',
						'uploadcare'
					) }
					checked={ s.uploader_enabled }
					onChange={ ( v ) => update( { uploader_enabled: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Use it for "Upload files" in the media modal',
						'uploadcare'
					) }
					help={ __(
						'When off, Uploadcare gets its own tab next to the WordPress uploader.',
						'uploadcare'
					) }
					checked={ s.uploader_replace_core }
					onChange={ ( v ) => update( { uploader_replace_core: v } ) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Block editor integration', 'uploadcare' ) }
					help={ __(
						'Adds the Uploadcare Image block and a transformations panel to the Image block.',
						'uploadcare'
					) }
					checked={ s.uploader_block_editor }
					onChange={ ( v ) => update( { uploader_block_editor: v } ) }
				/>
			</Section>

			<Section
				title={ __( 'Upload sources', 'uploadcare' ) }
				description={ __(
					'Order follows the list below.',
					'uploadcare'
				) }
			>
				<div className="uploadcare-checkbox-grid">
					{ SOURCES.map( ( [ id, label ] ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ id }
							label={ label }
							checked={ s.uploader_sources.includes( id ) }
							onChange={ ( v ) => toggleSource( id, v ) }
						/>
					) ) }
				</div>
			</Section>

			<Section title={ __( 'Files', 'uploadcare' ) }>
				<Grid>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Allow multiple files', 'uploadcare' ) }
						checked={ s.uploader_multiple }
						onChange={ ( v ) => update( { uploader_multiple: v } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Images only', 'uploadcare' ) }
						checked={ s.uploader_img_only }
						onChange={ ( v ) => update( { uploader_img_only: v } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Accepted file types', 'uploadcare' ) }
						help={ __(
							'Same as the HTML accept attribute, e.g. image/*,.pdf. Empty allows everything.',
							'uploadcare'
						) }
						value={ s.uploader_accept }
						onChange={ ( v ) => update( { uploader_accept: v } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						type="number"
						min={ 0 }
						label={ __( 'Max file size (MB)', 'uploadcare' ) }
						help={ __(
							'0 = no limit (up to your Uploadcare plan).',
							'uploadcare'
						) }
						value={ s.uploader_max_file_size_mb }
						onChange={ ( v ) =>
							update( {
								uploader_max_file_size_mb:
									parseInt( v, 10 ) || 0,
							} )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __(
							'Resize images before upload',
							'uploadcare'
						) }
						help={ __(
							'Shrinks large photos in the browser, e.g. "2560x2560 85%". Saves bandwidth on mobile.',
							'uploadcare'
						) }
						placeholder="2560x2560 85%"
						value={ s.uploader_image_shrink }
						onChange={ ( v ) =>
							update( { uploader_image_shrink: v } )
						}
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Store uploaded files', 'uploadcare' ) }
						value={ s.uploader_store }
						options={ [
							{
								label: __(
									'Use project setting (auto)',
									'uploadcare'
								),
								value: 'auto',
							},
							{
								label: __( 'Always store', 'uploadcare' ),
								value: '1',
							},
						] }
						onChange={ ( v ) => update( { uploader_store: v } ) }
					/>
				</Grid>
			</Section>

			<Section title={ __( 'Image editor', 'uploadcare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Let users crop, rotate and apply filters before inserting',
						'uploadcare'
					) }
					checked={ s.uploader_cloud_editor }
					onChange={ ( v ) => update( { uploader_cloud_editor: v } ) }
				/>
				{ s.uploader_cloud_editor && (
					<Grid>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Editor tabs', 'uploadcare' ) }
							help="crop, tuning, filters"
							value={ s.uploader_cloud_editor_tabs }
							onChange={ ( v ) =>
								update( { uploader_cloud_editor_tabs: v } )
							}
						/>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Crop presets', 'uploadcare' ) }
							help={ __(
								'Comma-separated aspect ratios, e.g. "free, 1:1, 16:9".',
								'uploadcare'
							) }
							value={ s.uploader_crop_preset }
							onChange={ ( v ) =>
								update( { uploader_crop_preset: v } )
							}
						/>
					</Grid>
				) }
			</Section>

			<Section title={ __( 'Look and language', 'uploadcare' ) }>
				<Grid>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Theme', 'uploadcare' ) }
						value={ s.uploader_theme }
						options={ [
							{
								label: __( 'Match system', 'uploadcare' ),
								value: 'auto',
							},
							{
								label: __( 'Light', 'uploadcare' ),
								value: 'light',
							},
							{
								label: __( 'Dark', 'uploadcare' ),
								value: 'dark',
							},
						] }
						onChange={ ( v ) => update( { uploader_theme: v } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Language', 'uploadcare' ) }
						value={ s.uploader_locale }
						options={ [
							{
								label: __( 'Same as WordPress', 'uploadcare' ),
								value: 'auto',
							},
							...( meta.locales || [] ).map( ( l ) => ( {
								label: l,
								value: l,
							} ) ),
						] }
						onChange={ ( v ) => update( { uploader_locale: v } ) }
					/>
				</Grid>
				<BaseControl
					__nextHasNoMarginBottom
					label={ __( 'Accent color', 'uploadcare' ) }
					id="uc-accent"
				>
					<ColorPalette
						value={ s.uploader_primary_color || undefined }
						colors={ [
							{ name: 'WordPress', color: '#2271b1' },
							{ name: 'Uploadcare', color: '#002fff' },
							{ name: 'Green', color: '#00a32a' },
							{ name: 'Purple', color: '#7e3bd0' },
							{ name: 'Black', color: '#1e1e1e' },
						] }
						onChange={ ( v ) =>
							update( { uploader_primary_color: v || '' } )
						}
					/>
				</BaseControl>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Mirror the camera preview', 'uploadcare' ) }
					checked={ s.uploader_camera_mirror }
					onChange={ ( v ) =>
						update( { uploader_camera_mirror: v } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Hide "Powered by Uploadcare"', 'uploadcare' ) }
					help={ __( 'Available on paid plans.', 'uploadcare' ) }
					checked={ s.uploader_remove_copyright }
					onChange={ ( v ) =>
						update( { uploader_remove_copyright: v } )
					}
				/>
			</Section>

			<Section title={ __( 'Security', 'uploadcare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Signed uploads', 'uploadcare' ) }
					help={ __(
						'Each upload carries a short-lived token from this site, so only signed-in authors can upload to your project. Turn on "Signed uploads" in your Uploadcare project too.',
						'uploadcare'
					) }
					checked={ s.uploader_secure_uploads }
					onChange={ ( v ) =>
						update( { uploader_secure_uploads: v } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Tag uploads with site metadata',
						'uploadcare'
					) }
					help={ __(
						'Adds wp_site to each file so you can tell where it came from in the Uploadcare dashboard.',
						'uploadcare'
					) }
					checked={ s.uploader_metadata }
					onChange={ ( v ) => update( { uploader_metadata: v } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Tags for new uploads', 'uploadcare' ) }
					value={ s.uploader_tags }
					onChange={ ( v ) => update( { uploader_tags: v } ) }
					help={ __(
						"Comma-separated. {site} becomes this site's host name. Use letters, numbers, dots, hyphens and underscores; Uploadcare stores tags in lowercase.",
						'uploadcare'
					) }
				/>
			</Section>
		</>
	);
}
