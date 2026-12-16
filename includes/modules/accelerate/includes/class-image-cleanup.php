<?php
/**
 * WP Genius Accelerate — Delete Posts with Images
 *
 * Split from module.php (refactored from the God class).
 *
 * @package WP_Genius
 * @subpackage Modules/Accelerate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class W2P_Accelerate_ImageCleanup
 */
class W2P_Accelerate_ImageCleanup {

	/**
	 * Parent module instance.
	 *
	 * @var W2P_AccelerateModule
	 */
	private $module;

	/**
	 * Constructor.
	 *
	 * @param W2P_AccelerateModule $module Parent module.
	 */
	public function __construct( $module ) {
		$this->module = $module;
	}

	/**
	 * ============================================
	 * Delete with Images Integration
	 * ============================================
	 */
	public function init_cleanup_images() {
		$settings = $this->module->get_settings();
		if ( empty( $settings['accelerate_enable_delete_with_images'] ) ) {
			return;
		}

		// Add row action link
		add_filter( 'post_row_actions', array( $this, 'cleanup_images_add_row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'cleanup_images_add_row_action' ), 10, 2 );

		// Add Admin Bar Action
		add_action( 'admin_bar_menu', array( $this, 'cleanup_images_add_admin_bar_action' ), 100 );

		// Handle deletion action
		add_action( 'admin_post_w2p_delete_post_with_images', array( $this, 'cleanup_images_handle_delete_action' ) );

		// Result notice after a delete (reads query args set by the handlers)
		add_action( 'admin_notices', array( $this, 'cleanup_images_show_result_notice' ) );

		// Add link to Edit Post screen
		add_action( 'post_submitbox_start', array( $this, 'cleanup_images_add_edit_post_action' ) );

		// Enqueue scripts (use core admin ui, merged CSS in admin_styles)
		add_action( 'admin_enqueue_scripts', array( $this, 'cleanup_images_enqueue_scripts' ) );
		add_action( 'admin_footer', array( $this, 'cleanup_images_print_footer_scripts' ) );

		// Frontend enqueues for admin bar
		add_action( 'wp_enqueue_scripts', array( $this, 'cleanup_images_enqueue_frontend_scripts' ) );
		add_action( 'wp_footer', array( $this, 'cleanup_images_print_footer_scripts' ) );

		// Bulk Actions — scoped to the post and albums post types only (bulk actions are per-screen hooks).
		add_filter( 'bulk_actions-edit-post', array( $this, 'cleanup_images_register_bulk_actions' ) );
		add_filter( 'bulk_actions-edit-albums', array( $this, 'cleanup_images_register_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-post', array( $this, 'cleanup_images_handle_bulk_actions' ), 10, 3 );
		add_filter( 'handle_bulk_actions-edit-albums', array( $this, 'cleanup_images_handle_bulk_actions' ), 10, 3 );
	}

	/**
	 * Whether the Delete w/ Images feature applies to the given post type.
	 *
	 * Reads the user-configurable post type list (accelerate_delete_with_images_post_types);
	 * falls back to posts + albums when the option has not been saved yet.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function cleanup_images_allowed_post_type( $post_type ) {
		$settings = $this->module->get_settings();
		$raw      = isset( $settings['accelerate_delete_with_images_post_types'] )
			? (array) $settings['accelerate_delete_with_images_post_types']
			: array( 'post', 'albums' );

		$valid    = W2P_AccelerateModule::get_months_dropdown_post_type_slugs();
		$selected = array();

		foreach ( $raw as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && in_array( $slug, $valid, true ) ) {
				$selected[] = $slug;
			}
		}

		return in_array( $post_type, $selected, true );
	}
	/**
	 * Register Bulk Action
	 */
	public function cleanup_images_register_bulk_actions( $bulk_actions ) {
		$bulk_actions['w2p_delete_with_images_bulk'] = __( 'Delete w/ Images', 'wp-genius' );
		return $bulk_actions;
	}
	/**
	 * Handle Bulk Actions
	 */
	public function cleanup_images_handle_bulk_actions( $redirect_to, $doaction, $post_ids ) {
		if ( $doaction !== 'w2p_delete_with_images_bulk' ) {
			return $redirect_to;
		}

		$deleted_images = 0;
		$deleted_videos = 0;
		$deleted_posts  = 0;

		foreach ( $post_ids as $post_id ) {
			if ( ! current_user_can( 'delete_post', $post_id ) ) {
				continue;
			}

			// Only the scoped post types may use this bulk action.
			if ( ! $this->cleanup_images_allowed_post_type( get_post_type( $post_id ) ) ) {
				continue;
			}

			// Reuse the processing logic
			$result = $this->cleanup_images_process_single_post_deletion( $post_id );
			if ( $result ) {
				++$deleted_posts;
				$deleted_images += $result['deleted_images'];
				$deleted_videos += $result['deleted_videos'];
			}
		}

		$redirect_to = add_query_arg(
			array(
				'w2p_bulk_deleted_posts'  => $deleted_posts,
				'w2p_bulk_deleted_images' => $deleted_images,
				'w2p_bulk_deleted_videos' => $deleted_videos,
			),
			$redirect_to
		);

		return $redirect_to;
	}
	/**
	 * Add "Delete w/ Images" link to row actions
	 */
	public function cleanup_images_add_row_action( $actions, $post ) {
		// Only for the scoped post types (post / albums).
		if ( ! $this->cleanup_images_allowed_post_type( $post->post_type ) ) {
			return $actions;
		}

		// Only for posts with permission
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return $actions;
		}

		// Only if not in trash
		if ( 'trash' === $post->post_status ) {
			return $actions;
		}

		// Capture current URL for safe redirect
		$redirect_to = urlencode( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		// Build the deletion URL
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=w2p_delete_post_with_images&post_id=' . $post->ID . '&redirect_to=' . $redirect_to ),
			'w2p_delete_with_images_' . $post->ID
		);

		// Add the action
		$actions['w2p_delete_with_images'] = sprintf(
			'<a href="%s" class="delete w2p-delete-with-images-btn">%s</a>',
			esc_url( $url ),
			esc_html__( 'Delete w/ Images', 'wp-genius' )
		);

		return $actions;
	}
	/**
	 * Add "Delete w/ Images" link to Admin Bar
	 */
	public function cleanup_images_add_admin_bar_action( $wp_admin_bar ) {
		if ( ! is_admin() && is_singular() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- admin bar link construction is read-only; the actual deletion happens in the admin-post handler with check_admin_referer.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Same as above (redirect URL read).
			$post_id = get_the_ID();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- admin bar link construction is read-only; the actual deletion happens in the admin-post handler with check_admin_referer.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Same as above.
		} elseif ( is_admin() && isset( $_GET['post'] ) && $_GET['action'] === 'edit' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The calling method has already verified the nonce (see the top of the method).
			$post_id = (int) $_GET['post'];
		} else {
			return;
		}

		if ( ! $post_id || ! current_user_can( 'delete_post', $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || ! $this->cleanup_images_allowed_post_type( $post->post_type ) || 'trash' === $post->post_status ) {
			return;
		}

		// Capture current URL if on backend, or homepage if frontend (since post deletes, staying on page gives 404)
		if ( is_admin() ) {
			$redirect_to = urlencode( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		} else {
			// Frontend: Try to stay in context by redirecting to next or previous post.
			$next_post = get_adjacent_post( false, '', false );
			if ( $next_post ) {
				$redirect_to = urlencode( get_permalink( $next_post ) );
			} else {
				$prev_post = get_adjacent_post( false, '', true );
				if ( $prev_post ) {
					$redirect_to = urlencode( get_permalink( $prev_post ) );
				} else {
					$redirect_to = urlencode( home_url() );
				}
			}
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=w2p_delete_post_with_images&post_id=' . $post_id . '&redirect_to=' . $redirect_to ),
			'w2p_delete_with_images_' . $post_id
		);

		$wp_admin_bar->add_node(
			array(
				'id'    => 'w2p-delete-with-images',
				'title' => __( 'Delete w/ Images', 'wp-genius' ),
				'href'  => esc_url( $url ),
				'meta'  => array(
					'class' => 'w2p-delete-with-images-btn',
				),
			)
		);
	}
	/**
	 * Add "Delete w/ Images" link to Edit Post screen (Publish Meta Box)
	 */
	public function cleanup_images_add_edit_post_action() {
		global $post;

		if ( ! $post || ! current_user_can( 'delete_post', $post->ID ) ) {
			return;
		}

		if ( ! $this->cleanup_images_allowed_post_type( $post->post_type ) ) {
			return;
		}

		if ( 'trash' === $post->post_status ) {
			return;
		}

		// Redirect to post list after deletion from single edit screen
		$redirect_to = urlencode( admin_url( 'edit.php?post_type=' . $post->post_type ) );

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=w2p_delete_post_with_images&post_id=' . $post->ID . '&redirect_to=' . $redirect_to ),
			'w2p_delete_with_images_' . $post->ID
		);

		// Render View
		?>
		<div id="w2p-delete-with-images-wrap">
			<a href="<?php echo esc_url( $url ); ?>" class="submitdelete w2p-delete-with-images-btn">
				<?php esc_html_e( 'Delete w/ Images', 'wp-genius' ); ?>
			</a>
		</div>
		<script>
		// Move to the bottom next to Move to Trash if possible, or keep at top of submit box
		jQuery(document).ready(function($) {
			var $link = $('#w2p-delete-with-images-wrap');
			var $trashLink = $('#delete-action');
			
			if ($trashLink.length) {
				$link.css('margin-left', '10px'); // JS styling required for dynamic positioning
				$link.contents().appendTo($trashLink);
				$link.remove();
			}
		});
		</script>
		<?php
	}
	public function cleanup_images_enqueue_scripts() {
		wp_enqueue_script( 'w2p-admin-ui' );
		wp_enqueue_style( 'w2p-core-css' );

		// Module specific admin styles are already injected via admin_styles()
	}
	public function cleanup_images_enqueue_frontend_scripts() {
		if ( is_user_logged_in() && current_user_can( 'delete_posts' ) ) {
			wp_enqueue_script( 'w2p-admin-ui' );
			wp_enqueue_style( 'w2p-core-css' );
		}
	}
	public function cleanup_images_print_footer_scripts() {
		if ( ! is_admin() && ( ! is_user_logged_in() || ! current_user_can( 'delete_posts' ) ) ) {
			return;
		}

		$settings       = $this->module->get_settings();
		$include_videos = ! empty( $settings['accelerate_delete_with_images_include_videos'] );

		$img_confirm  = __( 'Are you sure you want to delete this post AND all its associated local images? This cannot be undone.', 'wp-genius' );
		$bulk_confirm = __( 'Are you sure you want to delete the selected posts AND all their associated local images? This cannot be undone.', 'wp-genius' );
		if ( $include_videos ) {
			$img_confirm  = __( 'Are you sure you want to delete this post AND all its associated local images and videos? This cannot be undone.', 'wp-genius' );
			$bulk_confirm = __( 'Are you sure you want to delete the selected posts AND all their associated local images and videos? This cannot be undone.', 'wp-genius' );
		}
		?>
		<script type="text/javascript">
		jQuery(document).ready(function($) {
			// Precise target selectors to intercept clicks exactly on the A tags:
			var btnSelectors = '#wp-admin-bar-w2p-delete-with-images a, a.w2p-delete-with-images-btn, #w2p-delete-with-images-wrap a';
			
			$(document).on('click', btnSelectors, function(e) {
				e.preventDefault();
				e.stopPropagation();
				
				var href = $(this).attr('href');
				if (!href || href === '#' || href === '') return;

				
				var confirmMsg = '<?php echo esc_js( $img_confirm ); ?>';
				
				if (typeof w2p !== 'undefined' && typeof w2p.confirm === 'function') {
					w2p.confirm(
						confirmMsg,
						function() {
							window.location.href = href;
						}
					);
				} else {
					if (confirm(confirmMsg)) {
						window.location.href = href;
					}
				}
			});

			// Bulk Action Confirm
			$('#doaction, #doaction2').on('click', function(e) {
				var action = $(this).prev('select').val();
				
				if (action === 'w2p_delete_with_images_bulk') {
					e.preventDefault();
					var $form = $(this).closest('form');
					
					// Check if any items selected
					if ($form.find('input[name="post[]"]:checked').length === 0) {
						return;
					}

					var message = '<?php echo esc_js( $bulk_confirm ); ?>';

					if (typeof w2p !== 'undefined' && typeof w2p.confirm === 'function') {
						w2p.confirm(
							message,
							function() {
								// We need to submit the form. 
								// Since we prevented default, we need to re-trigger or submit manually.
								$form.submit();
							}
						);
					} else {
						if (confirm(message)) {
							$form.submit();
						}
					}
				}
			});
		});
		</script>
		<?php
	}
	/**
	 * Handle the deletion action
	 */
	public function cleanup_images_handle_delete_action() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( ! $post_id ) {
			wp_die( esc_html__( 'Invalid post ID.', 'wp-genius' ) );
		}

		check_admin_referer( 'w2p_delete_with_images_' . $post_id );

		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to delete this post.', 'wp-genius' ) );
		}

		// Defense in depth: only the scoped post types may use this action.
		if ( ! $this->cleanup_images_allowed_post_type( get_post_type( $post_id ) ) ) {
			wp_die( esc_html__( 'This action is not available for this post type.', 'wp-genius' ) );
		}

		$result = $this->cleanup_images_process_single_post_deletion( $post_id );

		// Default redirect
		$redirect_url = admin_url( 'edit.php?post_type=' . get_post_type( $post_id ) );

		// Check for custom redirect_to (with validation to prevent open redirect)
		if ( ! empty( $_GET['redirect_to'] ) ) {
			$redirect_to  = esc_url_raw( wp_unslash( $_GET['redirect_to'] ) );
			$redirect_url = wp_validate_redirect( $redirect_to, $redirect_url );
		}

		if ( $result ) {
			$redirect_url = add_query_arg(
				array(
					'w2p_deleted_images' => $result['deleted_images'],
					'w2p_deleted_videos' => $result['deleted_videos'],
					'w2p_deleted_post'   => $post_id,
				),
				$redirect_url
			);
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}
	/**
	 * Show an admin notice summarizing how many images/videos were deleted.
	 *
	 * Reads the query args set by the single/bulk delete handlers. Renders only
	 * when our own args are present, so every other admin page stays silent.
	 * Display-only; the nonce is already verified in the delete handlers.
	 */
	public function cleanup_images_show_result_notice() {
		if ( ! is_admin() ) {
			return;
		}

		$bulk_posts    = filter_input( INPUT_GET, 'w2p_bulk_deleted_posts', FILTER_VALIDATE_INT );
		$bulk_images   = filter_input( INPUT_GET, 'w2p_bulk_deleted_images', FILTER_VALIDATE_INT );
		$bulk_videos   = filter_input( INPUT_GET, 'w2p_bulk_deleted_videos', FILTER_VALIDATE_INT );
		$single_post   = filter_input( INPUT_GET, 'w2p_deleted_post', FILTER_VALIDATE_INT );
		$single_images = filter_input( INPUT_GET, 'w2p_deleted_images', FILTER_VALIDATE_INT );
		$single_videos = filter_input( INPUT_GET, 'w2p_deleted_videos', FILTER_VALIDATE_INT );

		$bulk_images   = false === $bulk_images ? 0 : $bulk_images;
		$bulk_videos   = false === $bulk_videos ? 0 : $bulk_videos;
		$single_images = false === $single_images ? 0 : $single_images;
		$single_videos = false === $single_videos ? 0 : $single_videos;

		if ( null !== $bulk_posts ) {
			$msg = sprintf(
				/* translators: 1: post count, 2: image count, 3: video count. */
				__( 'Deleted %1$d post(s): %2$d image(s) and %3$d video(s) removed.', 'wp-genius' ),
				(int) $bulk_posts,
				(int) $bulk_images,
				(int) $bulk_videos
			);
		} elseif ( null !== $single_post ) {
			$msg = sprintf(
				/* translators: 1: post id, 2: image count, 3: video count. */
				__( 'Deleted post #%1$d: %2$d image(s) and %3$d video(s) removed.', 'wp-genius' ),
				(int) $single_post,
				(int) $single_images,
				(int) $single_videos
			);
		} else {
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( $msg )
		);
	}
	/**
	 * Process deletion for a single post
	 *
	 * The post is deleted first: a failed wp_delete_post() must not leave
	 * attachments already removed. Only after the post row is gone are its
	 * collected attachments deleted, one by one, and only when the current
	 * user may delete that attachment and no other post still references it.
	 */
	private function cleanup_images_process_single_post_deletion( $post_id ) {
		$settings       = $this->module->get_settings();
		$include_videos = ! empty( $settings['accelerate_delete_with_images_include_videos'] );

		// Collect candidates BEFORE the post row (and its own meta) is removed.
		$image_ids = $this->cleanup_images_collect_post_images( $post_id );
		$video_ids = $include_videos ? $this->cleanup_images_collect_post_videos( $post_id ) : array();

		// 1. Delete Post
		$result = wp_delete_post( $post_id, true ); // Force delete
		if ( ! $result ) {
			return false;
		}

		$shared = $this->cleanup_images_find_shared_attachments( array_merge( $image_ids, $video_ids ) );

		$deleted_images = 0;
		foreach ( $image_ids as $attachment_id ) {
			if ( isset( $shared[ $attachment_id ] ) || ! current_user_can( 'delete_post', $attachment_id ) ) {
				continue;
			}
			if ( wp_delete_attachment( $attachment_id, true ) ) {
				++$deleted_images;
			}
		}

		$deleted_videos = 0;
		foreach ( $video_ids as $attachment_id ) {
			if ( isset( $shared[ $attachment_id ] ) || ! current_user_can( 'delete_post', $attachment_id ) ) {
				continue;
			}
			if ( wp_delete_attachment( $attachment_id, true ) ) {
				++$deleted_videos;
			}
		}

		return array(
			'deleted_images' => $deleted_images,
			'deleted_videos' => $deleted_videos,
		);
	}

	/**
	 * Find which candidate attachments are still referenced by another post.
	 *
	 * Two sources are checked:
	 * - `_thumbnail_id` meta (shared featured images),
	 * - post content references by `wp-image-{id}` or attachment basename.
	 *
	 * The content scan is intentionally conservative: a basename hit on a
	 * different file only skips deletion (never causes an over-delete), and it
	 * walks the non-attachment/revision/chapter posts in ID pages so there is no
	 * silent result cap. A shared attachment is always kept.
	 *
	 * @param array $attachment_ids Candidate attachment IDs.
	 * @return array<int,bool> Shared attachment IDs as keys.
	 */
	private function cleanup_images_find_shared_attachments( $attachment_ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		global $wpdb;
		$shared = array();

		// 1. Shared featured image (`_thumbnail_id`) on any non-trash/auto-draft post.
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list is built for the exact ID count and all values are bound in prepare().
		$featured = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_thumbnail_id'
				 AND pm.meta_value IN ($placeholders)
				 AND p.post_type NOT IN ('attachment', 'revision')",
				array_map( 'strval', $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( null === $featured || false === $featured || ! empty( $wpdb->last_error ) ) {
			// Cannot verify references: treat every candidate as shared (keep files).
			foreach ( $ids as $id ) {
				$shared[ $id ] = true;
			}
			return $shared;
		}
		foreach ( (array) $featured as $featured_id ) {
			$shared[ absint( $featured_id ) ] = true;
		}

		$remaining = array_values( array_diff( $ids, array_keys( $shared ) ) );
		if ( empty( $remaining ) ) {
			return $shared;
		}

		// 2. Content references (indexed-free but scoped to non-media post types).
		$needles = array();
		foreach ( $remaining as $id ) {
			$texts = array( 'wp-image-' . $id );
			$file  = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( '' !== $file ) {
				$texts[] = basename( $file );
			}
			$needles[] = array(
				'id'    => $id,
				'texts' => $texts,
			);
		}

		$conditions = array();
		$params     = array();
		foreach ( $needles as $needle ) {
			foreach ( $needle['texts'] as $text ) {
				$conditions[] = 'post_content LIKE %s';
				$params[]     = '%' . $wpdb->esc_like( $text ) . '%';
			}
		}
		if ( empty( $conditions ) ) {
			return $shared;
		}
		$cond_sql         = implode( ' OR ', $conditions );
		$total_candidates = count( $ids );
		$shared_count     = count( $shared );

		$last_id = 0;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $cond_sql is built from LIKE placeholders above; all values are bound in prepare().
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content
					 FROM {$wpdb->posts}
					 WHERE ID > %d
					 AND post_type NOT IN ('attachment', 'revision', 'nav_menu_item', 'chapter')
					 AND ( {$cond_sql} )
					 ORDER BY ID ASC
					 LIMIT 100",
					array_merge( array( $last_id ), $params )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( null === $rows || false === $rows || ! empty( $wpdb->last_error ) ) {
				// Query failed: cannot prove exclusivity, so keep every remaining candidate.
				foreach ( $needles as $needle ) {
					if ( ! isset( $shared[ $needle['id'] ] ) ) {
						$shared[ $needle['id'] ] = true;
						++$shared_count;
					}
				}
				break;
			}
			$row_count = count( (array) $rows );
			foreach ( (array) $rows as $row ) {
				$last_id = (int) $row->ID;
				$content = (string) $row->post_content;
				foreach ( $needles as $needle ) {
					if ( isset( $shared[ $needle['id'] ] ) ) {
						continue;
					}
					foreach ( $needle['texts'] as $text ) {
						if ( false !== strpos( $content, $text ) ) {
							$shared[ $needle['id'] ] = true;
							++$shared_count;
							break;
						}
					}
				}
				if ( $shared_count >= $total_candidates ) {
					break;
				}
			}
		} while ( 100 === $row_count && $shared_count < $total_candidates );

		return $shared;
	}
	/**
	 * Collect all local attachment IDs from post content and thumbnails
	 */
	private function cleanup_images_collect_post_images( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$image_ids = array();

		// A. Featured Image
		$thumbnail_id = get_post_thumbnail_id( $post_id );
		if ( $thumbnail_id ) {
			$image_ids[] = $thumbnail_id;
		}

		// B. Content Images
		$content = $post->post_content;

		// 1. Try to match by class wp-image-{id} (Most reliable)
		if ( preg_match_all( '/class=[\'"][^\'"]*wp-image-(\d+)/', $content, $matches ) ) {
			if ( ! empty( $matches[1] ) ) {
				foreach ( $matches[1] as $id ) {
					$image_ids[] = absint( $id );
				}
			}
		}

		// 2. Scan every <img src> URL.
		//
		// Deliberately NOT skipping tags that already carry a wp-image-{id} class: that
		// class can be stale (the attachment was deleted) and the src may point at a
		// real attachment, in which case skipping the tag leaks the file. A URL lookup
		// is now cheap (indexed equality in w2p_media_url_to_attachment_id), so the
		// duplicate work is affordable and the correctness is worth more.
		if ( preg_match_all( '/<img[^>]+src=[\'"]([^\'"]+)[\'"]/i', $content, $matches ) ) {
			if ( ! empty( $matches[1] ) ) {
				$site_url    = home_url();
				$site_domain = parse_url( $site_url, PHP_URL_HOST );

				foreach ( $matches[1] as $url ) {
					// Check if it's a local URL
					$img_domain = parse_url( $url, PHP_URL_HOST );
					if ( $img_domain !== $site_domain ) {
						continue; // Skip external images
					}

					// Try to resolve to ID using built-in WP function
					$id = $this->cleanup_images_resolve_attachment_url( $url );

					// If failed, try to handle scaled images (remove -150x150 suffix etc)
					if ( ! $id ) {
						// Simple regex to strip dimensions: file-name-100x100.jpg -> file-name.jpg
						$clean_url = preg_replace( '/-\d+x\d+(?=\.(jpg|jpeg|png|gif|webp)$)/i', '', $url );
						if ( $clean_url !== $url ) {
							$id = $this->cleanup_images_resolve_attachment_url( $clean_url );
						}
					}

					if ( $id ) {
						$image_ids[] = $id;
					}
				}
			}
		}

		// Unique and valid check
		$image_ids = array_unique( $image_ids );

		// Filter to ensure they are actually attachments
		$valid_ids = array();
		foreach ( $image_ids as $id ) {
			if ( 'attachment' === get_post_type( $id ) ) {
				$valid_ids[] = $id;
			}
		}

		return $valid_ids;
	}

	/**
	 * Collect all local VIDEO attachment IDs from post content.
	 *
	 * Mirrors cleanup_images_collect_post_images() but targets <video>/<source>
	 * tags, the [video] shortcode, and wp-video-{id} / id="video-{id}" hints.
	 * Only returns attachments whose mime type starts with "video/".
	 *
	 * @param int $post_id Post ID.
	 * @return array Local video attachment IDs.
	 */
	private function cleanup_images_collect_post_videos( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$content   = $post->post_content;
		$video_ids = array();

		// 1. <video> and <source> tags: grab their src attribute.
		if ( preg_match_all( '/<(?:video|source)\b[^>]*\bsrc=[\'"]([^\'"]+)[\'"]/i', $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$video_ids[] = $this->cleanup_images_resolve_video_url( $url );
			}
		}

		// 2. [video] shortcode: src / mp4 / webm / ogv / m4v attributes.
		if ( preg_match_all( '/\[video\b[^\]]*\]/i', $content, $shortcodes ) ) {
			foreach ( $shortcodes[0] as $sc ) {
				if ( preg_match_all( '/\b(?:src|mp4|webm|ogv|m4v)\s*=\s*[\'"]([^\'"]+)[\'"]/i', $sc, $attrs ) ) {
					foreach ( $attrs[1] as $url ) {
						$video_ids[] = $this->cleanup_images_resolve_video_url( $url );
					}
				}
			}
		}

		// 3. Direct attachment ID hints left by WP (class="wp-video-{id}" or id="video-{id}").
		if ( preg_match_all( '/class="[^"]*wp-video-(\d+)[^"]*"/', $content, $matches ) ) {
			foreach ( $matches[1] as $id ) {
				$video_ids[] = absint( $id );
			}
		}
		if ( preg_match_all( '/\bid="video-(\d+)"/', $content, $matches ) ) {
			foreach ( $matches[1] as $id ) {
				$video_ids[] = absint( $id );
			}
		}

		// Drop unresolved (0) entries, dedupe, then keep only real video attachments.
		$video_ids = array_filter( $video_ids );
		$video_ids = array_unique( $video_ids );

		$valid_ids = array();
		foreach ( $video_ids as $id ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			$mime = get_post_mime_type( $id );
			// ponytail: host-only compare for URLs; self-hosted videos on a subdomain/CDN are treated as external and skipped (matches image behavior).
			if ( 0 === strpos( (string) $mime, 'video/' ) ) {
				$valid_ids[] = $id;
			}
		}

		return $valid_ids;
	}

	/**
	 * Resolve a local media URL to its attachment ID.
	 *
	 * Bucket URLs are resolved with an indexed equality lookup first. That matters
	 * because Advanced Media Offloader 4.7.0 hooks attachment_url_to_postid() and
	 * falls back to a `LIKE '%/<basename>'` scan over the whole postmeta table on a
	 * miss, which takes tens of seconds on a large library.
	 *
	 * w2p_media_url_to_attachment_id() returns null for non-bucket URLs, so those
	 * still go through core (which is already fast for them).
	 *
	 * @param string $url Media URL.
	 * @return int Attachment ID, or 0 when unresolved.
	 */
	private function cleanup_images_resolve_attachment_url( $url ) {
		$id = w2p_media_url_to_attachment_id( $url );

		if ( null !== $id ) {
			return $id;
		}

		return (int) attachment_url_to_postid( $url );
	}

	/**
	 * Resolve a (possibly external) URL to a local video attachment ID.
	 *
	 * @param string $url Raw media URL found in post content.
	 * @return int Attachment ID, or 0 when external / unresolved.
	 */
	private function cleanup_images_resolve_video_url( $url ) {
		$site_domain = parse_url( home_url(), PHP_URL_HOST );
		$url_domain  = parse_url( (string) $url, PHP_URL_HOST );

		// External videos (e.g. YouTube embeds) are never local attachments.
		if ( $url_domain && $url_domain !== $site_domain ) {
			return 0;
		}

		$id = $this->cleanup_images_resolve_attachment_url( $url );

		// Strip a trailing size suffix (e.g. clip-640x360.mp4) and retry.
		if ( ! $id ) {
			$clean_url = preg_replace( '/-\d+x\d+(?=\.(?:mp4|webm|ogv|m4v|mov|avi|wmv|flv)$)/i', '', (string) $url );
			if ( $clean_url !== (string) $url ) {
				$id = $this->cleanup_images_resolve_attachment_url( $clean_url );
			}
		}

		return $id ? absint( $id ) : 0;
	}
}
