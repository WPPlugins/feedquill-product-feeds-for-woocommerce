<?php
/**
 * Admin settings screen for FeedQuill.
 *
 * @package FeedQuill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings page under WooCommerce (or Settings when WooCommerce is absent).
 */
class FeedQuill_Admin {

	const OPTION_GROUP = 'feedquill_settings_group';
	const PAGE_SLUG    = 'feedquill-product-feeds';

	/**
	 * Hook everything admin-side.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_feedquill_regenerate', array( __CLASS__, 'handle_regenerate' ) );
		add_action( 'update_option_feedquill_settings', array( __CLASS__, 'after_settings_saved' ), 10, 0 );
	}

	/**
	 * Capability required to manage feeds.
	 *
	 * @return string
	 */
	public static function capability() {
		return current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options'; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers manage_woocommerce.
	}

	/**
	 * Add the submenu page.
	 */
	public static function add_menu() {
		$parent = class_exists( 'WooCommerce' ) ? 'woocommerce' : 'options-general.php';
		add_submenu_page(
			$parent,
			__( 'Product Feeds', 'feedquill-product-feeds-for-woocommerce' ),
			__( 'Product Feeds', 'feedquill-product-feeds-for-woocommerce' ),
			self::capability(),
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Register the settings option with sanitization.
	 */
	public static function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			'feedquill_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => FeedQuill_Generator::default_settings(),
			)
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = FeedQuill_Generator::default_settings();

		$currency = isset( $input['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( $input['currency'] ) ) ) : '';
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$currency = '';
		}
		$country = isset( $input['country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $input['country'] ) ) ) : '';
		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$country = '';
		}
		$language = isset( $input['language'] ) ? sanitize_text_field( wp_unslash( $input['language'] ) ) : '';
		if ( ! preg_match( '/^[a-z]{2}([_-][A-Za-z]{2})?$/', $language ) ) {
			$language = '';
		}

		$condition = isset( $input['default_condition'] ) ? sanitize_key( wp_unslash( $input['default_condition'] ) ) : 'new';
		if ( ! in_array( $condition, array( 'new', 'refurbished', 'used' ), true ) ) {
			$condition = 'new';
		}
		$stock_filter = isset( $input['stock_filter'] ) ? sanitize_key( wp_unslash( $input['stock_filter'] ) ) : 'all';
		if ( ! in_array( $stock_filter, array( 'all', 'instock' ), true ) ) {
			$stock_filter = 'all';
		}
		$schedule = isset( $input['schedule'] ) ? sanitize_key( wp_unslash( $input['schedule'] ) ) : 'twicedaily';
		if ( ! in_array( $schedule, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
			$schedule = 'twicedaily';
		}

		return array_merge(
			$defaults,
			array(
				'enable_google'           => empty( $input['enable_google'] ) ? 0 : 1,
				'enable_meta'             => empty( $input['enable_meta'] ) ? 0 : 1,
				'currency'                => $currency,
				'country'                 => $country,
				'language'                => $language,
				'include_categories'      => self::sanitize_term_ids( isset( $input['include_categories'] ) ? wp_unslash( $input['include_categories'] ) : array() ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized to absint list in sanitize_term_ids().
				'exclude_categories'      => self::sanitize_term_ids( isset( $input['exclude_categories'] ) ? wp_unslash( $input['exclude_categories'] ) : array() ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized to absint list in sanitize_term_ids().
				'stock_filter'            => $stock_filter,
				'default_brand'           => isset( $input['default_brand'] ) ? sanitize_text_field( wp_unslash( $input['default_brand'] ) ) : '',
				'default_condition'       => $condition,
				'google_product_category' => isset( $input['google_product_category'] ) ? sanitize_text_field( wp_unslash( $input['google_product_category'] ) ) : '',
				'schedule'                => $schedule,
			)
		);
	}

	/**
	 * Sanitize a list of term IDs.
	 *
	 * @param mixed $values Raw values.
	 * @return int[]
	 */
	private static function sanitize_term_ids( $values ) {
		if ( ! is_array( $values ) ) {
			return array();
		}
		$ids = array_map( 'absint', $values );
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * After settings change: reschedule and regenerate soon.
	 */
	public static function after_settings_saved() {
		FeedQuill_Generator::schedule();
		FeedQuill_Generator::schedule_soon();
	}

	/**
	 * Handle the "Regenerate now" button.
	 */
	public static function handle_regenerate() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'feedquill-product-feeds-for-woocommerce' ) );
		}
		check_admin_referer( 'feedquill_regenerate' );

		FeedQuill_Generator::generate();

		$redirect = add_query_arg(
			array(
				'page'              => self::PAGE_SLUG,
				'feedquill-updated' => '1',
			),
			admin_url( class_exists( 'WooCommerce' ) ? 'admin.php' : 'options-general.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'feedquill-product-feeds-for-woocommerce' ) );
		}

		$settings  = FeedQuill_Generator::get_settings();
		$locations = FeedQuill_Generator::feed_locations();
		$log       = FeedQuill_Generator::last_log();
		$terms     = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Product Feeds for Google & Meta', 'feedquill-product-feeds-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'FeedQuill keeps two product feed files in sync with your catalog. Paste each URL into Google Merchant Center or Meta Commerce Manager once; the files refresh automatically on schedule and shortly after products change.', 'feedquill-product-feeds-for-woocommerce' ); ?></p>

			<?php if ( ! class_exists( 'WooCommerce' ) ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'WooCommerce is not active. Feeds cannot be generated until it is.', 'feedquill-product-feeds-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status flag after redirect. ?>
			<?php if ( isset( $_GET['feedquill-updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Feeds regenerated.', 'feedquill-product-feeds-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Your feed URLs', 'feedquill-product-feeds-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Google Merchant Center (XML)', 'feedquill-product-feeds-for-woocommerce' ); ?></th>
					<td><input type="text" class="large-text code" readonly value="<?php echo esc_url( $locations['google']['url'] ); ?>" onclick="this.select();" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Meta catalog (CSV)', 'feedquill-product-feeds-for-woocommerce' ); ?></th>
					<td><input type="text" class="large-text code" readonly value="<?php echo esc_url( $locations['meta']['url'] ); ?>" onclick="this.select();" /></td>
				</tr>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:2em;">
				<input type="hidden" name="action" value="feedquill_regenerate" />
				<?php wp_nonce_field( 'feedquill_regenerate' ); ?>
				<?php submit_button( __( 'Regenerate now', 'feedquill-product-feeds-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( ! empty( $log ) ) : ?>
				<h2><?php esc_html_e( 'Last generation', 'feedquill-product-feeds-for-woocommerce' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: 1: date/time, 2: Google item count, 3: Meta item count. */
						esc_html__( '%1$s — Google: %2$d products, Meta: %3$d products.', 'feedquill-product-feeds-for-woocommerce' ),
						esc_html( isset( $log['time'] ) ? $log['time'] : '' ),
						(int) ( isset( $log['google_count'] ) ? $log['google_count'] : 0 ),
						(int) ( isset( $log['meta_count'] ) ? $log['meta_count'] : 0 )
					);
					?>
				</p>
				<?php if ( ! empty( $log['errors'] ) ) : ?>
					<div class="notice notice-error"><ul>
						<?php foreach ( (array) $log['errors'] as $error ) : ?>
							<li><?php echo esc_html( $error ); ?></li>
						<?php endforeach; ?>
					</ul></div>
				<?php endif; ?>
				<?php if ( ! empty( $log['missing_brand'] ) ) : ?>
					<div class="notice notice-warning"><p>
						<?php
						printf(
							/* translators: %d: number of products without brand. */
							esc_html__( '%d products have no brand, GTIN or SKU. Add a brand attribute to the products or set a default brand below so catalog identifiers are complete.', 'feedquill-product-feeds-for-woocommerce' ),
							(int) $log['missing_brand']
						);
						?>
					</p></div>
				<?php endif; ?>
				<?php if ( ! empty( $log['skipped'] ) ) : ?>
					<p><strong><?php esc_html_e( 'Skipped products (fix these to include them):', 'feedquill-product-feeds-for-woocommerce' ); ?></strong></p>
					<ul>
						<?php foreach ( (array) $log['skipped'] as $id => $reason ) : ?>
							<li><code><?php echo esc_html( $id ); ?></code> — <?php echo esc_html( $reason ); ?></li>
						<?php endforeach; ?>
					</ul>
					<?php if ( ! empty( $log['skipped_total'] ) ) : ?>
						<p>
							<?php
							printf(
								/* translators: %d: total skipped products. */
								esc_html__( 'Showing first 100 of %d skipped products.', 'feedquill-product-feeds-for-woocommerce' ),
								(int) $log['skipped_total']
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'feedquill-product-feeds-for-woocommerce' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Channels', 'feedquill-product-feeds-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" name="feedquill_settings[enable_google]" value="1" <?php checked( $settings['enable_google'], 1 ); ?> /> <?php esc_html_e( 'Google Merchant Center feed', 'feedquill-product-feeds-for-woocommerce' ); ?></label><br />
							<label><input type="checkbox" name="feedquill_settings[enable_meta]" value="1" <?php checked( $settings['enable_meta'], 1 ); ?> /> <?php esc_html_e( 'Meta catalog feed', 'feedquill-product-feeds-for-woocommerce' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-currency"><?php esc_html_e( 'Currency', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="feedquill-currency" name="feedquill_settings[currency]" maxlength="3" size="5" value="<?php echo esc_attr( $settings['currency'] ); ?>" placeholder="<?php echo esc_attr( class_exists( 'WooCommerce' ) ? get_woocommerce_currency() : 'USD' ); ?>" />
							<p class="description"><?php esc_html_e( 'ISO 4217 code. Leave empty to use the store currency. Prices are not converted.', 'feedquill-product-feeds-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-country"><?php esc_html_e( 'Target country', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="feedquill-country" name="feedquill_settings[country]" maxlength="2" size="5" value="<?php echo esc_attr( $settings['country'] ); ?>" placeholder="US" />
							<p class="description"><?php esc_html_e( 'For your own reference. The feed file does not carry country or language; set the same values in Merchant Center / Commerce Manager when you add the feed URL.', 'feedquill-product-feeds-for-woocommerce' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-language"><?php esc_html_e( 'Feed language', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="feedquill-language" name="feedquill_settings[language]" maxlength="5" size="8" value="<?php echo esc_attr( $settings['language'] ); ?>" placeholder="en" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Include only categories', 'feedquill-product-feeds-for-woocommerce' ); ?></th>
						<td><?php self::render_category_checkboxes( 'include_categories', $terms, (array) $settings['include_categories'] ); ?>
							<p class="description"><?php esc_html_e( 'Leave all unchecked to include every category.', 'feedquill-product-feeds-for-woocommerce' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Exclude categories', 'feedquill-product-feeds-for-woocommerce' ); ?></th>
						<td><?php self::render_category_checkboxes( 'exclude_categories', $terms, (array) $settings['exclude_categories'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-stock"><?php esc_html_e( 'Stock filter', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<select id="feedquill-stock" name="feedquill_settings[stock_filter]">
								<option value="all" <?php selected( $settings['stock_filter'], 'all' ); ?>><?php esc_html_e( 'All products (with availability status)', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
								<option value="instock" <?php selected( $settings['stock_filter'], 'instock' ); ?>><?php esc_html_e( 'In stock only', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-brand"><?php esc_html_e( 'Default brand', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="feedquill-brand" class="regular-text" name="feedquill_settings[default_brand]" value="<?php echo esc_attr( $settings['default_brand'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used when a product has no brand attribute, so feed items carry a brand value.', 'feedquill-product-feeds-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-condition"><?php esc_html_e( 'Default condition', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<select id="feedquill-condition" name="feedquill_settings[default_condition]">
								<option value="new" <?php selected( $settings['default_condition'], 'new' ); ?>><?php esc_html_e( 'New', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
								<option value="refurbished" <?php selected( $settings['default_condition'], 'refurbished' ); ?>><?php esc_html_e( 'Refurbished', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
								<option value="used" <?php selected( $settings['default_condition'], 'used' ); ?>><?php esc_html_e( 'Used', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-gpc"><?php esc_html_e( 'Google product category', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="feedquill-gpc" class="large-text" name="feedquill_settings[google_product_category]" value="<?php echo esc_attr( $settings['google_product_category'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional default applied to every product. Use the exact value from Google\'s product taxonomy. Leave empty to let Google classify.', 'feedquill-product-feeds-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="feedquill-schedule"><?php esc_html_e( 'Refresh schedule', 'feedquill-product-feeds-for-woocommerce' ); ?></label></th>
						<td>
							<select id="feedquill-schedule" name="feedquill_settings[schedule]">
								<option value="hourly" <?php selected( $settings['schedule'], 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
								<option value="twicedaily" <?php selected( $settings['schedule'], 'twicedaily' ); ?>><?php esc_html_e( 'Twice daily', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
								<option value="daily" <?php selected( $settings['schedule'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'feedquill-product-feeds-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render category checkboxes for one setting.
	 *
	 * @param string    $field   Setting key.
	 * @param WP_Term[] $terms  Product categories.
	 * @param int[]     $checked Checked term IDs.
	 */
	private static function render_category_checkboxes( $field, $terms, $checked ) {
		if ( empty( $terms ) ) {
			esc_html_e( 'No product categories yet.', 'feedquill-product-feeds-for-woocommerce' );
			return;
		}
		$checked = array_map( 'intval', $checked );
		echo '<div style="max-height:160px;overflow:auto;border:1px solid #dcdcde;padding:8px 12px;background:#fff;">';
		foreach ( $terms as $term ) {
			printf(
				'<label style="display:block;"><input type="checkbox" name="feedquill_settings[%1$s][]" value="%2$d" %3$s /> %4$s</label>',
				esc_attr( $field ),
				(int) $term->term_id,
				checked( in_array( (int) $term->term_id, $checked, true ), true, false ),
				esc_html( $term->name )
			);
		}
		echo '</div>';
	}
}
