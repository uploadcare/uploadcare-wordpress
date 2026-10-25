/**
 * Structured image transformations <-> Uploadcare CDN operation string.
 */
import { __ } from '@wordpress/i18n';
import {
	PanelBody,
	RangeControl,
	SelectControl,
	ToggleControl,
	TextControl,
	Button,
	Flex,
	FlexItem,
} from '@wordpress/components';

export const FILTERS = [
	'adaris',
	'briaril',
	'calarel',
	'carris',
	'cynarel',
	'cyren',
	'elmet',
	'elonni',
	'enzana',
	'erydark',
	'fenralan',
	'ferand',
	'galen',
	'gavin',
	'gethriel',
	'iorill',
	'iothari',
	'iselva',
	'jadis',
	'lavra',
	'misiara',
	'namala',
	'nerion',
	'nethari',
	'pamaya',
	'sarnar',
	'sedis',
	'sewen',
	'sorahel',
	'sorlen',
	'tarian',
	'thellassan',
	'varriel',
	'varven',
	'vevera',
	'virkas',
	'yedis',
	'yllara',
	'zatvel',
	'zevcen',
];

export const EMPTY = {
	crop: '',
	cropAlign: 'center',
	rotate: 0,
	flip: false,
	mirror: false,
	enhance: 0,
	sharp: 0,
	blur: 0,
	grayscale: false,
	invert: false,
	filter: '',
	filterAmount: 100,
	zoomObjects: 0,
	borderRadius: '',
	custom: '',
};

/**
 * Build the op chain (no leading "-/", ops joined with "/-/").
 *
 * @param {Object} t Transforms.
 * @return {string} Ops.
 */
