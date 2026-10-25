// Copies the Uploadcare File Uploader bundle into assets/vendor/uploader so it is served locally
// (WordPress.org guideline 8 forbids loading JS from third-party CDNs).
import { cpSync, mkdirSync, readFileSync, writeFileSync, existsSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );
const pkg = join( root, 'node_modules/@uploadcare/file-uploader' );
const out = join( root, 'assets/vendor/uploader' );
if ( ! existsSync( pkg ) ) {
	console.error( 'Run npm install first.' );
	process.exit( 1 );
}
rmSync( out, { recursive: true, force: true } );
mkdirSync( join( out, 'locales' ), { recursive: true } );
for ( const f of [ 'file-uploader.iife.min.js', 'uc-file-uploader-regular.min.css', 'uc-file-uploader-inline.min.css', 'uc-file-uploader-minimal.min.css', 'uc-basic.min.css' ] ) {
	cpSync( join( pkg, 'web', f ), join( out, f ) );
}
cpSync( join( pkg, 'LICENSE' ), join( out, 'LICENSE' ) );
// Locales are ES modules ("var e={...};export{e as default}"). Convert each to a classic script that registers on window.
const locDir = join( pkg, 'dist/locales/file-uploader' );
const { readdirSync } = await import( 'node:fs' );
for ( const f of readdirSync( locDir ).filter( ( n ) => n.endsWith( '.js' ) ) ) {
	const id = f.replace( /\.js$/, '' );
	let src = readFileSync( join( locDir, f ), 'utf8' );
	src = src.replace( /export\s*\{\s*(\w+)\s+as\s+default\s*\};?\s*$/m, `(window.UploadcareLocales=window.UploadcareLocales||{})[${ JSON.stringify( id ) }]=$1;` );
	writeFileSync( join( out, 'locales', f ), `(function(){${ src }})();\n` );
}
// Uploadcare video player (uc-video): self-contained UMD build (Video.js + HLS), served locally too.
const videoPkg = join( root, 'node_modules/@uploadcare/uc-video' );
const videoOut = join( root, 'assets/vendor/uc-video' );
rmSync( videoOut, { recursive: true, force: true } );
mkdirSync( videoOut, { recursive: true } );
cpSync( join( videoPkg, 'dist/uc-video.umd.cjs' ), join( videoOut, 'uc-video.min.js' ) );
cpSync( join( videoPkg, 'dist/uc-video.css' ), join( videoOut, 'uc-video.css' ) );
cpSync( join( videoPkg, 'LICENSE' ), join( videoOut, 'LICENSE' ) );
const videoVersion = JSON.parse( readFileSync( join( videoPkg, 'package.json' ), 'utf8' ) ).version;
writeFileSync( join( videoOut, 'VERSION' ), videoVersion + '\n' );
console.log( `Copied @uploadcare/uc-video ${ videoVersion } to assets/vendor/uc-video` );

const version = JSON.parse( readFileSync( join( pkg, 'package.json' ), 'utf8' ) ).version;
writeFileSync( join( out, 'VERSION' ), version + '\n' );
console.log( `Copied @uploadcare/file-uploader ${ version } to assets/vendor/uploader` );
