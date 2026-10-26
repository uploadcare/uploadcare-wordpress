/**
 * Media modal + Media Library screen integration.
 */
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import './index.scss';

const media = window.wp?.media;
const UC = window.uploadcareWP;

if ( media && UC ) {
	const cfg = UC.config;

	/**
	 * Add newly created attachments to a frame's library and selection.
	 *
	 * @param {Object} frame       wp.media frame.
	 * @param {Array}  attachments wp.media attachment JSON.
	 */
	const injectIntoFrame = ( frame, attachments ) => {
		if ( ! attachments.length ) {
			return;
		}
		const models = attachments.map( ( a ) =>
			media.model.Attachment.create( a )
		);
		const state = frame.state();
		const library = state?.get?.( 'library' );
		const selection = state?.get?.( 'selection' );
		models.forEach( ( m ) => {
			library?.add?.( m, { at: 0 } );
		} );
		if ( selection ) {
			if ( selection.multiple ) {
				selection.add( models );
			} else {
				selection.reset( models.slice( -1 ) );
			}
		}
		if ( frame.content?.mode ) {
			frame.content.mode( 'browse' );
		}
		// Refresh any other open library collections (e.g. grid mode).
		media.frames?.browse
			?.state?.()
			?.get?.( 'library' )
			?.add?.( models, { at: 0 } );
	};

	/** Inline uploader view rendered inside the modal. */
	const UploadcareView = media.View.extend( {
		className: 'uploadcare-modal-tab',
		template: media.template( 'uploadcare-tab' ),
		initialize() {
			this.unmount = null;
		},
		render() {
			this.$el.html( this.template( {} ) );
			const target = this.el.querySelector( '.uploadcare-tab__uploader' );
			const status = this.el.querySelector( '.uploadcare-tab__status' );
			const library = this.controller.state()?.get?.( 'library' );
			const type = library?.props?.get?.( 'type' );
			const overrides = {};
			if (
				type === 'image' ||
				( Array.isArray( type ) &&
					type.every( ( t ) => String( t ).startsWith( 'image' ) ) )
			) {
				overrides.imgOnly = true;
			}
			const multiple = this.controller.state()?.get?.( 'multiple' );
			if ( multiple === false ) {
				overrides.multiple = false;
			}
			this.unmount = UC.mountInline( target, {
				postId: media.view.settings?.post?.id || 0,
				overrides,
				onStatus: ( text ) => {
					status.textContent = text || '';
				},
				onAttachments: ( attachments ) =>
					injectIntoFrame( this.controller, attachments ),
			} );
			return this;
		},
		remove() {
			this.unmount?.();
			return media.View.prototype.remove.apply( this, arguments );
		},
	} );

	const tabLabel = cfg.replaceCore
		? __( 'Upload files', 'uploadcare' )
		: __( 'Uploadcare', 'uploadcare' );
	const renderTab = function () {
		this.$el?.removeClass?.( 'hide-toolbar' );
		this.content.set( new UploadcareView( { controller: this } ) );
	};

	// Patch Select in place so Post/Gutenberg frames (which extend it) inherit the tab.
	const Select = media.view.MediaFrame.Select;
	const origRouter = Select.prototype.browseRouter;
	const origBind = Select.prototype.bindHandlers;
	Select.prototype.browseRouter = function ( routerView ) {
		origRouter.apply( this, arguments );
		if ( cfg.replaceCore ) {
			routerView.set( 'upload', { text: tabLabel, priority: 20 } );
		} else {
			routerView.set( 'uploadcare', { text: tabLabel, priority: 30 } );
		}
	};
	Select.prototype.bindHandlers = function () {
		origBind.apply( this, arguments );
		this.on( 'content:render:uploadcare', renderTab, this );
		if ( cfg.replaceCore ) {
			// Swap the core "Upload files" content for the Uploadcare uploader.
			this.off( 'content:render:upload', this.uploadContent, this );
			this.on( 'content:render:upload', renderTab, this );
		}
	};

	/* ---------------------------------------------------------------- */
	/* Grid mode: Uploadcare status filter                                */
	/* ---------------------------------------------------------------- */
	const Filters = media.view.AttachmentFilters;
	if ( Filters ) {
		const StatusFilter = Filters.extend( {
			id: 'media-attachment-uploadcare-filter',
			className: 'attachment-filters uploadcare-status-filter',
			createFilters() {
				const make = ( text, value, priority ) => ( {
					text,
					props: { uploadcare_status: value || null },
					priority,
				} );
				this.filters = {
					all: make(
						__( 'All Uploadcare statuses', 'uploadcare' ),
						'',
						10
					),
					synced: make( __( 'Synced', 'uploadcare' ), 'synced', 20 ),
					pending: make(
						__( 'Syncing', 'uploadcare' ),
						'pending',
						30
					),
					error: make( __( 'Error', 'uploadcare' ), 'error', 40 ),
					none: make( __( 'Not synced', 'uploadcare' ), 'none', 50 ),
				};
			},
		} );
		const Browser = media.view.AttachmentsBrowser;
		const origToolbar = Browser.prototype.createToolbar;
		Browser.prototype.createToolbar = function () {
			origToolbar.apply( this, arguments );
			if (
				this.options.filters &&
				this.controller?.isModeActive?.( 'grid' )
			) {
				this.toolbar.set(
					'uploadcareFilterLabel',
					new media.view.Label( {
						value: __(
							'Filter by Uploadcare status',
							'uploadcare'
						),
						attributes: {
							for: 'media-attachment-uploadcare-filter',
						},
						priority: -74,
					} ).render()
				);
				this.toolbar.set(
					'uploadcareFilter',
					new StatusFilter( {
						controller: this.controller,
						model: this.collection.props,
						priority: -74,
					} ).render()
				);
			}
		};
	}

	/* ---------------------------------------------------------------- */
	/* upload.php: header button                                          */
	/* ---------------------------------------------------------------- */
	const addHeaderButton = () => {
		// Only on Media → Library. This script also loads wherever another plugin calls
		// wp_enqueue_media(), and other screens (Plugins, Posts) have their own title buttons.
		if ( window.pagenow !== 'upload' ) {
			return;
		}
		const anchor = document.querySelector( '.wrap .page-title-action' );
		if (
			! anchor ||
			document.querySelector( '.uploadcare-page-title-action' )
		) {
			return;
		}
		const btn = document.createElement( 'button' );
		btn.type = 'button';
		// Not using .page-title-action: grid mode binds all of those to the core uploader toggle.
		btn.className = 'button uploadcare-page-title-action';
		btn.textContent = __( 'Upload with Uploadcare', 'uploadcare' );
		btn.addEventListener( 'click', async () => {
			btn.disabled = true;
			try {
				const attachments = await UC.open();
				if ( ! attachments.length ) {
					return;
				}
				const grid = media.frames?.browse;
				if ( grid ) {
					injectIntoFrame( grid, attachments );
				} else {
					window.location.reload();
				}
				UC.notify(
					attachments.length === 1
						? __(
								'1 file added to the Media Library.',
								'uploadcare'
						  )
						: `${ attachments.length } ${ __(
								'files added to the Media Library.',
								'uploadcare'
						  ) }`,
					'success'
				);
			} catch ( e ) {
				UC.notify( e.message, 'error' );
			} finally {
				btn.disabled = false;
			}
		} );
		anchor.insertAdjacentElement( 'afterend', btn );

		if ( cfg.connected && cfg.canBrowse ) {
			const browse = document.createElement( 'a' );
			browse.href = cfg.browseUrl;
			browse.className =
				'button uploadcare-page-title-action uploadcare-page-title-action--browse';
			browse.textContent = __( 'Import from Uploadcare', 'uploadcare' );
			btn.insertAdjacentElement( 'afterend', browse );
		}
	};

	/* ---------------------------------------------------------------- */
	/* Image editor: attachment details (modal, grid and edit screen)     */
	/* ---------------------------------------------------------------- */

	/**
	 * Save site-wide ops for an attachment and refresh what's on screen.
	 *
	 * @param {HTMLElement} actions The .uploadcare-edit-actions element.
	 * @param {string}      ops     New ops ('' resets).
	 */
	const saveAttachmentOps = async ( actions, ops ) => {
		const id = Number( actions.dataset.id );
		const res = await apiFetch( {
			path: `/${ cfg.restNamespace }/attachments/${ id }/ops`,
			method: 'POST',
			data: { ops },
		} );
		const attachment = res.attachment || {};
		const saved = attachment.uploadcare?.ops ?? ops;
		const scope =
			actions.closest( '.uploadcare-fields' )?.parentNode || document;
		document
			.querySelectorAll( `[name="attachments[${ id }][uploadcare_ops]"]` )
			.forEach( ( input ) => {
				input.value = saved;
			} );
		scope.querySelectorAll( '.uploadcare-cdn-url' ).forEach( ( input ) => {
			input.value = attachment.url || input.value;
		} );
		actions.querySelector( '.uploadcare-reset-image' ).hidden = ! saved;
		// Refresh thumbnails in the media modal and grid.
		media?.model?.Attachment?.get( id )?.set( attachment );
		// The details view doesn't re-render on model changes (that would wipe fields being typed),
		// so swap its preview: the two-column view in grid mode, or the sidebar in the media modal.
		const details =
			actions.closest( '.attachment-details' ) ||
			actions
				.closest( '.media-sidebar' )
				?.querySelector( '.attachment-details' );
		details
			?.querySelectorAll( '.details-image, .thumbnail img' )
			.forEach( ( img ) => {
				img.src =
					( img.classList.contains( 'details-image' )
						? attachment.sizes?.large?.url
						: attachment.sizes?.medium?.url ) ||
					attachment.url ||
					img.src;
				img.removeAttribute( 'srcset' );
			} );
		// Attachment edit screen preview.
		const preview = document.querySelector( `#thumbnail-head-${ id } img` );
		if ( preview && attachment.url ) {
			preview.src = attachment.sizes?.medium?.url || attachment.url;
			preview.removeAttribute( 'srcset' );
		}
	};

	document.addEventListener( 'click', async ( e ) => {
		const button = e.target.closest?.(
			'.uploadcare-edit-image, .uploadcare-reset-image'
		);
		const actions = button?.closest( '.uploadcare-edit-actions' );
		if ( ! actions ) {
			return;
		}
		e.preventDefault();
		button.disabled = true;
		try {
			if ( button.classList.contains( 'uploadcare-reset-image' ) ) {
				await saveAttachmentOps( actions, '' );
				UC.notify( __( 'Edits removed.', 'uploadcare' ), 'success' );
				return;
			}
			const input = document.querySelector(
				`[name="attachments[${ actions.dataset.id }][uploadcare_ops]"]`
			);
			const ops = await UC.editImage( {
				uuid: actions.dataset.uuid,
				ops: input ? input.value : '',
			} );
			if ( ops === null ) {
				return;
			}
			await saveAttachmentOps( actions, ops );
			UC.notify(
				__( 'Image updated everywhere it is used.', 'uploadcare' ),
				'success'
			);
		} catch ( err ) {
			UC.notify( err.message || String( err ), 'error' );
		} finally {
			button.disabled = false;
		}
	} );

	/* ---------------------------------------------------------------- */
	/* Remove background (remove_bg add-on): the result is a new image    */
	/* ---------------------------------------------------------------- */
	const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

	document.addEventListener( 'click', async ( e ) => {
		const button = e.target.closest?.( '.uploadcare-remove-bg' );
		const actions = button?.closest( '.uploadcare-edit-actions' );
		if ( ! actions ) {
			return;
		}
		e.preventDefault();
		const id = Number( actions.dataset.id );
		const status = actions.querySelector( '.uploadcare-remove-bg__status' );
		const path = `/${ cfg.restNamespace }/attachments/${ id }/remove-bg`;
		button.disabled = true;
		status.textContent = __( 'Removing background…', 'uploadcare' );
		try {
			const { request_id: requestId } = await apiFetch( {
				path,
				method: 'POST',
			} );
			// Usually takes a few seconds; give up after about two minutes.
			for ( let i = 0; i < 60; i++ ) {
				await sleep( 2000 );
				const res = await apiFetch( {
					path: `${ path }?request_id=${ encodeURIComponent(
						requestId
					) }`,
				} );
				if ( res.status === 'done' && res.attachment ) {
					const model = media.model.Attachment.create(
						res.attachment
					);
					media.frames?.browse
						?.state?.()
						?.get?.( 'library' )
						?.add?.( model, { at: 0 } );
					media.frame
						?.state?.()
						?.get?.( 'library' )
						?.add?.( model, { at: 0 } );
					status.textContent = '';
					UC.notify(
						__(
							'Background removed. The new image was added to the Media Library.',
							'uploadcare'
						),
						'success'
					);
					return;
				}
			}
			throw new Error(
				__(
					'Removing the background is taking longer than expected. The new image will appear in Uploadcare when it is ready.',
					'uploadcare'
				)
			);
		} catch ( err ) {
			status.textContent = '';
			UC.notify( err.message || String( err ), 'error' );
		} finally {
			button.disabled = false;
		}
	} );

	/* Copy CDN URL row action (list mode). */
	document.addEventListener( 'click', ( e ) => {
		const link = e.target.closest?.( '.uploadcare-copy-url' );
		if ( ! link ) {
			return;
		}
		e.preventDefault();
		const url = link.getAttribute( 'data-url' );
		window.navigator.clipboard?.writeText( url ).then(
			() => UC.notify( __( 'CDN URL copied.', 'uploadcare' ), 'success' ),
			() => window.prompt( __( 'Copy the CDN URL:', 'uploadcare' ), url ) // eslint-disable-line no-alert
		);
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', addHeaderButton );
	} else {
		addHeaderButton();
	}
}
