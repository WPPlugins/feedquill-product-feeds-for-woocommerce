<?php
/**
 * Streams WooCommerce products into feed files in uploads, in batches,
 * without ever holding the whole catalog or a whole feed in memory.
 *
 * @package FeedQuill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feed generation: product collection, file writing, logging, scheduling.
 */
class FeedQuill_Generator {

	const CRON_HOOK     = 'feedquill_regenerate_feeds';
	const SINGLE_HOOK   = 'feedquill_regenerate_feeds_soon';
	const OPTION_LOG    = 'feedquill_last_log';
	const OPTION_TOKEN  = 'feedquill_feed_token';
	const OPTION_LOCK   = 'feedquill_generation_lock';
	const UPLOAD_SUBDIR = 'feedquill';

	/** Products fetched per batch while streaming the catalog. */
	const BATCH_SIZE = 100;

	/**
	 * Seconds without a heartbeat after which a generation lock is
	 * considered abandoned (its process died) and may be taken over.
	 */
	const LOCK_STALE_SECONDS = 300;

	/**
	 * Default settings, merged under saved settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'enable_google'           => 1,
			'enable_meta'             => 1,
			'currency'                => '',
			'country'                 => '',
			'language'                => '',
			'include_categories'      => array(),
			'exclude_categories'      => array(),
			'stock_filter'            => 'all',
			'default_brand'           => '',
			'default_condition'       => 'new',
			'google_product_category' => '',
			'schedule'                => 'twicedaily',
		);
	}

	/**
	 * Current settings with defaults applied.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( 'feedquill_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::default_settings(), $saved );
	}

	/**
	 * Random token that keeps feed URLs stable but not guessable.
	 *
	 * @return string
	 */
	public static function get_token() {
		$token = get_option( self::OPTION_TOKEN, '' );
		if ( ! is_string( $token ) || strlen( $token ) < 16 ) {
			$token = wp_generate_password( 24, false, false );
			update_option( self::OPTION_TOKEN, $token, false );
		}
		return $token;
	}

	/**
	 * Absolute paths and public URLs of both feed files.
	 *
	 * @return array{google: array{path:string,url:string}, meta: array{path:string,url:string}}
	 */
	public static function feed_locations() {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . self::UPLOAD_SUBDIR . '/' . self::get_token();
		$url     = trailingslashit( $uploads['baseurl'] ) . self::UPLOAD_SUBDIR . '/' . self::get_token();

		return array(
			'google' => array(
				'path' => $dir . '/google-feed.xml',
				'url'  => $url . '/google-feed.xml',
			),
			'meta'   => array(
				'path' => $dir . '/meta-feed.csv',
				'url'  => $url . '/meta-feed.csv',
			),
		);
	}

