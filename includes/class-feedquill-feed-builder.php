<?php
/**
 * Pure feed-building logic for FeedQuill.
 *
 * This class intentionally has no WordPress or WooCommerce dependencies:
 * it receives normalized product items (plain arrays) and renders the
 * Google Merchant Center XML feed and the Meta catalog CSV feed.
 * That keeps the format logic unit-testable outside WordPress.
 *
 * Normalized item shape:
 * array(
 *   'id'                        => string,  // Unique offer id (SKU or product id).
 *   'item_group_id'             => string,  // Parent id for variations, '' otherwise.
 *   'title'                     => string,
 *   'description'               => string,
 *   'link'                      => string,  // Product URL.
 *   'image_link'                => string,  // Main image URL.
 *   'additional_image_links'    => string[],// Extra image URLs (max 10 used).
 *   'availability'              => string,  // in_stock|out_of_stock|preorder|backorder
 *   'condition'                 => string,  // new|refurbished|used
 *   'price'                     => float,   // Regular price.
 *   'sale_price'                => float,   // 0 when not on sale.
 *   'sale_price_effective_date' => string,  // ISO 8601 interval or ''.
 *   'brand'                     => string,
 *   'gtin'                      => string,
 *   'mpn'                       => string,
 *   'product_type'              => string,  // Store category path.
 *   'google_product_category'   => string,
 * )
 *
 * @package FeedQuill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders Google Merchant XML and Meta catalog CSV from normalized items.
 */
class FeedQuill_Feed_Builder {

	/**
	 * Validate one item, dropping the ones no channel would accept.
	 *
	 * Streaming form of validate_items(): the caller keeps only the set of
	 * ids already accepted (short strings), never the whole catalog, so
	 * duplicate SKUs are still caught across batches.
	 *
	 * @param array $item     Normalized item.
	 * @param array $seen_ids Accepted ids so far, updated in place.
	 * @return string Skip reason, or '' when the item is valid.
	 */
	public static function validate_item( array $item, array &$seen_ids ) {
		if ( empty( $item['id'] ) ) {
			return 'missing id';
		}
		if ( strlen( (string) $item['id'] ) > 50 ) {
			// Google caps id at 50 characters; sending it would be rejected.
			return 'id longer than 50 characters (shorten the SKU)';
		}
		if ( isset( $seen_ids[ (string) $item['id'] ] ) ) {
			return 'duplicate id (another product uses the same SKU)';
		}
		if ( empty( $item['title'] ) ) {
			return 'missing title';
		}
		if ( empty( $item['description'] ) ) {
			return 'missing description (add a product description)';
		}
		if ( empty( $item['link'] ) ) {
			return 'missing link';
		}
		if ( empty( $item['image_link'] ) ) {
			return 'missing image';
		}
		if ( ! isset( $item['price'] ) || (float) $item['price'] <= 0 ) {
			return 'missing or zero price';
		}

		$seen_ids[ (string) $item['id'] ] = true;
		return '';
	}

	/**
	 * Validate items, dropping the ones no channel would accept.
	 *
	 * @param array $items Normalized items.
	 * @return array{valid: array, skipped: array} Valid items and skip reasons keyed by id/index.
	 */
	public static function validate_items( array $items ) {
		$valid   = array();
		$skipped = array();

		$seen_ids = array();
		foreach ( $items as $index => $item ) {
			$key    = isset( $item['id'] ) && '' !== (string) $item['id'] ? (string) $item['id'] : '#' . $index;
			$reason = self::validate_item( $item, $seen_ids );

			if ( '' !== $reason ) {
				$skipped[ $key ] = $reason;
				continue;
			}

			$valid[] = $item;
		}

		return array(
			'valid'   => $valid,
			'skipped' => $skipped,
		);
	}

	/**
	 * Clean a product description for feed use: no shortcodes, no HTML.
	 *
	 * @param string $text Raw description.
	 * @return string Plain text, max 5000 chars (Google limit).
	 */
	public static function clean_description( $text ) {
		$text = (string) $text;

		if ( function_exists( 'strip_shortcodes' ) ) {
			$text = strip_shortcodes( $text );
		} else {
			// Fallback outside WordPress: drop [shortcode] and [/shortcode] tags.
			$text = preg_replace( '/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', ' ', $text );
		}

		$text = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', ' ', $text );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : preg_replace( '/<[^>]*>/', ' ', $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		$text = trim( $text );

		if ( function_exists( 'mb_substr' ) && mb_strlen( $text, 'UTF-8' ) > 5000 ) {
			$text = rtrim( mb_substr( $text, 0, 4997, 'UTF-8' ) ) . '...';
		} elseif ( strlen( $text ) > 5000 ) {
			$text = rtrim( substr( $text, 0, 4997 ) ) . '...';
		}

		return $text;
	}

