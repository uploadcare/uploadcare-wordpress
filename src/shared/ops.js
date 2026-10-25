/**
 * Clean CDN URL modifiers into an ops chain: no "-/" prefix, no trailing slash and no bare
 * "preview", which the image editor always appends and delivery replaces with its own sizing.
 *
 * @param {string} modifiers CDN URL modifiers, e.g. "-/crop/1:1/center/-/preview/".
 * @return {string} Ops, e.g. "crop/1:1/center".
 */
export function cleanOps( modifiers ) {
	return String( modifiers || '' )
		.split( '/-/' )
		.map( ( op ) => op.replace( /^-\//, '' ).replace( /^\/+|\/+$/g, '' ) )
		.filter( ( op ) => op && op !== '-' && op !== 'preview' )
		.join( '/-/' );
}