	/**
	 * (Re)schedule the recurring regeneration from settings.
	 */
	public static function schedule() {
		$settings   = self::get_settings();
		$recurrence = in_array( $settings['schedule'], array( 'hourly', 'twicedaily', 'daily' ), true )
			? $settings['schedule']
			: 'twicedaily';

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			$current = wp_get_schedule( self::CRON_HOOK );
			if ( $current === $recurrence ) {
				return;
			}
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, $recurrence, self::CRON_HOOK );
	}

	/**
	 * Queue a near-term regeneration (product changed). Debounced.
	 */
	public static function schedule_soon() {
		if ( ! wp_next_scheduled( self::SINGLE_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::SINGLE_HOOK );
		}
	}

	/**
	 * Generate both enabled feeds now. Returns and stores the run log.
	 *
	 * The catalog is streamed in batches and each item is written straight
	 * to a temporary file, so memory stays bounded by the batch size no
	 * matter how large the store is. A lock keeps the recurring cron, the
	 * product-change callback and the manual button from generating at the
	 * same time; a run that cannot take the lock does nothing and leaves
	 * the previous log (and feeds) untouched.
	 *
	 * @return array Log entry: time, counts, skipped reasons, errors.
	 */
	public static function generate() {
		$settings = self::get_settings();
		$log      = array(
			'time'          => current_time( 'mysql' ),
			'google_count'  => 0,
			'meta_count'    => 0,
			'skipped'       => array(),
			'errors'        => array(),
			'missing_brand' => 0,
		);

		if ( ! class_exists( 'WooCommerce' ) ) {
			$log['errors'][] = 'WooCommerce is not active.';
			update_option( self::OPTION_LOG, $log, false );
			return $log;
		}

		$lock_token = self::acquire_lock();
		if ( null === $lock_token ) {
			$log['errors'][] = 'Feed generation is already running; skipped.';
			return $log;
		}

		try {
			$log = self::generate_locked( $settings, $log, $lock_token );
		} catch ( Throwable $e ) {
			// Temporary files are already cleaned up and the previous feeds
			// are still in place; only the log records what happened.
			$log['errors'][] = 'Feed generation failed: ' . $e->getMessage();
		} finally {
			self::release_lock( $lock_token );
		}

		update_option( self::OPTION_LOG, $log, false );
		return $log;
	}

	/**
	 * Stream the catalog into both feed files. Caller holds the lock.
	 *
	 * @param array  $settings   Plugin settings.
	 * @param array  $log        Log entry being built.
	 * @param string $lock_token Lock token, for the per-batch heartbeat.
	 * @return array Completed log entry.
	 * @throws RuntimeException When the lock is lost mid-run.
	 */
	private static function generate_locked( array $settings, array $log, $lock_token ) {
		$currency = '' !== $settings['currency']
			? strtoupper( $settings['currency'] )
			: get_woocommerce_currency();

		$locations = self::feed_locations();
		$dir       = dirname( $locations['google']['path'] );
		if ( ! wp_mkdir_p( $dir ) ) {
			$log['errors'][] = 'Could not create feed directory in uploads.';
			return $log;
		}
		self::protect_directory( dirname( $dir ) );
		self::protect_directory( $dir );

		$channels = array(
			'google' => array(
				'enabled' => ! empty( $settings['enable_google'] ),
				'path'    => $locations['google']['path'],
				'error'   => 'Could not write Google feed file.',
				'handle'  => null,
				'tmp'     => null,
				'failed'  => false,
			),
			'meta'   => array(
				'enabled' => ! empty( $settings['enable_meta'] ),
				'path'    => $locations['meta']['path'],
				'error'   => 'Could not write Meta feed file.',
				'handle'  => null,
				'tmp'     => null,
				'failed'  => false,
			),
		);

		if ( ! $channels['google']['enabled'] && ! $channels['meta']['enabled'] ) {
			// Nothing to write: do not walk the catalog for no output.
			return $log;
		}

		try {
			foreach ( $channels as $name => $channel ) {
				if ( ! $channel['enabled'] ) {
					continue;
				}
				// Unique temporary name per run: overlapping runs (possible
				// only if a stale lock was taken over) never share a file,
				// and the live feed is replaced atomically at the end.
				$channels[ $name ]['tmp'] = $channel['path'] . '.tmp.' . wp_generate_password( 8, false, false );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming write into uploads; WP_Filesystem only writes whole strings, which is what must be avoided on large catalogs.
				$handle = fopen( $channels[ $name ]['tmp'], 'wb' );
				if ( false === $handle ) {
					$channels[ $name ]['failed'] = true;
					$log['errors'][]             = $channel['error'];
					continue;
				}
				$channels[ $name ]['handle'] = $handle;
			}

			$headers = array(
				'google' => FeedQuill_Feed_Builder::google_xml_header(
					array(
						'title'       => get_bloginfo( 'name' ),
						'link'        => home_url( '/' ),
						'description' => get_bloginfo( 'description' ),
					)
				),
				'meta'   => FeedQuill_Feed_Builder::meta_csv_header(),
			);
			foreach ( $headers as $name => $header ) {
				self::write_to_channel( $channels, $name, $header, $log );
			}

			$seen_ids      = array();
			$valid_count   = 0;
			$skipped_total = 0;
			$item_index    = 0;
			$page          = 1;
			$found_count   = self::BATCH_SIZE;

			while ( self::BATCH_SIZE === $found_count ) {
				if ( ! self::any_channel_writable( $channels ) ) {
					break;
				}

				$args = array(
					'status'  => 'publish',
					'limit'   => self::BATCH_SIZE,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				);
				if ( ! empty( $settings['include_categories'] ) ) {
					$args['category'] = self::category_slugs( $settings['include_categories'] );
				}

				$products   = wc_get_products( $args );
				$batch_ids  = array();
				foreach ( $products as $product ) {
					$batch_ids[] = $product->get_id();
					if ( 'hidden' === $product->get_catalog_visibility() ) {
						continue;
					}
					if ( self::in_excluded_category( $product, $settings ) ) {
						continue;
					}

					$items = array();
					if ( $product->is_type( 'variable' ) ) {
						foreach ( $product->get_children() as $child_id ) {
							$batch_ids[] = $child_id;
							$variation   = wc_get_product( $child_id );
							if ( ! $variation || 'publish' !== $variation->get_status() ) {
								continue;
							}
							$item = self::normalize( $variation, $product, $settings );
							if ( null !== $item ) {
								$items[] = $item;
							}
						}
					} elseif ( $product->is_type( array( 'simple', 'external' ) ) ) {
						$item = self::normalize( $product, null, $settings );
						if ( null !== $item ) {
							$items[] = $item;
						}
					}
					// Grouped/bundle/subscription parents are not offers themselves.

					foreach ( $items as $item ) {
						$reason = FeedQuill_Feed_Builder::validate_item( $item, $seen_ids );
						if ( '' !== $reason ) {
							++$skipped_total;
							// Cap stored skip reasons so the option never
							// bloats on huge catalogs.
							if ( count( $log['skipped'] ) < 100 ) {
								$key                  = '' !== (string) $item['id'] ? (string) $item['id'] : '#' . $item_index;
								$log['skipped'][ $key ] = $reason;
							}
							++$item_index;
							continue;
						}
						++$item_index;
						++$valid_count;
						if ( empty( $item['brand'] ) && empty( $item['gtin'] ) && empty( $item['mpn'] ) ) {
							++$log['missing_brand'];
						}
						self::write_to_channel(
							$channels,
							'google',
							FeedQuill_Feed_Builder::google_xml_item( $item, $currency ),
							$log
						);
						self::write_to_channel(
							$channels,
							'meta',
							FeedQuill_Feed_Builder::meta_csv_row( $item, $currency ),
							$log
						);
					}
					unset( $items, $item );
				}

				$found_count = count( $products );
				++$page;

				// Free the batch: product objects and their post/meta cache
				// entries must not accumulate across the whole catalog.
				unset( $products, $product );
				foreach ( $batch_ids as $batch_id ) {
					wp_cache_delete( $batch_id, 'posts' );
					wp_cache_delete( $batch_id, 'post_meta' );
				}
				unset( $batch_ids );

				if ( ! self::heartbeat_lock( $lock_token ) ) {
					throw new RuntimeException( 'generation lock was lost mid-run; previous feeds kept.' );
				}
			}

			if ( $skipped_total > 100 ) {
				$log['skipped_total'] = $skipped_total;
			}

			self::write_to_channel( $channels, 'google', FeedQuill_Feed_Builder::google_xml_footer(), $log );

			foreach ( $channels as $name => $channel ) {
				if ( ! $channel['enabled'] || $channel['failed'] ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the streaming handle opened above.
				if ( ! fclose( $channel['handle'] ) ) {
					$channels[ $name ]['handle'] = null;
					$channels[ $name ]['failed'] = true;
					$log['errors'][]             = $channel['error'];
					continue;
				}
				$channels[ $name ]['handle'] = null;
				// Atomic replace: readers (Google/Meta) always see either
				// the complete previous feed or the complete new one.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename -- Same-directory rename for atomic feed replacement.
				if ( rename( $channel['tmp'], $channel['path'] ) ) {
					$channels[ $name ]['tmp']    = null;
					$log[ $name . '_count' ]    = $valid_count;
				} else {
					$channels[ $name ]['failed'] = true;
					$log['errors'][]             = $channel['error'];
				}
			}
		} finally {
			// Any channel that did not finish cleanly keeps its previous
			// feed: close and remove its temporary file.
			foreach ( $channels as $channel ) {
				if ( null !== $channel['handle'] ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the streaming handle opened above.
					fclose( $channel['handle'] );
				}
				if ( null !== $channel['tmp'] && file_exists( $channel['tmp'] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink -- Removing this run's own temporary file.
					unlink( $channel['tmp'] );
				}
			}
		}

		return $log;
	}

	/**
	 * Write one chunk to a channel, marking it failed on write error.
	 *
	 * A failed channel keeps its previous feed; the other channel is
	 * unaffected. The error is logged once, when the channel first fails.
	 *
	 * @param array  $channels Channel state, updated in place.
	 * @param string $name     Channel name: google|meta.
	 * @param string $contents Chunk to write.
	 * @param array  $log      Log entry, updated in place.
	 */
	private static function write_to_channel( array &$channels, $name, $contents, array &$log ) {
		if ( ! $channels[ $name ]['enabled'] || $channels[ $name ]['failed'] ) {
			return;
		}
		$handle    = $channels[ $name ]['handle'];
		$remaining = strlen( $contents );
		$offset    = 0;
		while ( $remaining > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming write into uploads; see fopen note in generate_locked().
			$written = fwrite( $handle, substr( $contents, $offset ) );
			if ( false === $written || 0 === $written ) {
				$channels[ $name ]['failed'] = true;
				$log['errors'][]             = $channels[ $name ]['error'];
				return;
			}
			$offset    += $written;
			$remaining -= $written;
		}
	}

	/**
	 * Whether at least one enabled channel can still be written.
	 *
	 * @param array $channels Channel state.
	 * @return bool
	 */
	private static function any_channel_writable( array $channels ) {
		foreach ( $channels as $channel ) {
			if ( $channel['enabled'] && ! $channel['failed'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Take the generation lock, or return null if another run holds it.
	 *
	 * add_option() is the atomic step: option_name is unique in the
	 * database, so exactly one competing process creates the lock. A lock
	 * with no heartbeat for LOCK_STALE_SECONDS belongs to a process that
	 * died mid-run and may be taken over.
	 *
	 * @return string|null Lock token when acquired, null when busy.
	 */
	private static function acquire_lock() {
		$token = wp_generate_password( 16, false, false );
		if ( add_option( self::OPTION_LOCK, array( $token, time() ), '', false ) ) {
			return $token;
		}
		$current = get_option( self::OPTION_LOCK );
		if ( is_array( $current ) && isset( $current[1] ) && time() - (int) $current[1] > self::LOCK_STALE_SECONDS ) {
			delete_option( self::OPTION_LOCK );
			if ( add_option( self::OPTION_LOCK, array( $token, time() ), '', false ) ) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * Renew our lock; false when it is no longer ours.
	 *
	 * @param string $lock_token Lock token from acquire_lock().
	 * @return bool
	 */
	private static function heartbeat_lock( $lock_token ) {
		$current = get_option( self::OPTION_LOCK );
		if ( ! is_array( $current ) || ! isset( $current[0] ) || $current[0] !== $lock_token ) {
			return false;
		}
		update_option( self::OPTION_LOCK, array( $lock_token, time() ), false );
		return true;
	}

	/**
	 * Release the lock, but only if it is still ours.
	 *
	 * @param string $lock_token Lock token from acquire_lock().
	 */
	private static function release_lock( $lock_token ) {
		$current = get_option( self::OPTION_LOCK );
		if ( is_array( $current ) && isset( $current[0] ) && $current[0] === $lock_token ) {
			delete_option( self::OPTION_LOCK );
		}
	}

	/**
	 * Last generation log, or empty array if never generated.
	 *
	 * @return array
	 */
	public static function last_log() {
		$log = get_option( self::OPTION_LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Normalize one product or variation into a feed item.
	 *
	 * @param WC_Product      $product  Product or variation.
	 * @param WC_Product|null $parent_product Parent product for variations.
	 * @param array           $settings Plugin settings.
	 * @return array|null Null when filtered out by settings (e.g. stock filter).
	 */
	private static function normalize( $product, $parent_product, array $settings ) {
		$in_stock = $product->is_in_stock();
		if ( 'instock' === $settings['stock_filter'] && ! $in_stock ) {
			return null;
		}

		$base = $parent_product ? $parent_product : $product;

		$regular = (float) $product->get_regular_price();
		$sale    = (float) $product->get_sale_price();
		if ( $regular <= 0 && $sale > 0 ) {
			$regular = $sale;
			$sale    = 0.0;
		}
		$on_sale = $sale > 0 && $sale < $regular && $product->is_on_sale();

		$sale_dates = '';
		if ( $on_sale ) {
			$from = $product->get_date_on_sale_from();
			$to   = $product->get_date_on_sale_to();
			if ( $from && $to ) {
				$sale_dates = $from->date( 'Y-m-d\TH:iO' ) . ' / ' . $to->date( 'Y-m-d\TH:iO' );
			}
		}

		$title = $base->get_name();
		if ( $parent_product ) {
			// Do not skip attributes already in the variation name: the title
			// base here is the parent name, which does not carry them, so
			// skipping would give every variation the same title.
			$summary = wc_get_formatted_variation( $product, true, false, false );
			$summary = trim( wp_strip_all_tags( $summary ) );
			if ( '' !== $summary ) {
				$title .= ' - ' . $summary;
			}
		}

		$description = $base->get_short_description();
		if ( '' === trim( (string) $description ) ) {
			$description = $base->get_description();
		}
		// No description stays empty on purpose: the builder skips the item
		// with a log reason instead of faking a description from the title.
		$description = FeedQuill_Feed_Builder::clean_description( $description );

		$image_id = $product->get_image_id();
		if ( ! $image_id && $parent_product ) {
			$image_id = $parent_product->get_image_id();
		}
		$image_url = $image_id ? wp_get_attachment_url( $image_id ) : '';

		$additional = array();
		foreach ( $base->get_gallery_image_ids() as $gallery_id ) {
			$url = wp_get_attachment_url( $gallery_id );
			if ( $url && $url !== $image_url ) {
				$additional[] = $url;
			}
			if ( count( $additional ) >= 10 ) {
				break;
			}
		}

		$sku = (string) $product->get_sku();
		if ( '' === $sku && $parent_product ) {
			$sku = (string) $parent_product->get_sku();
		}
		$id = '' !== $sku ? $sku : (string) $product->get_id();

		// Backorder items are purchasable, so they ship as in_stock.
		// Google requires an availability_date for backorder/preorder and
		// WooCommerce has no reliable date to declare; inventing one would
		// be false data.
		$availability = $in_stock ? 'in_stock' : 'out_of_stock';

		return array(
			'id'                        => $id,
			'item_group_id'             => $parent_product ? ( '' !== (string) $parent_product->get_sku() ? (string) $parent_product->get_sku() : (string) $parent_product->get_id() ) : '',
			'title'                     => $title,
			'description'               => $description,
			'link'                      => get_permalink( $product->get_id() ),
			'image_link'                => $image_url ? $image_url : '',
			'additional_image_links'    => $additional,
			'availability'              => $availability,
			'condition'                 => $settings['default_condition'],
			'price'                     => $regular,
			'sale_price'                => $on_sale ? $sale : 0.0,
			'sale_price_effective_date' => $sale_dates,
			'brand'                     => self::brand( $base, $settings ),
			'gtin'                      => self::gtin( $product, $parent_product ),
			'mpn'                       => $sku,
			'product_type'              => self::category_path( $base ),
			'google_product_category'   => $settings['google_product_category'],
		);
	}

	/**
	 * Brand from product attribute/meta, falling back to the default setting.
	 *
	 * @param WC_Product $product  Base product.
	 * @param array      $settings Plugin settings.
	 * @return string
	 */
	private static function brand( $product, array $settings ) {
		foreach ( array( 'pa_brand', 'brand' ) as $attribute ) {
			$value = $product->get_attribute( $attribute );
			if ( '' !== trim( (string) $value ) ) {
				$parts = array_map( 'trim', explode( ',', $value ) );
				return $parts[0];
			}
		}
		$meta = get_post_meta( $product->get_id(), '_brand', true );
		if ( '' !== trim( (string) $meta ) ) {
			return trim( (string) $meta );
		}
		return (string) $settings['default_brand'];
	}

	/**
	 * GTIN from WooCommerce global unique ID or common meta keys.
	 *
	 * @param WC_Product      $product Product or variation.
	 * @param WC_Product|null $parent_product  Parent product.
	 * @return string Digits only, or ''.
	 */
	private static function gtin( $product, $parent_product ) {
		$candidates = array( $product );
		if ( $parent_product ) {
			$candidates[] = $parent_product;
		}
		$meta_keys = array( '_gtin', '_wpm_gtin_code', '_barcode', 'gtin', 'ean', '_ean' );

		foreach ( $candidates as $candidate ) {
			if ( method_exists( $candidate, 'get_global_unique_id' ) ) {
				$value = preg_replace( '/\D/', '', (string) $candidate->get_global_unique_id() );
				if ( in_array( strlen( $value ), array( 8, 12, 13, 14 ), true ) ) {
					return $value;
				}
			}
			foreach ( $meta_keys as $key ) {
				$value = preg_replace( '/\D/', '', (string) get_post_meta( $candidate->get_id(), $key, true ) );
				if ( in_array( strlen( $value ), array( 8, 12, 13, 14 ), true ) ) {
					return $value;
				}
			}
		}
		return '';
	}

	/**
	 * Deepest category path, e.g. "Clothing > Shoes > Running".
	 *
	 * @param WC_Product $product Base product.
	 * @return string
	 */
	private static function category_path( $product ) {
		$term_ids = $product->get_category_ids();
		if ( empty( $term_ids ) ) {
			return '';
		}

		$deepest = null;
		$depth   = -1;
		foreach ( $term_ids as $term_id ) {
			$ancestors = get_ancestors( $term_id, 'product_cat' );
			if ( count( $ancestors ) > $depth ) {
				$depth   = count( $ancestors );
				$deepest = $term_id;
			}
		}

		$names = array();
		foreach ( array_reverse( get_ancestors( $deepest, 'product_cat' ) ) as $ancestor_id ) {
			$term = get_term( $ancestor_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = $term->name;
			}
		}
		$term = get_term( $deepest, 'product_cat' );
		if ( $term && ! is_wp_error( $term ) ) {
			$names[] = $term->name;
		}

		return implode( ' > ', $names );
	}

	/**
	 * Whether the product sits in an excluded category (or a child of one).
	 *
	 * @param WC_Product $product  Product.
	 * @param array      $settings Plugin settings.
	 * @return bool
	 */
	private static function in_excluded_category( $product, array $settings ) {
		if ( empty( $settings['exclude_categories'] ) ) {
			return false;
		}
		$excluded = array_map( 'intval', (array) $settings['exclude_categories'] );
		foreach ( $product->get_category_ids() as $term_id ) {
			if ( in_array( (int) $term_id, $excluded, true ) ) {
				return true;
			}
			foreach ( get_ancestors( $term_id, 'product_cat' ) as $ancestor_id ) {
				if ( in_array( (int) $ancestor_id, $excluded, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Category term IDs to slugs for wc_get_products().
	 *
	 * @param array $term_ids Term IDs.
	 * @return string[]
	 */
	private static function category_slugs( array $term_ids ) {
		$slugs = array();
		foreach ( $term_ids as $term_id ) {
			$term = get_term( (int) $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$slugs[] = $term->slug;
			}
		}
		return $slugs;
	}

	/**
	 * Drop a silence index file so the directory cannot be listed.
	 *
	 * @param string $dir Directory path.
	 */
	private static function protect_directory( $dir ) {
		$index = trailingslashit( $dir ) . 'index.html';
		if ( ! file_exists( $index ) ) {
			global $wp_filesystem;
			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}
			if ( $wp_filesystem ) {
				$wp_filesystem->put_contents( $index, '', FS_CHMOD_FILE );
			}
		}
	}
}