	/**
	 * Format a price the way both channels expect: "19.99 USD".
	 *
	 * @param float  $amount   Price amount.
	 * @param string $currency ISO 4217 currency code.
	 * @return string
	 */
	public static function format_price( $amount, $currency ) {
		return number_format( (float) $amount, 2, '.', '' ) . ' ' . strtoupper( (string) $currency );
	}

	/**
	 * Build the Google Merchant Center feed (RSS 2.0 + g: namespace).
	 *
	 * @param array  $items    Normalized, already validated items.
	 * @param string $currency ISO 4217 currency code.
	 * @param array  $channel  Channel info: title, link, description.
	 * @return string XML document.
	 */
	public static function build_google_xml( array $items, $currency, array $channel ) {
		$out = self::google_xml_header( $channel );
		foreach ( $items as $item ) {
			$out .= self::google_xml_item( $item, $currency );
		}
		$out .= self::google_xml_footer();
		return $out;
	}

	/**
	 * Opening of the Google feed, up to and including the channel info.
	 *
	 * Streaming piece: write this, then one google_xml_item() per product,
	 * then google_xml_footer(), instead of building the whole feed string.
	 *
	 * @param array $channel Channel info: title, link, description.
	 * @return string
	 */
	public static function google_xml_header( array $channel ) {
		$out  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$out .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
		$out .= '<channel>' . "\n";
		$out .= '<title>' . self::xml( isset( $channel['title'] ) ? $channel['title'] : '' ) . '</title>' . "\n";
		$out .= '<link>' . self::xml( isset( $channel['link'] ) ? $channel['link'] : '' ) . '</link>' . "\n";
		$out .= '<description>' . self::xml( isset( $channel['description'] ) ? $channel['description'] : '' ) . '</description>' . "\n";
		return $out;
	}

	/**
	 * One <item> of the Google feed.
	 *
	 * @param array  $item     Normalized, already validated item.
	 * @param string $currency ISO 4217 currency code.
	 * @return string
	 */
	public static function google_xml_item( array $item, $currency ) {
		$out  = '<item>' . "\n";
		$out .= self::g( 'id', $item['id'] );
		$out .= self::g( 'title', self::truncate( $item['title'], 150 ) );
		$out .= self::g( 'description', $item['description'] );
		$out .= self::g( 'link', $item['link'] );
		$out .= self::g( 'image_link', $item['image_link'] );

		foreach ( array_slice( (array) ( isset( $item['additional_image_links'] ) ? $item['additional_image_links'] : array() ), 0, 10 ) as $extra ) {
			if ( '' !== (string) $extra ) {
				$out .= self::g( 'additional_image_link', $extra );
			}
		}

		$out .= self::g( 'availability', self::google_availability( isset( $item['availability'] ) ? $item['availability'] : 'in_stock' ) );
		$out .= self::g( 'condition', self::condition( $item ) );
		$out .= self::g( 'price', self::format_price( $item['price'], $currency ) );

		if ( ! empty( $item['sale_price'] ) && (float) $item['sale_price'] > 0 && (float) $item['sale_price'] < (float) $item['price'] ) {
			$out .= self::g( 'sale_price', self::format_price( $item['sale_price'], $currency ) );
			if ( ! empty( $item['sale_price_effective_date'] ) ) {
				$out .= self::g( 'sale_price_effective_date', $item['sale_price_effective_date'] );
			}
		}

		if ( ! empty( $item['brand'] ) ) {
			$out .= self::g( 'brand', $item['brand'] );
		}
		if ( ! empty( $item['gtin'] ) ) {
			$out .= self::g( 'gtin', $item['gtin'] );
		}
		if ( ! empty( $item['mpn'] ) ) {
			$out .= self::g( 'mpn', $item['mpn'] );
		}
		if ( empty( $item['gtin'] ) && empty( $item['mpn'] ) && empty( $item['brand'] ) ) {
			$out .= self::g( 'identifier_exists', 'no' );
		}
		if ( ! empty( $item['item_group_id'] ) ) {
			$out .= self::g( 'item_group_id', $item['item_group_id'] );
		}
		if ( ! empty( $item['google_product_category'] ) ) {
			$out .= self::g( 'google_product_category', $item['google_product_category'] );
		}
		if ( ! empty( $item['product_type'] ) ) {
			$out .= self::g( 'product_type', $item['product_type'] );
		}

		$out .= '</item>' . "\n";

		return $out;
	}

	/**
	 * Closing of the Google feed.
	 *
	 * @return string
	 */
	public static function google_xml_footer() {
		return '</channel>' . "\n" . '</rss>' . "\n";
	}

	/**
	 * Build the Meta catalog feed (CSV, per Meta catalog data feed spec).
	 *
	 * @param array  $items    Normalized, already validated items.
	 * @param string $currency ISO 4217 currency code.
	 * @return string CSV document.
	 */
	public static function build_meta_csv( array $items, $currency ) {
		$csv = self::meta_csv_header();
		foreach ( $items as $item ) {
			$csv .= self::meta_csv_row( $item, $currency );
		}
		return $csv;
	}