export function toOps( t = {} ) {
	const v = { ...EMPTY, ...t };
	const ops = [];
	if ( v.crop ) {
		if ( v.cropAlign === 'face' ) {
			ops.push( `crop/face/${ v.crop }` );
		} else {
			ops.push( `crop/${ v.crop }/${ v.cropAlign || 'center' }` );
		}
	}
	if ( v.zoomObjects > 0 ) {
		ops.push( `zoom_objects/${ v.zoomObjects }` );
	}
	if ( v.rotate ) {
		ops.push( `rotate/${ v.rotate }` );
	}
	if ( v.flip ) {
		ops.push( 'flip' );
	}
	if ( v.mirror ) {
		ops.push( 'mirror' );
	}
	if ( v.enhance > 0 ) {
		ops.push( `enhance/${ v.enhance }` );
	}
	if ( v.sharp > 0 ) {
		ops.push( `sharp/${ v.sharp }` );
	}
	if ( v.blur > 0 ) {
		ops.push( `blur/${ v.blur }` );
	}
	if ( v.grayscale ) {
		ops.push( 'grayscale' );
	}
	if ( v.invert ) {
		ops.push( 'invert' );
	}
	if ( v.filter ) {
		ops.push( `filter/${ v.filter }/${ v.filterAmount ?? 100 }` );
	}
	// Only well-formed radii ("24", "50p", "10,20,30,40"); anything else would make the CDN reject the image.
	const radius = String( v.borderRadius || '' ).replace( /\s+/g, '' );
	if ( /^\d{1,4}p?(,\d{1,4}p?){0,3}$/.test( radius ) ) {
		ops.push( `border_radius/${ radius }` );
	}
	if ( v.custom ) {
		String( v.custom )
			.replace( /^-\//, '' )
			.split( /\/-\/|\n/ )
			.map( ( s ) => s.trim().replace( /^\/+|\/+$/g, '' ) )
			.filter( Boolean )
			.forEach( ( s ) => ops.push( s ) );
	}
	return ops.join( '/-/' );
}

export function hasTransforms( t ) {
	return toOps( t ) !== '';
}

/**
 * Inspector panel with transformation controls.
 *
 * @param {Object}   props
 * @param {Object}   props.value       Transforms.
 * @param {Function} props.onChange    Callback(newTransforms).
 * @param {string}   props.preview     Optional preview URL.
 * @param {boolean}  props.initialOpen
 * @param {string}   [props.title]     Panel title.
 * @return {JSX.Element} Panel.
 */
export function TransformsPanel( {
	value,
	onChange,
	preview,
	initialOpen = true,
	title,
} ) {
	const v = { ...EMPTY, ...( value || {} ) };
	const set = ( patch ) => onChange( { ...v, ...patch } );
	return (
		<PanelBody
			title={ title || __( 'Uploadcare transformations', 'uploadcare' ) }
			initialOpen={ initialOpen }
			className="uploadcare-transforms"
		>
			{ preview && (
				<div className="uploadcare-transforms__preview">
					<img src={ preview } alt="" />
				</div>
			) }
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Crop to aspect ratio', 'uploadcare' ) }
				value={ v.crop }
				options={ [
					{ label: __( 'No crop', 'uploadcare' ), value: '' },
					{ label: '1:1', value: '1:1' },
					{ label: '4:3', value: '4:3' },
					{ label: '3:2', value: '3:2' },
					{ label: '16:9', value: '16:9' },
					{ label: '21:9', value: '21:9' },
					{ label: '3:4', value: '3:4' },
					{ label: '2:3', value: '2:3' },
					{ label: '9:16', value: '9:16' },
				] }
				onChange={ ( crop ) => set( { crop } ) }
			/>
			{ v.crop && (
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Crop focus', 'uploadcare' ) }
					value={ v.cropAlign }
					options={ [
						{
							label: __( 'Center', 'uploadcare' ),
							value: 'center',
						},
						{
							label: __( 'Faces (AI)', 'uploadcare' ),
							value: 'face',
						},
						{ label: __( 'Top', 'uploadcare' ), value: 'top' },
						{
							label: __( 'Bottom', 'uploadcare' ),
							value: 'bottom',
						},
						{ label: __( 'Left', 'uploadcare' ), value: 'left' },
						{ label: __( 'Right', 'uploadcare' ), value: 'right' },
					] }
					onChange={ ( cropAlign ) => set( { cropAlign } ) }
				/>
			) }
			<RangeControl
				__nextHasNoMarginBottom
				label={ __( 'Auto-enhance', 'uploadcare' ) }
				value={ v.enhance }
				min={ 0 }
				max={ 100 }
				onChange={ ( enhance ) => set( { enhance: enhance || 0 } ) }
			/>
			<RangeControl
				__nextHasNoMarginBottom
				label={ __( 'Sharpen', 'uploadcare' ) }
				value={ v.sharp }
				min={ 0 }
				max={ 20 }
				onChange={ ( sharp ) => set( { sharp: sharp || 0 } ) }
			/>
			<RangeControl
				__nextHasNoMarginBottom
				label={ __( 'Blur', 'uploadcare' ) }
				value={ v.blur }
				min={ 0 }
				max={ 100 }
				onChange={ ( blur ) => set( { blur: blur || 0 } ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Filter', 'uploadcare' ) }
				value={ v.filter }
				options={ [
					{ label: __( 'None', 'uploadcare' ), value: '' },
					...FILTERS.map( ( f ) => ( { label: f, value: f } ) ),
				] }
				onChange={ ( filter ) => set( { filter } ) }
			/>
			{ v.filter && (
				<RangeControl
					__nextHasNoMarginBottom
					label={ __( 'Filter strength', 'uploadcare' ) }
					value={ v.filterAmount }
					min={ 0 }
					max={ 200 }
					onChange={ ( filterAmount ) =>
						set( { filterAmount: filterAmount ?? 100 } )
					}
				/>
			) }
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Grayscale', 'uploadcare' ) }
				checked={ v.grayscale }
				onChange={ ( grayscale ) => set( { grayscale } ) }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Invert colors', 'uploadcare' ) }
				checked={ v.invert }
				onChange={ ( invert ) => set( { invert } ) }
			/>
			<Flex>
				<FlexItem>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Rotate', 'uploadcare' ) }
						value={ String( v.rotate ) }
						options={ [ '0', '90', '180', '270' ].map( ( d ) => ( {
							label: `${ d }°`,
							value: d,
						} ) ) }
						onChange={ ( rotate ) =>
							set( { rotate: parseInt( rotate, 10 ) || 0 } )
						}
					/>
				</FlexItem>
			</Flex>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Flip vertically', 'uploadcare' ) }
				checked={ v.flip }
				onChange={ ( flip ) => set( { flip } ) }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Mirror horizontally', 'uploadcare' ) }
				checked={ v.mirror }
				onChange={ ( mirror ) => set( { mirror } ) }
			/>
			<RangeControl
				__nextHasNoMarginBottom
				label={ __( 'Zoom to main object (AI)', 'uploadcare' ) }
				value={ v.zoomObjects }
				min={ 0 }
				max={ 100 }
				onChange={ ( zoomObjects ) =>
					set( { zoomObjects: zoomObjects || 0 } )
				}
			/>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Rounded corners', 'uploadcare' ) }
				help={ __(
					'Pixels or percent, e.g. 24 or 50p for a circle.',
					'uploadcare'
				) }
				value={ v.borderRadius }
				onChange={ ( borderRadius ) => set( { borderRadius } ) }
			/>
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'Custom operations', 'uploadcare' ) }
				help={ __(
					'Advanced: raw Uploadcare operations, separated by /-/, e.g. "setfill/ffffff/-/trim".',
					'uploadcare'
				) }
				value={ v.custom }
				onChange={ ( custom ) => set( { custom } ) }
			/>
			{ hasTransforms( v ) && (
				<Button
					variant="secondary"
					isDestructive
					onClick={ () => onChange( { ...EMPTY } ) }
					__next40pxDefaultSize
				>
					{ __( 'Reset transformations', 'uploadcare' ) }
				</Button>
			) }
		</PanelBody>
	);
}
