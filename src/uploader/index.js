/**
 * Shared bootstrap for the Uploadcare File Uploader inside WordPress.
 * Exposes window.uploadcareWP used by the media modal, block editor, settings and browse screens.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { cleanOps } from '../shared/ops';
import './index.scss';

const cfg = window.uploadcareConfig || { uploader: {} };
let defined = false;
let ctxCounter = 0;

function defineOnce() {
	if ( defined ) {
		return true;
	}
	const UC = window.UC;
	if ( ! UC || ! UC.defineComponents ) {
		// eslint-disable-next-line no-console
		console.error( '[Uploadcare] File Uploader library is not loaded.' );
		return false;
	}
	const locale = cfg.uploader.localeName;
	if ( locale && locale !== 'en' && window.UploadcareLocales?.[ locale ] ) {
		UC.defineLocale( locale, window.UploadcareLocales[ locale ] );
	}
	UC.defineComponents( UC );
	defined = true;
	return true;
}

function themeStyle( el ) {
	if ( cfg.theme === 'dark' ) {
		el.classList.add( 'uc-dark' );
	} else if ( cfg.theme === 'light' ) {
		el.classList.add( 'uc-light' );
	}
	const c = cfg.primaryColor;
	if ( c ) {
		for ( const scheme of [ 'light', 'dark' ] ) {
			el.style.setProperty( `--uc-primary-${ scheme }`, c );
			el.style.setProperty(
				`--uc-primary-hover-${ scheme }`,
				`color-mix(in srgb, ${ c } 85%, black)`
			);
			el.style.setProperty(
				`--uc-primary-transparent-${ scheme }`,
				`color-mix(in srgb, ${ c } 12%, transparent)`
			);
		}
	}
}

/**
 * Build a linked config/provider/solution trio.
 *
 * @param {Object}      opts
 * @param {string}      opts.solution  'regular' | 'inline' | 'minimal'
 * @param {boolean}     opts.headless  Hide the regular solution's button.
 * @param {Object}      opts.overrides Uploader config overrides (camelCase).
 * @param {HTMLElement} opts.container Where to mount (defaults to a hidden div in body).
 * @return {{ctxName:string, root:HTMLElement, config:HTMLElement, provider:HTMLElement, solution:HTMLElement, destroy:Function}|null} Handles.
 */
export function createContext( {
	solution = 'regular',
	headless = false,
	overrides = {},
	container,
} = {} ) {
	if ( ! defineOnce() ) {
		return null;
	}
	const ctxName = `uploadcare-wp-${ ++ctxCounter }`;
	const root = document.createElement( 'div' );
	root.className = 'uploadcare-wp-root';
	const config = document.createElement( 'uc-config' );
	const provider = document.createElement( 'uc-upload-ctx-provider' );
	const sol = document.createElement( `uc-file-uploader-${ solution }` );
	for ( const el of [ config, provider, sol ] ) {
		el.setAttribute( 'ctx-name', ctxName );
	}
	if ( headless ) {
		sol.setAttribute( 'headless', '' );
	}
	const conf = { ...cfg.uploader, ...overrides };
	Object.entries( conf ).forEach( ( [ k, v ] ) => {
		if ( v === '' || v === null || v === undefined ) {
			return;
		}
		config[ k ] = v;
	} );
	if ( cfg.metadata ) {
		config.metadata = () => ( {
			wp_site: cfg.site || '',
			wp_source: 'wordpress',
		} );
	}
	if ( cfg.secureUploads ) {
		// Signed uploads use a short-lived JWT. It must be set as a property (a function can't
		// be an attribute); File Uploader refreshes it shortly before it expires.
		config.authToken = async () =>
			(
				await apiFetch( {
					path: `/${ cfg.restNamespace }/token`,
				} )
			).token;
	}
	themeStyle( sol );
	root.append( config, provider, sol );
	( container || document.body ).appendChild( root );
	return {
		ctxName,
		root,
		config,
		provider,
		solution: sol,
		destroy: () => root.remove(),
	};
}

/**
 * Get the uploader API once the provider is upgraded.
 *
 * @param {HTMLElement} provider
 * @return {Promise<Object>} API.
 */
export async function getApi( provider ) {
	await window.customElements.whenDefined( 'uc-upload-ctx-provider' );
	// The provider needs a tick to initialise its context.
	for ( let i = 0; i < 20; i++ ) {
		try {
			const api = provider.getAPI();
			if ( api ) {
				return api;
			}
		} catch ( e ) {}
		await new Promise( ( r ) => setTimeout( r, 50 ) );
	}
	throw new Error( 'Uploadcare uploader did not initialise.' );
}

/**
 * Map uploader output entries to the payload our REST endpoint expects.
 *
 * @param {Array} entries OutputFileEntry[]
 * @return {Array} Files.
 */