	/**
	 * Header row of the Meta feed.
	 *
	 * Streaming piece: write this, then one meta_csv_row() per product,
	 * instead of building the whole feed string.
	 *
	 * @return string
	 */
	public static function meta_csv_header() {
		return self::csv_row(
			array(
				'id',
				'title',
				'description',
				'availability',
				'condition',
				'price',
				'link',
				'image_link',
				'brand',
				'additional_image_link',
				'item_group_id',
				'google_product_category',
				'product_type',
				'sale_price',
				'sale_price_effective_date',
				'gtin',
				'mpn',
			)
		);
	}

	/**
	 * One row of the Meta feed.
	 *
	 * @param array  $item     Normalized, already validated item.
	 * @param string $currency ISO 4217 currency code.
	 * @return string
	 */
	public static function meta_csv_row( array $item, $currency ) {
		$extra_images = array_filter( array_slice( (array) ( isset( $item['additional_image_links'] ) ? $item['additional_image_links'] : array() ), 0, 10 ) );
		$on_sale      = ! empty( $item['sale_price'] ) && (float) $item['sale_price'] > 0 && (float) $item['sale_price'] < (float) $item['price'];

		return self::csv_row(
			array(
				(string) $item['id'],
				self::truncate( $item['title'], 200 ),
				(string) $item['description'],
				self::meta_availability( isset( $item['availability'] ) ? $item['availability'] : 'in_stock' ),
				self::condition( $item ),
				self::format_price( $item['price'], $currency ),
				(string) $item['link'],
				(string) $item['image_link'],
				isset( $item['brand'] ) ? (string) $item['brand'] : '',
				implode( ',', $extra_images ),
				isset( $item['item_group_id'] ) ? (string) $item['item_group_id'] : '',
				isset( $item['google_product_category'] ) ? (string) $item['google_product_category'] : '',
				isset( $item['product_type'] ) ? (string) $item['product_type'] : '',
				$on_sale ? self::format_price( $item['sale_price'], $currency ) : '',
				$on_sale && ! empty( $item['sale_price_effective_date'] ) ? (string) $item['sale_price_effective_date'] : '',
				isset( $item['gtin'] ) ? (string) $item['gtin'] : '',
				isset( $item['mpn'] ) ? (string) $item['mpn'] : '',
			)
		);
	}

	/**
	 * One CSV record with RFC 4180 quoting.
	 *
	 * Built manually instead of fputcsv(), whose $escape parameter is
	 * deprecated as of PHP 8.4 when omitted.
	 *
	 * @param array $row Field values.
	 * @return string Record terminated by a newline.
	 */
	private static function csv_row( array $row ) {
		$fields = array();
		foreach ( $row as $field ) {
			$field    = (string) $field;
			$fields[] = preg_match( '/[",\r\n]/', $field )
				? '"' . str_replace( '"', '""', $field ) . '"'
				: $field;
		}
		return implode( ',', $fields ) . "\n";
	}

	/**
	 * One <g:tag>value</g:tag> line.
	 *
	 * @param string $tag   Tag name without prefix.
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function g( $tag, $value ) {
		return '<g:' . $tag . '>' . self::xml( $value ) . '</g:' . $tag . '>' . "\n";
	}

	/**
	 * Escape a value for XML, stripping characters XML 1.0 forbids.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function xml( $value ) {
		$value = (string) $value;
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Truncate to a character limit without cutting multibyte chars.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private static function truncate( $text, $limit ) {
		$text = trim( (string) $text );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text, 'UTF-8' ) > $limit ) {
			return rtrim( mb_substr( $text, 0, $limit, 'UTF-8' ) );
		}
		return strlen( $text ) > $limit ? rtrim( substr( $text, 0, $limit ) ) : $text;
	}

	/**
	 * Normalized availability to Google value.
	 *
	 * @param string $availability Normalized value.
	 * @return string
	 */
	private static function google_availability( $availability ) {
		$allowed = array( 'in_stock', 'out_of_stock', 'preorder', 'backorder' );
		return in_array( $availability, $allowed, true ) ? $availability : 'in_stock';
	}

	/**
	 * Normalized availability to Meta value (Meta uses spaces).
	 *
	 * @param string $availability Normalized value.
	 * @return string
	 */
	private static function meta_availability( $availability ) {
		// Only the two values every Meta spec summary confirms. Anything
		// purchasable (including backorder) is "in stock" for Meta.
		return 'out_of_stock' === $availability ? 'out of stock' : 'in stock';
	}

	/**
	 * Validated condition value.
	 *
	 * @param array $item Normalized item.
	 * @return string
	 */
	private static function condition( array $item ) {
		$condition = isset( $item['condition'] ) ? (string) $item['condition'] : 'new';
		return in_array( $condition, array( 'new', 'refurbished', 'used' ), true ) ? $condition : 'new';
	}
}
