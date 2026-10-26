<?php
/**
 * Media Library list/grid integration.
 *
 * @package Uploadcare
 */

namespace Uploadcare\WP\Admin;

use Uploadcare\WP\Attachments;
use Uploadcare\WP\Settings;
use Uploadcare\WP\Sync;
use Uploadcare\WP\Uploader;

defined( 'ABSPATH' ) || exit;

/**
 * Columns, filters, bulk/row actions, attachment fields, and the "Browse Uploadcare" page.
 */
class Media_Library {

	/** @var string */
	private $browse_hook = '';

	/** Hooks. */
	public function register() {
		add_filter( 'manage_media_columns', array( $this, 'columns' ) );
		add_action( 'manage_media_custom_column', array( $this, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'filter_dropdown' ) );
		add_action( 'pre_get_posts', array( $this, 'apply_filter' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'ajax_filter' ) );
		add_filter( 'bulk_actions-upload', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk' ), 10, 3 );
		add_filter( 'media_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_uploadcare_row_action', array( $this, 'handle_row_action' ) );
		add_filter( 'attachment_fields_to_edit', array( $this, 'fields' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'save_fields' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
		add_action( 'admin_menu', array( $this, 'browse_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_browse' ) );
	}

	/**
	 * @param array $cols Columns.
	 * @return array
	 */
	public function columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['uploadcare'] = '<span class="uploadcare-col-head">' . esc_html__( 'Uploadcare', 'uploadcare' ) . '</span>';
			}
		}
		if ( ! isset( $out['uploadcare'] ) ) {
			$out['uploadcare'] = esc_html__( 'Uploadcare', 'uploadcare' );
		}
		return $out;
	}

	/**
	 * @param string $col Column.
	 * @param int    $id  Attachment ID.
	 */
	public function column( $col, $id ) {
		if ( 'uploadcare' !== $col ) {
			return;
		}
		$status = (string) get_post_meta( $id, Attachments::META_STATUS, true );
		$labels = self::status_labels();
		if ( '' === $status || 'unlinked' === $status ) {
			$status = 'none';
		}
		if ( 'synced' === $status && Attachments::is_delivery_disabled( $id ) ) {
			$status = 'wp';
		}
		$title = '';
		if ( 'error' === $status ) {
			$title = (string) get_post_meta( $id, Attachments::META_ERROR, true );
		} elseif ( 'synced' === $status && '0' === (string) get_post_meta( $id, Attachments::META_LOCAL, true ) ) {
			$title = __( 'Stored on Uploadcare only (no local copy).', 'uploadcare' );
		}
		printf(
			'<span class="uploadcare-badge uploadcare-badge--%1$s" title="%3$s">%2$s</span>',
			esc_attr( $status ),
			esc_html( $labels[ $status ] ),
			esc_attr( $title )
		);
		if ( 'synced' === $status && '0' === (string) get_post_meta( $id, Attachments::META_LOCAL, true ) ) {
			echo ' <span class="uploadcare-badge uploadcare-badge--cloud" title="' . esc_attr( $title ) . '">' . esc_html__( 'Cloud only', 'uploadcare' ) . '</span>';
		}
	}

	/** @return array<string,string> */
	public static function status_labels() {
		return array(
			'synced'  => __( 'Synced', 'uploadcare' ),
			'pending' => __( 'Syncing…', 'uploadcare' ),
			'error'   => __( 'Error', 'uploadcare' ),
			'none'    => __( 'Not synced', 'uploadcare' ),
			'wp'      => __( 'Served from WordPress', 'uploadcare' ),
		);
	}