export function toFiles( entries ) {
	return ( entries || [] )
		.filter(
			( e ) => e && e.uuid && ( e.status === 'success' || e.isSuccess )
		)
		.map( ( e ) => ( {
			uuid: e.uuid,
			cdnUrl: e.cdnUrl,
			cdnUrlModifiers: e.cdnUrlModifiers || '',
			name: e.name,
			fileInfo: e.fileInfo
				? {
						uuid: e.uuid,
						original_filename:
							e.fileInfo.originalFilename || e.name,
						size: e.fileInfo.size || e.size,
						mime_type: e.fileInfo.mimeType || e.mimeType,
						is_image: !! e.fileInfo.isImage,
						image_info: e.fileInfo.imageInfo || null,
				  }
				: null,
		} ) );
}

/**
 * Create WP attachments from uploaded files.
 *
 * @param {Array}  files  From toFiles().
 * @param {number} postId Parent post.
 * @return {Promise<{attachments:Array, errors:Array}>} Result.
 */
export function createAttachments( files, postId = 0 ) {
	if ( ! files.length ) {
		return Promise.resolve( { attachments: [], errors: [] } );
	}
	return apiFetch( {
		path: `/${ cfg.restNamespace }/attachments`,
		method: 'POST',
		data: { files, post_id: postId || 0 },
	} );
}

/**
 * Open the uploader modal and resolve with created attachments (wp.media JSON).
 *
 * @param {Object} opts
 * @param {Object} opts.overrides Uploader config overrides.
 * @param {number} opts.postId    Parent post ID.
 * @return {Promise<Array>} Attachments (empty if cancelled).
 */
export function open( { overrides = {}, postId = 0 } = {} ) {
	return new Promise( ( resolve, reject ) => {
		const ctx = createContext( {
			solution: 'regular',
			headless: true,
			overrides,
		} );
		if ( ! ctx ) {
			reject(
				new Error( __( 'The uploader failed to load.', 'uploadcare' ) )
			);
			return;
		}
		let settled = false;
		const finish = async ( entries ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			try {
				const res = await createAttachments(
					toFiles( entries ),
					postId
				);
				if ( res.errors?.length ) {
					notify(
						res.errors.map( ( e ) => e.message ).join( ' ' ),
						'error'
					);
				}
				resolve( res.attachments || [] );
			} catch ( e ) {
				notify( e.message || String( e ), 'error' );
				reject( e );
			} finally {
				setTimeout( ctx.destroy, 300 );
			}
		};
		getApi( ctx.provider )
			.then( ( api ) => {
				ctx.provider.addEventListener( 'done-click', ( e ) =>
					finish( e.detail?.successEntries || e.detail?.allEntries )
				);
				ctx.provider.addEventListener( 'modal-close', ( e ) => {
					if ( e.detail?.hasActiveModals ) {
						return;
					}
					// Closing after uploads succeeded counts as done; otherwise cancel.
					setTimeout( () => {
						if ( settled ) {
							return;
						}
						const state = api.getOutputCollectionState();
						if (
							state.successCount > 0 &&
							state.uploadingCount === 0
						) {
							finish( [ ...state.successEntries ] );
						} else {
							settled = true;
							ctx.destroy();
							resolve( [] );
						}
					}, 50 );
				} );
				api.initFlow();
			} )
			.catch( ( e ) => {
				ctx.destroy();
				reject( e );
			} );
	} );
}

/**
 * Mount an inline uploader in a container; calls onAttachments for each completed batch.
 *
 * @param {HTMLElement} container
 * @param {Object}      opts
 * @param {Function}    opts.onAttachments Callback(attachments).
 * @param {Function}    opts.onStatus      Callback(text).
 * @param {number}      opts.postId        Parent post.
 * @param {Object}      opts.overrides     Overrides.
 * @return {Function} Unmount.
 */
export function mountInline(
	container,
	{ onAttachments, onStatus, postId = 0, overrides = {} } = {}
) {
	const ctx = createContext( { solution: 'inline', container, overrides } );
	if ( ! ctx ) {
		container.textContent = __(
			'The uploader failed to load.',
			'uploadcare'
		);
		return () => {};
	}
	const handled = new Set();
	const process = async ( entries ) => {
		const fresh = toFiles( entries ).filter(
			( f ) => ! handled.has( f.uuid )
		);
		if ( ! fresh.length ) {
			return;
		}
		fresh.forEach( ( f ) => handled.add( f.uuid ) );
		onStatus?.( __( 'Adding to Media Library…', 'uploadcare' ) );
		try {
			const res = await createAttachments( fresh, postId );
			onStatus?.(
				res.errors?.length
					? res.errors.map( ( e ) => e.message ).join( ' ' )
					: ''
			);
			onAttachments?.( res.attachments || [] );
		} catch ( e ) {
			fresh.forEach( ( f ) => handled.delete( f.uuid ) );
			onStatus?.( e.message || String( e ) );
		}
	};
	getApi( ctx.provider ).then( ( api ) => {
		ctx.provider.addEventListener( 'done-click', ( e ) => {
			process( e.detail?.successEntries ).then( () =>
				api.removeAllFiles()
			);
		} );
		ctx.provider.addEventListener( 'common-upload-success', ( e ) => {
			// Inline mode: add files as soon as the batch finishes, no Done click needed.
			process( e.detail?.successEntries );
		} );
	} );
	return ctx.destroy;
}

