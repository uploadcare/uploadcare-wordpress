/**
 * Media modal + Media Library screen integration.
 */
import { __ } from '@wordpress/i18n';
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
