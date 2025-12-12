<?php
/**
 * Plugin Name: FC Sale Category Sync
 * Description: Assigns a configurable product_cat to products currently on sale; removes it when not on sale. Runs nightly via WP-Cron and provides a manual Sync button with batch processing for large catalogs.
 * Version: 2.0.0
 * Author: Full Circle Web
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FC_Sale_Category_Sync {

	/**
	 * Option keys
	 */
	const OPTION_CAT_ID   = 'fc_sale_cat_sync_category_id';
	const OPTION_LAST     = 'fc_sale_cat_sync_last_result';
	const OPTION_BATCH    = 'fc_sale_cat_sync_batch_size';

	/**
	 * Cron hook name
	 */
	const CRON_HOOK = 'fc_sale_cat_sync_cron';

	/**
	 * Default batch size for processing
	 */
	const DEFAULT_BATCH_SIZE = 500;

	/**
	 * Singleton instance
	 */
	private static ?self $instance = null;

	/**
	 * Get singleton instance
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor for singleton
	 */
	private function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize hooks
	 */
	private function init_hooks(): void {
		// Check WooCommerce dependency
		add_action( 'admin_init', [ $this, 'check_woocommerce_dependency' ] );

		// Cron
		add_action( self::CRON_HOOK, [ $this, 'run_sync' ] );

		// Admin
		add_action( 'admin_menu', [ $this, 'admin_menu' ] );
		add_action( 'admin_post_fc_sale_cat_sync_now', [ $this, 'handle_manual_sync' ] );
		add_action( 'admin_post_fc_sale_cat_sync_save_settings', [ $this, 'handle_save_settings' ] );
		add_action( 'admin_notices', [ $this, 'admin_notices' ] );

		// AJAX for async sync
		add_action( 'wp_ajax_fc_sale_cat_sync_ajax', [ $this, 'handle_ajax_sync' ] );

		// Real-time hooks for immediate sync when sale status changes
		add_action( 'woocommerce_product_set_stock', [ $this, 'maybe_sync_single_product' ] );
		add_action( 'woocommerce_variation_set_stock', [ $this, 'maybe_sync_single_product' ] );
		add_action( 'save_post_product', [ $this, 'on_product_save' ], 20, 2 );

		// Clear caches when category is updated
		add_action( 'edited_product_cat', [ $this, 'clear_category_caches' ] );
	}

	/**
	 * Plugin activation
	 */
	public static function activate(): void {
		// Schedule daily at 2:15am in site's timezone
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$timezone   = wp_timezone();
			$now        = new DateTime( 'now', $timezone );
			$target     = new DateTime( 'tomorrow 02:15:00', $timezone );
			$first_run  = $target->getTimestamp();

			wp_schedule_event( $first_run, 'daily', self::CRON_HOOK );
		}

		// Set default options if not exist
		if ( false === get_option( self::OPTION_CAT_ID ) ) {
			add_option( self::OPTION_CAT_ID, 0, '', 'no' );
		}
		if ( false === get_option( self::OPTION_BATCH ) ) {
			add_option( self::OPTION_BATCH, self::DEFAULT_BATCH_SIZE, '', 'no' );
		}

		// Flush rewrite rules
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation
	 */
	public static function deactivate(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}

		// Clear any pending batch data
		delete_transient( 'fc_sale_cat_sync_batch_data' );
	}

	/**
	 * Check if WooCommerce is active
	 */
	public function check_woocommerce_dependency(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', function() {
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'FC Sale Category Sync requires WooCommerce to be installed and activated.', 'fc-sale-cat-sync' );
				echo '</p></div>';
			} );
		}
	}

	/**
	 * Get configured sale category ID
	 */
	public function get_sale_category_id(): int {
		return (int) get_option( self::OPTION_CAT_ID, 0 );
	}

	/**
	 * Get batch size
	 */
	public function get_batch_size(): int {
		return (int) get_option( self::OPTION_BATCH, self::DEFAULT_BATCH_SIZE );
	}

	/**
	 * Validate that the sale category exists
	 */
	public function validate_sale_category(): bool {
		$cat_id = $this->get_sale_category_id();
		if ( $cat_id <= 0 ) {
			return false;
		}

		$term = get_term( $cat_id, 'product_cat' );
		return ( $term && ! is_wp_error( $term ) );
	}

	/**
	 * Register admin menu
	 */
	public function admin_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Sale Category Sync', 'fc-sale-cat-sync' ),
			__( 'Sale Category Sync', 'fc-sale-cat-sync' ),
			'manage_woocommerce',
			'fc-sale-category-sync',
			[ $this, 'render_admin_page' ]
		);
	}

	/**
	 * Admin notices
	 */
	public function admin_notices(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || 'fc-sale-category-sync' !== $_GET['page'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['fc_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['fc_notice'] ) ) : '';

		if ( 'synced' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Sale category sync completed successfully.', 'fc-sale-cat-sync' );
			echo '</p></div>';
		} elseif ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Settings saved successfully.', 'fc-sale-cat-sync' );
			echo '</p></div>';
		} elseif ( 'error_no_cat' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			esc_html_e( 'Please configure a valid sale category before syncing.', 'fc-sale-cat-sync' );
			echo '</p></div>';
		} elseif ( 'error_invalid_cat' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			esc_html_e( 'The selected category does not exist. Please choose a valid category.', 'fc-sale-cat-sync' );
			echo '</p></div>';
		}
	}

	/**
	 * Render admin page
	 */
	public function render_admin_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'fc-sale-cat-sync' ) );
		}

		$last       = get_option( self::OPTION_LAST, [] );
		$cat_id     = $this->get_sale_category_id();
		$batch_size = $this->get_batch_size();
		$cat_valid  = $this->validate_sale_category();

		// Get all product categories for dropdown
		$categories = get_terms( [
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		] );

		$next_scheduled = wp_next_scheduled( self::CRON_HOOK );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Sale Category Sync', 'fc-sale-cat-sync' ); ?></h1>

			<!-- Settings Section -->
			<div class="card" style="max-width: 800px; margin-bottom: 20px;">
				<h2><?php esc_html_e( 'Settings', 'fc-sale-cat-sync' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'fc_sale_cat_sync_save_settings' ); ?>
					<input type="hidden" name="action" value="fc_sale_cat_sync_save_settings" />

					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="fc_sale_cat_id"><?php esc_html_e( 'Sale Category', 'fc-sale-cat-sync' ); ?></label>
							</th>
							<td>
								<select name="fc_sale_cat_id" id="fc_sale_cat_id" class="regular-text">
									<option value="0"><?php esc_html_e( '— Select Category —', 'fc-sale-cat-sync' ); ?></option>
									<?php if ( ! is_wp_error( $categories ) ) : ?>
										<?php foreach ( $categories as $cat ) : ?>
											<option value="<?php echo esc_attr( $cat->term_id ); ?>" <?php selected( $cat_id, $cat->term_id ); ?>>
												<?php echo esc_html( $cat->name ); ?> (ID: <?php echo esc_html( $cat->term_id ); ?>)
											</option>
										<?php endforeach; ?>
									<?php endif; ?>
								</select>
								<?php if ( $cat_id > 0 && ! $cat_valid ) : ?>
									<p class="description" style="color: #d63638;">
										<?php esc_html_e( 'Warning: The currently configured category does not exist!', 'fc-sale-cat-sync' ); ?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="fc_batch_size"><?php esc_html_e( 'Batch Size', 'fc-sale-cat-sync' ); ?></label>
							</th>
							<td>
								<input type="number" name="fc_batch_size" id="fc_batch_size"
									   value="<?php echo esc_attr( $batch_size ); ?>"
									   min="50" max="2000" step="50" class="small-text" />
								<p class="description">
									<?php esc_html_e( 'Number of products to process per batch. Lower values use less memory but take longer.', 'fc-sale-cat-sync' ); ?>
								</p>
							</td>
						</tr>
					</table>

					<p>
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Save Settings', 'fc-sale-cat-sync' ); ?></button>
					</p>
				</form>
			</div>

			<!-- Last Run Section -->
			<?php if ( ! empty( $last ) ) : ?>
				<div class="card" style="max-width: 800px; margin-bottom: 20px;">
					<h2><?php esc_html_e( 'Last Sync Results', 'fc-sale-cat-sync' ); ?></h2>
					<table class="widefat striped" style="max-width: 500px;">
						<tbody>
							<tr>
								<th><?php esc_html_e( 'Time', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( $last['time'] ?? '—' ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Products Added', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( (string) ( $last['added'] ?? 0 ) ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Products Removed', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( (string) ( $last['removed'] ?? 0 ) ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Total Processed', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( (string) ( $last['total_processed'] ?? 0 ) ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Duration', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( $last['duration'] ?? '—' ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Trigger', 'fc-sale-cat-sync' ); ?></th>
								<td><?php echo esc_html( $last['note'] ?? '—' ); ?></td>
							</tr>
							<?php if ( ! empty( $last['errors'] ) ) : ?>
								<tr>
									<th><?php esc_html_e( 'Errors', 'fc-sale-cat-sync' ); ?></th>
									<td style="color: #d63638;"><?php echo esc_html( implode( ', ', $last['errors'] ) ); ?></td>
								</tr>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<!-- Manual Sync Section -->
			<div class="card" style="max-width: 800px; margin-bottom: 20px;">
				<h2><?php esc_html_e( 'Manual Sync', 'fc-sale-cat-sync' ); ?></h2>

				<?php if ( ! $cat_valid ) : ?>
					<p style="color: #d63638;">
						<?php esc_html_e( 'Please configure a valid sale category in settings before syncing.', 'fc-sale-cat-sync' ); ?>
					</p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="fc-sync-form">
						<?php wp_nonce_field( 'fc_sale_cat_sync_now' ); ?>
						<input type="hidden" name="action" value="fc_sale_cat_sync_now" />
						<p>
							<button type="submit" class="button button-primary" id="fc-sync-btn">
								<?php esc_html_e( 'Sync Now', 'fc-sale-cat-sync' ); ?>
							</button>
							<span id="fc-sync-status" style="margin-left: 10px;"></span>
						</p>
					</form>
				<?php endif; ?>
			</div>

			<!-- Cron Info Section -->
			<div class="card" style="max-width: 800px;">
				<h2><?php esc_html_e( 'Scheduled Sync', 'fc-sale-cat-sync' ); ?></h2>
				<?php if ( $next_scheduled ) : ?>
					<p>
						<strong><?php esc_html_e( 'Next scheduled run:', 'fc-sale-cat-sync' ); ?></strong>
						<?php
						$next_time = wp_date( 'Y-m-d H:i:s', $next_scheduled );
						echo esc_html( $next_time );
						?>
					</p>
				<?php else : ?>
					<p style="color: #d63638;">
						<?php esc_html_e( 'No sync is currently scheduled. Try deactivating and reactivating the plugin.', 'fc-sale-cat-sync' ); ?>
					</p>
				<?php endif; ?>

				<p class="description">
					<?php esc_html_e( 'Note: WP-Cron runs when your site receives traffic. For reliable scheduling, configure a real server cron job to hit wp-cron.php.', 'fc-sale-cat-sync' ); ?>
				</p>
			</div>
		</div>

		<style>
			.card { background: #fff; border: 1px solid #ccd0d4; padding: 15px 20px; box-shadow: 0 1px 1px rgba(0,0,0,.04); }
			.card h2 { margin-top: 0; }
		</style>
		<?php
	}

	/**
	 * Handle settings save
	 */
	public function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'fc-sale-cat-sync' ) );
		}
		check_admin_referer( 'fc_sale_cat_sync_save_settings' );

		$cat_id     = isset( $_POST['fc_sale_cat_id'] ) ? absint( $_POST['fc_sale_cat_id'] ) : 0;
		$batch_size = isset( $_POST['fc_batch_size'] ) ? absint( $_POST['fc_batch_size'] ) : self::DEFAULT_BATCH_SIZE;

		// Validate batch size bounds
		$batch_size = max( 50, min( 2000, $batch_size ) );

		// Validate category exists if set
		$notice = 'saved';
		if ( $cat_id > 0 ) {
			$term = get_term( $cat_id, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				$notice = 'error_invalid_cat';
			}
		}

		if ( 'saved' === $notice ) {
			update_option( self::OPTION_CAT_ID, $cat_id, false );
			update_option( self::OPTION_BATCH, $batch_size, false );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=fc-sale-category-sync&fc_notice=' . $notice ) );
		exit;
	}

	/**
	 * Handle manual sync
	 */
	public function handle_manual_sync(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'fc-sale-cat-sync' ) );
		}
		check_admin_referer( 'fc_sale_cat_sync_now' );

		if ( ! $this->validate_sale_category() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=fc-sale-category-sync&fc_notice=error_no_cat' ) );
			exit;
		}

		$this->run_sync( true );

		wp_safe_redirect( admin_url( 'admin.php?page=fc-sale-category-sync&fc_notice=synced' ) );
		exit;
	}

	/**
	 * Handle AJAX sync (for future async implementation)
	 */
	public function handle_ajax_sync(): void {
		check_ajax_referer( 'fc_sale_cat_sync_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}

		if ( ! $this->validate_sale_category() ) {
			wp_send_json_error( [ 'message' => 'Invalid sale category configuration.' ] );
		}

		$result = $this->run_sync( true );
		wp_send_json_success( $result );
	}

	/**
	 * Sync single product when saved
	 */
	public function on_product_save( int $post_id, \WP_Post $post ): void {
		// Skip autosaves and revisions
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( 'product' !== $post->post_type ) {
			return;
		}

		$this->maybe_sync_single_product( $post_id );
	}

	/**
	 * Maybe sync a single product's sale category
	 */
	public function maybe_sync_single_product( $product_or_id ): void {
		if ( ! $this->validate_sale_category() ) {
			return;
		}

		$product_id = is_object( $product_or_id ) ? $product_or_id->get_id() : (int) $product_or_id;

		// Get the main product (not variation)
		$parent_id = wp_get_post_parent_id( $product_id );
		$target_id = $parent_id ? (int) $parent_id : $product_id;

		$product = wc_get_product( $target_id );
		if ( ! $product ) {
			return;
		}

		$sale_cat_id = $this->get_sale_category_id();
		$is_on_sale  = $product->is_on_sale();
		$has_cat     = has_term( $sale_cat_id, 'product_cat', $target_id );

		if ( $is_on_sale && ! $has_cat ) {
			wp_add_object_terms( $target_id, $sale_cat_id, 'product_cat' );
			$this->clear_product_caches( $target_id );
		} elseif ( ! $is_on_sale && $has_cat ) {
			wp_remove_object_terms( $target_id, $sale_cat_id, 'product_cat' );
			$this->clear_product_caches( $target_id );
		}
	}

	/**
	 * Core sync logic with batch processing
	 */
	public function run_sync( bool $manual = false ): array {
		$start_time = microtime( true );
		$errors     = [];

		// Validate WooCommerce
		if ( ! function_exists( 'wc_get_product_ids_on_sale' ) ) {
			$result = [
				'time'            => current_time( 'mysql' ),
				'added'           => 0,
				'removed'         => 0,
				'total_processed' => 0,
				'duration'        => '0s',
				'note'            => 'WooCommerce not active.',
				'errors'          => [ 'WooCommerce not active' ],
			];
			update_option( self::OPTION_LAST, $result, false );
			return $result;
		}

		// Validate category
		if ( ! $this->validate_sale_category() ) {
			$result = [
				'time'            => current_time( 'mysql' ),
				'added'           => 0,
				'removed'         => 0,
				'total_processed' => 0,
				'duration'        => '0s',
				'note'            => 'Sale category not configured.',
				'errors'          => [ 'Sale category not configured or invalid' ],
			];
			update_option( self::OPTION_LAST, $result, false );
			return $result;
		}

		$sale_cat_id = $this->get_sale_category_id();
		$batch_size  = $this->get_batch_size();

		// 1) Get on-sale product IDs (normalize variations to parent)
		$raw_on_sale_ids = array_map( 'intval', wc_get_product_ids_on_sale() );

		$on_sale_product_ids = [];
		foreach ( $raw_on_sale_ids as $id ) {
			$parent_id = wp_get_post_parent_id( $id );
			$on_sale_product_ids[] = $parent_id ? (int) $parent_id : (int) $id;
		}
		$on_sale_product_ids = array_values( array_unique( $on_sale_product_ids ) );

		// 2) Get products currently in sale category (batched query)
		$current_sale_cat_products = $this->get_products_in_category( $sale_cat_id, $batch_size );

		// 3) Calculate differences
		$to_add    = array_diff( $on_sale_product_ids, $current_sale_cat_products );
		$to_remove = array_diff( $current_sale_cat_products, $on_sale_product_ids );

		$added_count   = 0;
		$removed_count = 0;

		// 4) Add sale category to products (batched)
		foreach ( array_chunk( $to_add, $batch_size ) as $batch ) {
			foreach ( $batch as $product_id ) {
				$result = wp_add_object_terms( $product_id, $sale_cat_id, 'product_cat' );
				if ( is_wp_error( $result ) ) {
					$errors[] = "Failed to add category to product {$product_id}: " . $result->get_error_message();
				} else {
					$added_count++;
				}
			}
			// Allow some breathing room for large batches
			if ( count( $batch ) >= $batch_size ) {
				wp_cache_flush();
			}
		}

		// 5) Remove sale category from products (batched)
		foreach ( array_chunk( $to_remove, $batch_size ) as $batch ) {
			foreach ( $batch as $product_id ) {
				$result = wp_remove_object_terms( $product_id, $sale_cat_id, 'product_cat' );
				if ( is_wp_error( $result ) ) {
					$errors[] = "Failed to remove category from product {$product_id}: " . $result->get_error_message();
				} else {
					$removed_count++;
				}
			}
			if ( count( $batch ) >= $batch_size ) {
				wp_cache_flush();
			}
		}

		// 6) Clear caches for affected products
		$affected_ids = array_unique( array_merge( $to_add, $to_remove ) );
		foreach ( $affected_ids as $product_id ) {
			$this->clear_product_caches( (int) $product_id );
		}

		// 7) Update term counts
		wp_update_term_count_now( [ $sale_cat_id ], 'product_cat' );

		// 8) Clear WooCommerce transients
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			delete_transient( 'wc_products_onsale' );
		}

		$duration = round( microtime( true ) - $start_time, 2 );

		$result = [
			'time'            => current_time( 'mysql' ),
			'added'           => $added_count,
			'removed'         => $removed_count,
			'total_processed' => count( $affected_ids ),
			'duration'        => $duration . 's',
			'note'            => $manual ? 'Manual run' : 'Cron run',
			'errors'          => array_slice( $errors, 0, 10 ), // Limit stored errors
		];

		update_option( self::OPTION_LAST, $result, false );

		// Log for debugging
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! empty( $errors ) ) {
			error_log( 'FC Sale Category Sync errors: ' . implode( '; ', $errors ) );
		}

		return $result;
	}

	/**
	 * Get all products in a category with batched queries
	 */
	private function get_products_in_category( int $term_id, int $batch_size ): array {
		$all_ids = [];
		$page    = 1;

		do {
			$query = new WP_Query( [
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'posts_per_page'   => $batch_size,
				'paged'            => $page,
				'no_found_rows'    => false, // Need this for pagination
				'suppress_filters' => true,
				'tax_query'        => [
					[
						'taxonomy' => 'product_cat',
						'field'    => 'term_id',
						'terms'    => [ $term_id ],
					],
				],
			] );

			$all_ids = array_merge( $all_ids, array_map( 'intval', $query->posts ) );
			$page++;

		} while ( $query->max_num_pages >= $page );

		return $all_ids;
	}

	/**
	 * Clear product-related caches
	 */
	private function clear_product_caches( int $product_id ): void {
		// WooCommerce product transients
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}

		// Clear object cache for this product
		clean_post_cache( $product_id );

		// Clear term relationship cache
		clean_object_term_cache( $product_id, 'product_cat' );
	}

	/**
	 * Clear category caches when a category is edited
	 */
	public function clear_category_caches( int $term_id ): void {
		clean_term_cache( $term_id, 'product_cat' );
	}
}

// Initialize singleton
add_action( 'plugins_loaded', function() {
	FC_Sale_Category_Sync::instance();
}, 20 );

// Activation/deactivation hooks must be registered outside the class
register_activation_hook( __FILE__, [ 'FC_Sale_Category_Sync', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'FC_Sale_Category_Sync', 'deactivate' ] );