	/**
	 * @param string $post_type Post type.
	 */
	public function filter_dropdown( $post_type ) {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = isset( $_GET['uploadcare_status'] ) ? sanitize_key( wp_unslash( $_GET['uploadcare_status'] ) ) : '';
		echo '<label class="screen-reader-text" for="uploadcare-status-filter">' . esc_html__( 'Filter by Uploadcare status', 'uploadcare' ) . '</label>';
		echo '<select name="uploadcare_status" id="uploadcare-status-filter"><option value="">' . esc_html__( 'All Uploadcare statuses', 'uploadcare' ) . '</option>';
		foreach ( array( 'synced', 'pending', 'error', 'none' ) as $s ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $s ), selected( $current, $s, false ), esc_html( self::status_labels()[ $s ] ) );
		}
		echo '</select>';
	}

	/**
	 * Meta query for a status value.
	 *
	 * @param string $status Status.
	 * @return array|null
	 */
	private function meta_query_for( $status ) {
		if ( 'none' === $status ) {
			return array(
				'relation' => 'OR',
				array(
					'key'     => Attachments::META_STATUS,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => Attachments::META_STATUS,
					'value'   => array( '', 'unlinked' ),
					'compare' => 'IN',
				),
			);
		}
		if ( in_array( $status, array( 'synced', 'pending', 'error' ), true ) ) {
			return array(
				array(
					'key'   => Attachments::META_STATUS,
					'value' => $status,
				),
			);
		}
		return null;
	}

	/**
	 * @param \WP_Query $q Query.
	 */
	public function apply_filter( $q ) {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $q->is_main_query() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['uploadcare_status'] ) ? sanitize_key( wp_unslash( $_GET['uploadcare_status'] ) ) : '';
		$mq     = $this->meta_query_for( $status );
		if ( $mq ) {
			$q->set( 'meta_query', $mq );
		}
	}

	/**
	 * Grid mode filter (sent by our media.js as query.uploadcare_status).
	 *
	 * @param array $query Query.
	 * @return array
	 */
	public function ajax_filter( $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter on core's nonce-checked query-attachments request.
		$status = isset( $_REQUEST['query']['uploadcare_status'] ) ? sanitize_key( wp_unslash( $_REQUEST['query']['uploadcare_status'] ) ) : '';
		$mq     = $this->meta_query_for( $status );
		if ( $mq ) {
			$query['meta_query'] = $mq; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}
		return $query;
	}

	/**
	 * @param array $actions Actions.
	 * @return array
	 */
	public function bulk_actions( $actions ) {
		if ( ! Settings::is_connected() ) {
			return $actions;
		}
		$actions['uploadcare_sync']    = __( 'Sync to Uploadcare', 'uploadcare' );
		$actions['uploadcare_offload'] = __( 'Uploadcare: remove local copy', 'uploadcare' );
		$actions['uploadcare_restore'] = __( 'Uploadcare: restore local copy', 'uploadcare' );
		$actions['uploadcare_unlink']  = __( 'Uploadcare: unlink', 'uploadcare' );
		return $actions;
	}

	/**
	 * @param string $sendback Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      IDs.
	 * @return string
	 */
	public function handle_bulk( $sendback, $action, $ids ) {
		if ( 0 !== strpos( $action, 'uploadcare_' ) ) {
			return $sendback;
		}
		$ids = array_filter(
			array_map( 'absint', (array) $ids ),
			static function ( $id ) {
				return current_user_can( 'edit_post', $id );
			}
		);
		$n   = 0;
		switch ( $action ) {
			case 'uploadcare_sync':
				$n = Sync::queue( $ids, 'manual' );
				break;
			case 'uploadcare_offload':
				$n = Sync::queue( $ids, 'manual', 'offload' );
				break;
			case 'uploadcare_restore':
				$n = Sync::queue( $ids, 'manual', 'restore' );
				break;
			case 'uploadcare_unlink':
				foreach ( $ids as $id ) {
					if ( true === Attachments::unlink( $id, false ) ) {
						++$n;
					}
				}
				break;
		}
		return add_query_arg(
			array(
				'uploadcare_done' => $n,
				'uploadcare_bulk' => $action,
			),
			remove_query_arg( array( 'uploadcare_done', 'uploadcare_bulk' ), $sendback )
		);
	}

	/** Bulk result notice. */
	public function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['uploadcare_bulk'], $_GET['uploadcare_done'] ) ) {
			return;
		}
		$n      = absint( $_GET['uploadcare_done'] );
		$action = sanitize_key( wp_unslash( $_GET['uploadcare_bulk'] ) );
		// phpcs:enable
		$messages = array(
			/* translators: %d: count */
			'uploadcare_sync'    => _n( '%d file queued for sync to Uploadcare.', '%d files queued for sync to Uploadcare.', $n, 'uploadcare' ),
			/* translators: %d: count */
			'uploadcare_offload' => _n( '%d file queued for local copy removal.', '%d files queued for local copy removal.', $n, 'uploadcare' ),
			/* translators: %d: count */
			'uploadcare_restore' => _n( '%d file queued for local copy restore.', '%d files queued for local copy restore.', $n, 'uploadcare' ),
			/* translators: %d: count */
			'uploadcare_unlink'  => _n( '%d file unlinked from Uploadcare.', '%d files unlinked from Uploadcare.', $n, 'uploadcare' ),
			/* translators: %d: count */
			'row'                => _n( 'Done.', 'Done.', $n, 'uploadcare' ),
		);
		if ( isset( $messages[ $action ] ) ) {
			wp_admin_notice(
				esc_html( sprintf( $messages[ $action ], $n ) ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
	}

	/**
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Post.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( ! Settings::is_connected() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		$url = static function ( $row_action ) use ( $post ) {
			return wp_nonce_url( admin_url( 'admin-post.php?action=uploadcare_row_action&do=' . $row_action . '&id=' . $post->ID ), 'uploadcare_row_' . $post->ID );
		};
		if ( Attachments::is_uploadcare( $post->ID ) ) {
			$actions['uploadcare_copy'] = sprintf( '<a href="#" class="uploadcare-copy-url" data-url="%s">%s</a>', esc_attr( wp_get_attachment_url( $post->ID ) ), esc_html__( 'Copy CDN URL', 'uploadcare' ) );
			if ( Attachments::is_delivery_disabled( $post->ID ) ) {
				$actions['uploadcare_toggle'] = sprintf( '<a href="%s">%s</a>', esc_url( $url( 'toggle' ) ), esc_html__( 'Serve from Uploadcare', 'uploadcare' ) );
			} else {
				$actions['uploadcare_toggle'] = sprintf( '<a href="%s">%s</a>', esc_url( $url( 'toggle' ) ), esc_html__( 'Serve from WordPress', 'uploadcare' ) );
			}
		} else {
			$actions['uploadcare_sync'] = sprintf( '<a href="%s">%s</a>', esc_url( $url( 'sync' ) ), esc_html__( 'Sync to Uploadcare', 'uploadcare' ) );
		}
		return $actions;
	}

	/** Handle row actions posted to admin-post.php. */
	public function handle_row_action() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'uploadcare_row_' . $id );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'uploadcare' ), 403 );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( 'sync' === $do ) {
			$res = Sync::push( $id );
			if ( is_wp_error( $res ) ) {
				Attachments::mark_error( $id, $res->get_error_message() );
			}
		} elseif ( 'toggle' === $do ) {
			if ( Attachments::is_delivery_disabled( $id ) ) {
				delete_post_meta( $id, Attachments::META_DISABLED );
			} else {
				update_post_meta( $id, Attachments::META_DISABLED, '1' );
			}
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'uploadcare_bulk' => 'row',
					'uploadcare_done' => 1,
				),
				wp_get_referer() ? wp_get_referer() : admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * Attachment details fields (modal + edit screen).
	 *
	 * @param array    $fields Fields.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public function fields( $fields, $post ) {
		$uuid = Attachments::get_uuid( $post->ID );
		if ( '' === $uuid || ! Attachments::is_uploadcare( $post->ID ) ) {
			return $fields;
		}
		$status = (string) get_post_meta( $post->ID, Attachments::META_STATUS, true );
		$local  = '0' !== (string) get_post_meta( $post->ID, Attachments::META_LOCAL, true );
		$cdn    = wp_get_attachment_url( $post->ID );
		$html   = '<div class="uploadcare-fields" data-id="' . esc_attr( (string) $post->ID ) . '">';
		$html  .= '<p><span class="uploadcare-badge uploadcare-badge--' . esc_attr( $status ) . '">' . esc_html( isset( self::status_labels()[ $status ] ) ? self::status_labels()[ $status ] : $status ) . '</span> ';
		$html  .= $local ? esc_html__( 'Local copy kept', 'uploadcare' ) : esc_html__( 'Uploadcare only', 'uploadcare' );
		$html  .= '</p><p><input type="text" readonly class="widefat uploadcare-cdn-url" value="' . esc_attr( $cdn ) . '" onclick="this.select()" /></p>';
		$html  .= '<p><code>' . esc_html( $uuid ) . '</code> · <a href="' . esc_url( sprintf( 'https://app.uploadcare.com/projects/%s/files/%s/', rawurlencode( (string) Settings::get( 'public_key' ) ), $uuid ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open in Uploadcare', 'uploadcare' ) . '</a></p>';
		if ( Attachments::is_editable( $post->ID ) ) {
			$ops   = Attachments::get_ops( $post->ID );
			$html .= '<p class="uploadcare-edit-actions" data-id="' . esc_attr( (string) $post->ID ) . '" data-uuid="' . esc_attr( $uuid ) . '">';
			$html .= '<button type="button" class="button uploadcare-edit-image">' . esc_html__( 'Edit with Uploadcare', 'uploadcare' ) . '</button> ';
			$html .= '<button type="button" class="button-link uploadcare-reset-image"' . ( '' === $ops ? ' hidden' : '' ) . '>' . esc_html__( 'Reset edits', 'uploadcare' ) . '</button>';
			$html .= '</p><p class="uploadcare-edit-actions" data-id="' . esc_attr( (string) $post->ID ) . '" data-uuid="' . esc_attr( $uuid ) . '">';
			$html .= '<button type="button" class="button uploadcare-remove-bg">' . esc_html__( 'Remove background', 'uploadcare' ) . '</button>';
			$html .= ' <span class="uploadcare-remove-bg__status" aria-live="polite"></span>';
			$html .= '</p><p class="description">' . esc_html__( 'Edits apply wherever this image is used. The original file is never changed.', 'uploadcare' ) . '</p>';
		}
		$html .= '</div>';

		$fields['uploadcare_info'] = array(
			'label'         => __( 'Uploadcare', 'uploadcare' ),
			'input'         => 'html',
			'html'          => $html,
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		if ( wp_attachment_is_image( $post->ID ) ) {
			$fields['uploadcare_ops'] = array(
				'label'         => __( 'CDN transformations', 'uploadcare' ),
				'input'         => 'text',
				'value'         => Attachments::get_ops( $post->ID ),
				'helps'         => __( 'Applied to every rendition of this image, e.g. "enhance/50/-/sharp/3" or "crop/1:1/center". Leave empty for none.', 'uploadcare' ),
				'show_in_edit'  => true,
				'show_in_modal' => true,
			);
		}
		return $fields;
	}

	/**
	 * @param array $post       Post data.
	 * @param array $attachment Submitted fields.
	 * @return array
	 */
	public function save_fields( $post, $attachment ) {
		if ( isset( $attachment['uploadcare_ops'] ) && current_user_can( 'edit_post', $post['ID'] ) ) {
			$ops = \Uploadcare\WP\Blocks::without_bare_preview( (string) $attachment['uploadcare_ops'] );
			if ( '' === $ops ) {
				delete_post_meta( $post['ID'], Attachments::META_OPS );
			} else {
				update_post_meta( $post['ID'], Attachments::META_OPS, $ops );
			}
		}
		return $post;
	}

	/** Media → Uploadcare: browse & import project files. */
	public function browse_page() {
		if ( ! Settings::is_connected() ) {
			return;
		}
		$this->browse_hook = (string) add_media_page(
			__( 'Uploadcare files', 'uploadcare' ),
			__( 'Uploadcare', 'uploadcare' ),
			Settings::browse_capability(),
			'uploadcare-browse',
			array( $this, 'render_browse' )
		);
	}

	/** Browse page container. */
	public function render_browse() {
		echo '<div class="wrap uploadcare-wrap"><div id="uploadcare-browse-root"><p>' . esc_html__( 'Loading…', 'uploadcare' ) . '</p></div></div>';
	}

	/**
	 * @param string $hook Hook.
	 */
	public function enqueue_browse( $hook ) {
		if ( $hook !== $this->browse_hook ) {
			return;
		}
		$asset = Uploader::asset( 'browse' );
		wp_enqueue_script( 'uploadcare-browse', UPLOADCARE_URL . 'build/browse.js', array_merge( $asset['dependencies'], array( 'uploadcare-uploader' ) ), $asset['version'], array( 'in_footer' => true ) );
		wp_enqueue_style( 'uploadcare-browse', UPLOADCARE_URL . 'build/browse.css', array( 'wp-components', 'uploadcare-uploader' ), $asset['version'] );
		wp_set_script_translations( 'uploadcare-browse', 'uploadcare', UPLOADCARE_PATH . 'languages' );
	}
}
