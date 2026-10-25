/**
 * Compatibility with the v3 plugin's `uploadcare/image` block.
 *
 * v3 saved static HTML: <figure class="wp-block-uploadcare-image"><img id="{mediaID}"
 * src="{cdn}/{mediaUid}/{cdnUrlModifiers}" class="uploadcare-image" alt="…"/></figure>
 * with attributes mediaID, mediaUid and cdnUrlModifiers. v4 renders on the server, so the
 * deprecation below lets the editor parse those blocks and upgrade them in place.
 */

export const v3Attributes = {
	mediaID: { type: 'number' },
	mediaUid: { type: 'string' },
	cdnUrlModifiers: { type: 'string' },
	// Read straight from the saved markup so validation matches whatever CDN host v3 used.
	src: {
		type: 'string',
		source: 'attribute',
		selector: 'img',
		attribute: 'src',
	},
	alt: {
		type: 'string',
		source: 'attribute',
		selector: 'img',
		attribute: 'alt',
		default: '',
	},
};

/**
 * Map v3 attributes to v4. The v3 values are kept so the server can tell whether the
 * block's crop is the attachment's own crop (applied once) or a block-specific one.
 *
 * @param {Object} attributes v3 attributes.
 * @return {Object} v4 attributes.
 */
export function migrateV3( attributes ) {
	const { mediaID, mediaUid, cdnUrlModifiers, alt } = attributes;
	return {
		id: Number( mediaID ) || 0,
		mediaID: Number( mediaID ) || undefined,
		mediaUid: mediaUid || undefined,
		cdnUrlModifiers: cdnUrlModifiers || undefined,
		alt: alt || '',
		size: 'large',
	};
}

/**
 * Reproduce v3's save() output so WordPress recognises existing blocks.
 *
 * @param {Object} props            Props.
 * @param {Object} props.attributes Parsed v3 attributes.
 * @return {JSX.Element} Markup.
 */
function saveV3( { attributes } ) {
	const { mediaID, src, alt } = attributes;
	return (
		<figure>
			{ mediaID ? (
				<img
					id={ mediaID }
					src={ src }
					className="uploadcare-image"
					alt={ alt }
				/>
			) : null }
		</figure>
	);
}

export const deprecated = [
	{
		attributes: v3Attributes,
		save: saveV3,
		migrate: migrateV3,
		isEligible: ( attributes ) => !! attributes.mediaID && ! attributes.id,
	},
];