/**
 * Open the Uploadcare image editor for a file already on Uploadcare.
 *
 * @param {Object} opts
 * @param {string} opts.uuid  File UUID.
 * @param {string} opts.ops   Ops to start from (loaded into the editor so they can be refined).
 * @param {string} opts.title Accessible dialog label.
 * @return {Promise<string|null>} New ops ('' when every edit was undone), or null if cancelled.
 */
export function editImage( { uuid, ops = '', title = '' } ) {
	return new Promise( ( resolve, reject ) => {
		if ( ! defineOnce() ) {
			reject(
				new Error(
					__( 'The image editor failed to load.', 'uploadcare' )
				)
			);
			return;
		}
		const ctxName = `uploadcare-wp-editor-${ ++ctxCounter }`;
		const base = new URL(
			String( cfg.uploader.cdnCname || 'https://ucarecdn.com/' ).replace(
				/\/?$/,
				'/'
			)
		);
		const start = cleanOps( ops );
		const cdnUrl = new URL(
			`${ uuid }/${ start ? `-/${ start }/` : '' }`,
			base
		).toString();

		const modal = document.createElement( 'div' );
		modal.className = 'uploadcare-editor-modal';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		modal.setAttribute(
			'aria-label',
			title || __( 'Edit image with Uploadcare', 'uploadcare' )
		);
		modal.tabIndex = -1;
		const frame = document.createElement( 'div' );
		frame.className = 'uploadcare-editor-modal__frame';

		const config = document.createElement( 'uc-config' );
		config.setAttribute( 'ctx-name', ctxName );
		Object.entries( cfg.uploader ).forEach( ( [ k, v ] ) => {
			if ( v !== '' && v !== null && v !== undefined ) {
				config[ k ] = v;
			}
		} );
		const editor = document.createElement( 'uc-cloud-image-editor' );
		editor.setAttribute( 'ctx-name', ctxName );
		editor.setAttribute( 'uuid', uuid );
		editor.setAttribute( 'cdn-url', cdnUrl );
		editor.setAttribute(
			'tabs',
			cfg.uploader.cloudImageEditorTabs || 'crop, tuning, filters'
		);
		if ( cfg.uploader.cropPreset ) {
			editor.setAttribute( 'crop-preset', cfg.uploader.cropPreset );
		}
		themeStyle( editor );

		frame.append( config, editor );
		modal.append( frame );
		const previousFocus = modal.ownerDocument.activeElement;
		let settled = false;
		const close = ( value ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			document.removeEventListener( 'keydown', onKey, true );
			modal.remove();
			previousFocus?.focus?.();
			resolve( value );
		};
		const onKey = ( e ) => {
			if ( e.key === 'Escape' ) {
				e.stopPropagation();
				close( null );
			}
		};
		editor.addEventListener( 'apply', ( e ) =>
			close( cleanOps( e.detail?.cdnUrlModifiers ) )
		);
		editor.addEventListener( 'cancel', () => close( null ) );
		modal.addEventListener( 'click', ( e ) => {
			if ( e.target === modal ) {
				close( null );
			}
		} );
		document.addEventListener( 'keydown', onKey, true );
		document.body.appendChild( modal );
		modal.focus();
	} );
}

/**
 * Lightweight notice helper usable on any admin screen.
 *
 * @param {string} message
 * @param {string} type    'success'|'error'|'info'
 */
export function notify( message, type = 'info' ) {
	if ( ! message ) {
		return;
	}
	const notices = window.wp?.data?.dispatch?.( 'core/notices' );
	if (
		notices &&
		document.querySelector(
			'.block-editor, .edit-post-layout, .editor-editor-interface'
		)
	) {
		notices.createNotice( type, message, {
			type: 'snackbar',
			isDismissible: true,
		} );
		return;
	}
	const el = document.createElement( 'div' );
	el.className = `uploadcare-toast uploadcare-toast--${ type }`;
	el.setAttribute( 'role', type === 'error' ? 'alert' : 'status' );
	el.textContent = message;
	document.body.appendChild( el );
	setTimeout( () => el.classList.add( 'is-leaving' ), 4500 );
	setTimeout( () => el.remove(), 5000 );
}

export const config = cfg;

window.uploadcareWP = {
	open,
	editImage,
	cleanOps,
	mountInline,
	createAttachments,
	createContext,
	getApi,
	toFiles,
	notify,
	config: cfg,
};
