<?php
/**
 * Indexed Content settings.
 *
 * Decides which product data goes into the search index (Settings → Index tab)
 * and so which "Scope" options a Search Preset can offer. Also the single source
 * of truth for:
 *
 *  - the index field label each search field is stored under,
 *  - which taxonomies (brand, custom product taxonomies) and custom field keys are indexed,
 *  - what the current index was actually built with, so the index-first search is only
 *    used for fields the index really contains.
 *
 * Index field labels (wp_nivo_search_index.field, varchar(20)):
 *
 *   title, sku (SKU + GTIN/UPC/EAN/ISBN), content (description), excerpt (short
 *   description), category, tag, id, brand, attribute,
 *   tx_<16 hex> (one per custom taxonomy), cf_<16 hex> (one per custom field key).
 *
 * @package NivoSearch
 * @since   2.2.0
 */

namespace NivoSearch;

defined( 'ABSPATH' ) || exit;

class Index_Fields {

	/**
	 * Option: enabled index field keys.
	 */
	const OPTION_FIELDS = 'nivo_search_index_fields';

	/**
	 * Option: custom product taxonomies to index.
	 */
	const OPTION_TAXONOMIES = 'nivo_search_index_taxonomies';

	/**
	 * Option: custom field (post meta) keys to index.
	 */
	const OPTION_META_KEYS = 'nivo_search_index_meta_keys';

	/**
	 * Option: the configuration the current index was built with.
	 */
	const OPTION_BUILT = 'nivo_search_index_built';

	/**
	 * Most custom field keys that can be indexed.
	 */
	const MAX_META_KEYS = 20;

	/**
	 * Brand taxonomies probed in order: WooCommerce core, then common brand plugins.
	 */
	const BRAND_TAXONOMIES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' );

	/**
	 * Product taxonomies never offered under "Taxonomies": covered by their own
	 * option (category, tag, brand, attributes) or internal to WooCommerce.
	 */
	const EXCLUDED_TAXONOMIES = array( 'product_cat', 'product_tag', 'product_type', 'product_visibility', 'product_shipping_class', 'translation_priority' );

	/**
	 * Index field definitions, in display order.
	 *
	 * @return array<string,array{label:string,help:string,default:int}>
	 */
	public static function definitions() {
		return array(
			'title'         => array(
				'label'   => __( 'Title', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Words in the product name.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'sku'           => array(
				'label'   => __( 'SKU', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Product and variation SKUs.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'codes'         => array(
				'label'   => __( 'GTIN, UPC, EAN, ISBN', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Barcode numbers on products and variations. Searched together with the SKU.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'content'       => array(
				'label'   => __( 'Description', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Words from the first part of the full description.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'excerpt'       => array(
				'label'   => __( 'Short description', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Words from the short description.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'category'      => array(
				'label'   => __( 'Category', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Names of the product\'s categories.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'tag'           => array(
				'label'   => __( 'Tag', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Names of the product\'s tags.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'id'            => array(
				'label'   => __( 'ID', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'The product ID. Matches only when the whole search is the ID, e.g. "1234" or "#1234".', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 0,
			),
			'brand'         => array(
				'label'   => __( 'Brand', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Names of the product\'s brands.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 0,
			),
			'attributes'    => array(
				'label'   => __( 'Attributes', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Attribute values, such as size, colour or material.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 1,
			),
			'taxonomies'    => array(
				'label'   => __( 'Taxonomies', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Term names from other product taxonomies you choose below.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 0,
			),
			'custom_fields' => array(
				'label'   => __( 'Custom Fields', 'nivo-ajax-search-for-woocommerce' ),
				'help'    => __( 'Values of the product custom fields (meta keys) you list below.', 'nivo-ajax-search-for-woocommerce' ),
				'default' => 0,
			),
		);
	}

	/**
	 * Default enabled field keys (what NivoSearch indexed before this setting existed).
	 *
	 * @return string[]
	 */
	public static function default_fields() {
		return array_keys(
			array_filter(
				self::definitions(),
				static function ( $definition ) {
					return ! empty( $definition['default'] );
				}
			)
		);
	}

	/**
	 * Enabled index field keys.
	 *
	 * @return string[]
	 */
	public static function get_fields() {
		$stored = get_option( self::OPTION_FIELDS, null );
		$fields = is_array( $stored ) ? self::sanitize_fields( $stored ) : self::default_fields();

		/**
		 * Filters the product data written to the search index.
		 *
		 * @since 2.2.0
		 * @param string[] $fields Enabled index field keys (see Index_Fields::definitions()).
		 */
		return self::sanitize_fields( (array) apply_filters( 'nivo_search_index_fields', $fields ) );
	}

	/**
	 * Whether an index field is enabled.
	 *
	 * Brand also needs a brand taxonomy on the site; Taxonomies and Custom Fields
	 * need at least one taxonomy / key chosen.
	 *
	 * @param string $key Index field key.
	 * @return bool
	 */
	public static function is_enabled( $key ) {
		if ( ! in_array( $key, self::get_fields(), true ) ) {
			return false;
		}

		switch ( $key ) {
			case 'brand':
				return '' !== self::get_brand_taxonomy();
			case 'taxonomies':
				return ! empty( self::get_taxonomies() );
			case 'custom_fields':
				return ! empty( self::get_meta_keys() );
		}

		return true;
	}

	/**
	 * Brand taxonomy slug, or '' when the site has none.
	 *
	 * @return string
	 */
	public static function get_brand_taxonomy() {
		$found = '';
		foreach ( self::BRAND_TAXONOMIES as $candidate ) {
			if ( taxonomy_exists( $candidate ) ) {
				$found = $candidate;
				break;
			}
		}

		/**
		 * Filters the taxonomy used for "Brand".
		 *
		 * @since 2.2.0
		 * @param string $taxonomy Taxonomy slug, or '' for none.
		 */
		$taxonomy = (string) apply_filters( 'nivo_search_brand_taxonomy', $found );

		return self::is_product_taxonomy( $taxonomy ) ? $taxonomy : '';
	}

	/**
	 * Product taxonomies that can be indexed under "Taxonomies", as slug => label.
	 *
	 * @return array<string,string>
	 */
	public static function get_available_taxonomies() {
		$brand = self::get_brand_taxonomy();
		$list  = array();

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $slug => $taxonomy ) {
			if ( in_array( $slug, self::EXCLUDED_TAXONOMIES, true ) || 0 === strpos( $slug, 'pa_' ) || $slug === $brand || empty( $taxonomy->show_ui ) ) {
				continue;
			}
			$list[ $slug ] = isset( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : $slug;
		}

		/**
		 * Filters the product taxonomies offered under "Taxonomies".
		 *
		 * @since 2.2.0
		 * @param array<string,string> $list Taxonomy slug => label.
		 */
		$list = (array) apply_filters( 'nivo_search_indexable_taxonomies', $list );

		foreach ( array_keys( $list ) as $slug ) {
			if ( ! self::is_product_taxonomy( (string) $slug ) || $slug === $brand ) {
				unset( $list[ $slug ] );
			}
		}

		return $list;
	}

	/**
	 * Custom taxonomies to index (empty when "Taxonomies" is off).
	 *
	 * @return string[]
	 */
	public static function get_taxonomies() {
		if ( ! in_array( 'taxonomies', self::get_fields(), true ) ) {
			return array();
		}

		return self::sanitize_taxonomies( (array) get_option( self::OPTION_TAXONOMIES, array() ) );
	}

	/**
	 * Custom field keys to index (empty when "Custom Fields" is off).
	 *
	 * @return string[]
	 */
	public static function get_meta_keys() {
		if ( ! in_array( 'custom_fields', self::get_fields(), true ) ) {
			return array();
		}

		return self::sanitize_meta_keys( (array) get_option( self::OPTION_META_KEYS, array() ) );
	}

	/**
	 * Raw stored lists, for the settings form (kept while their toggle is off).
	 *
	 * @return array{taxonomies:string[],meta_keys:string[]}
	 */
	public static function get_stored_lists() {
		return array(
			'taxonomies' => self::sanitize_taxonomies( (array) get_option( self::OPTION_TAXONOMIES, array() ) ),
			'meta_keys'  => self::sanitize_meta_keys( (array) get_option( self::OPTION_META_KEYS, array() ) ),
		);
	}

	/**
	 * Save the settings form.
	 *
	 * @param array $raw {fields: string[], taxonomies: string[], meta_keys: string (one per line) or string[]}.
	 * @return bool Whether what gets indexed changed.
	 */
	public static function save( $raw ) {
		$before = self::config();

		$meta_keys = isset( $raw['meta_keys'] ) ? $raw['meta_keys'] : array();
		if ( is_string( $meta_keys ) ) {
			$meta_keys = preg_split( '/\r\n|\r|\n/', $meta_keys );
		}

		update_option( self::OPTION_FIELDS, self::sanitize_fields( isset( $raw['fields'] ) ? (array) $raw['fields'] : array() ) );
		update_option( self::OPTION_TAXONOMIES, self::sanitize_taxonomies( isset( $raw['taxonomies'] ) ? (array) $raw['taxonomies'] : array() ) );
		update_option( self::OPTION_META_KEYS, self::sanitize_meta_keys( (array) $meta_keys ) );

		return self::config() !== $before;
	}

	/**
	 * What the index is configured to contain now.
	 *
	 * @return array{fields:string[],taxonomies:string[],meta_keys:string[]}
	 */
	public static function config() {
		$fields = array_values(
			array_filter(
				self::get_fields(),
				array( __CLASS__, 'is_enabled' )
			)
		);

		return array(
			'fields'     => $fields,
			'taxonomies' => self::get_taxonomies(),
			'meta_keys'  => self::get_meta_keys(),
			'brand'      => in_array( 'brand', $fields, true ) ? self::get_brand_taxonomy() : '',
		);
	}

	/**
	 * What the current index was built with.
	 *
	 * Indexes built before this setting existed contain the default fields.
	 *
	 * @return array{fields:string[],taxonomies:string[],meta_keys:string[],brand:string}
	 */
	public static function built_config() {
		$built = get_option( self::OPTION_BUILT, null );

		if ( ! is_array( $built ) ) {
			return array(
				'fields'     => self::default_fields(),
				'taxonomies' => array(),
				'meta_keys'  => array(),
				'brand'      => '',
			);
		}

		return wp_parse_args(
			$built,
			array(
				'fields'     => array(),
				'taxonomies' => array(),
				'meta_keys'  => array(),
				'brand'      => '',
			)
		);
	}

	/**
	 * Record that the index now holds the current configuration (end of a rebuild).
	 *
	 * @param array|null $config Configuration the rebuild used; current one when null.
	 * @return void
	 */
	public static function mark_built( $config = null ) {
		update_option( self::OPTION_BUILT, is_array( $config ) ? $config : self::config(), false );
	}

	/**
	 * Whether the index must be rebuilt for the settings to take effect.
	 *
	 * @return bool
	 */
	public static function needs_rebuild() {
		return self::config() !== self::built_config();
	}

	/**
	 * Search Preset "Scope" options => the index fields that must be enabled to offer them.
	 *
	 * @return array<string,string[]>
	 */
	public static function scope_map() {
		return array(
			'search_in_title'         => array( 'title' ),
			'search_in_sku'           => array( 'sku', 'codes' ),
			'search_in_attributes'    => array( 'attributes' ),
			'search_in_content'       => array( 'content' ),
			'search_in_excerpt'       => array( 'excerpt' ),
			'search_in_category'      => array( 'category' ),
			'search_in_tag'           => array( 'tag' ),
			'search_in_id'            => array( 'id' ),
			'search_in_brand'         => array( 'brand' ),
			'search_in_taxonomies'    => array( 'taxonomies' ),
			'search_in_custom_fields' => array( 'custom_fields' ),
		);
	}

	/**
	 * Whether a Scope option can be used (its data is indexed).
	 *
	 * @param string $scope_key Preset setting key, e.g. search_in_brand.
	 * @return bool
	 */
	public static function is_scope_available( $scope_key ) {
		$map = self::scope_map();
		if ( ! isset( $map[ $scope_key ] ) ) {
			return false;
		}

		foreach ( $map[ $scope_key ] as $field ) {
			if ( self::is_enabled( $field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Search fields for a preset's Scope settings, limited to indexed data.
	 *
	 * Taxonomies / custom fields: the ones the preset picked that are indexed; when
	 * the preset picked none, every indexed one.
	 *
	 * @param array $settings Preset settings.
	 * @return string[] Search fields (see label_for()).
	 */
	public static function search_fields_for( $settings ) {
		$simple = array(
			'search_in_title'      => 'title',
			'search_in_content'    => 'content',
			'search_in_excerpt'    => 'excerpt',
			'search_in_sku'        => 'sku',
			'search_in_attributes' => 'attributes',
			'search_in_category'   => 'category',
			'search_in_tag'        => 'tag',
			'search_in_id'         => 'id',
			'search_in_brand'      => 'brand',
		);
		$fields = array();

		foreach ( $simple as $key => $field ) {
			if ( ! empty( $settings[ $key ] ) && self::is_scope_available( $key ) ) {
				$fields[] = $field;
			}
		}

		if ( ! empty( $settings['search_in_taxonomies'] ) && self::is_scope_available( 'search_in_taxonomies' ) ) {
			$indexed = self::get_taxonomies();
			$picked  = array_values( array_intersect( $indexed, (array) ( $settings['search_taxonomies'] ?? array() ) ) );
			foreach ( empty( $picked ) ? $indexed : $picked as $taxonomy ) {
				$fields[] = 'tax:' . $taxonomy;
			}
		}

		if ( ! empty( $settings['search_in_custom_fields'] ) && self::is_scope_available( 'search_in_custom_fields' ) ) {
			$indexed = self::get_meta_keys();
			$picked  = array_values( array_intersect( $indexed, (array) ( $settings['search_custom_fields'] ?? array() ) ) );
			foreach ( empty( $picked ) ? $indexed : $picked as $meta_key ) {
				$fields[] = 'meta:' . $meta_key;
			}
		}

		return $fields;
	}

	/**
	 * Index label for a search field, or '' when the field has none.
	 *
	 * Search fields: title, sku, content, excerpt, attributes, category, tag, brand,
	 * id (looked up separately, see Index_Query), tax:<taxonomy>, meta:<key>.
	 *
	 * @param string $field Search field.
	 * @return string
	 */
	public static function label_for( $field ) {
		$field = (string) $field;

		if ( 0 === strpos( $field, 'tax:' ) ) {
			return self::taxonomy_label( substr( $field, 4 ) );
		}
		if ( 0 === strpos( $field, 'meta:' ) ) {
			return self::meta_label( substr( $field, 5 ) );
		}

		$map = array(
			'title'      => 'title',
			'sku'        => 'sku',
			'content'    => 'content',
			'excerpt'    => 'excerpt',
			'attributes' => 'attribute',
			'category'   => 'category',
			'tag'        => 'tag',
			'brand'      => 'brand',
			'id'         => 'id',
		);

		return isset( $map[ $field ] ) ? $map[ $field ] : '';
	}

	/**
	 * Index labels for a list of search fields ('id' excluded: it is matched as a whole).
	 *
	 * @param string[] $fields Search fields.
	 * @return string[]
	 */
	public static function labels_for( $fields ) {
		$labels = array();
		foreach ( (array) $fields as $field ) {
			$label = self::label_for( $field );
			if ( '' !== $label && 'id' !== $label ) {
				$labels[ $label ] = true;
			}
		}

		return array_keys( $labels );
	}

	/**
	 * Whether the current index contains a search field.
	 *
	 * @param string $field Search field.
	 * @return bool
	 */
	public static function is_built( $field ) {
		$built  = self::built_config();
		$fields = (array) $built['fields'];
		$field  = (string) $field;

		if ( 0 === strpos( $field, 'tax:' ) ) {
			return in_array( 'taxonomies', $fields, true ) && in_array( substr( $field, 4 ), (array) $built['taxonomies'], true );
		}
		if ( 0 === strpos( $field, 'meta:' ) ) {
			return in_array( 'custom_fields', $fields, true ) && in_array( substr( $field, 5 ), (array) $built['meta_keys'], true );
		}

		switch ( $field ) {
			case 'sku':
				return in_array( 'sku', $fields, true ) || in_array( 'codes', $fields, true );
			case 'content':
			case 'excerpt':
				// Indexes built with the nivo_search_index_content filter off hold no description words.
				return in_array( $field, $fields, true ) && (bool) get_option( 'nivo_search_index_has_content', 1 );
			case 'attributes':
				return in_array( 'attributes', $fields, true );
			case 'brand':
				return in_array( 'brand', $fields, true ) && '' !== (string) $built['brand'] && $built['brand'] === self::get_brand_taxonomy();
			default:
				return in_array( $field, $fields, true );
		}
	}

	/**
	 * Label for a custom taxonomy: "tx_" + 16 hex characters (fits the 20-char column).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	public static function taxonomy_label( $taxonomy ) {
		return 'tx_' . substr( md5( (string) $taxonomy ), 0, 16 );
	}

	/**
	 * Label for a custom field key: "cf_" + 16 hex characters.
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public static function meta_label( $key ) {
		return 'cf_' . substr( md5( (string) $key ), 0, 16 );
	}

	/**
	 * Keep known field keys, in definition order.
	 *
	 * @param array $fields Raw keys.
	 * @return string[]
	 */
	public static function sanitize_fields( $fields ) {
		$fields = array_map( 'sanitize_key', array_map( 'strval', (array) $fields ) );

		return array_values( array_intersect( array_keys( self::definitions() ), $fields ) );
	}

	/**
	 * Keep taxonomies that can be indexed.
	 *
	 * @param array $taxonomies Raw slugs.
	 * @return string[]
	 */
	public static function sanitize_taxonomies( $taxonomies ) {
		$allowed = array_keys( self::get_available_taxonomies() );
		$clean   = array();

		foreach ( (array) $taxonomies as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( in_array( $slug, $allowed, true ) ) {
				$clean[] = $slug;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Clean a list of meta keys: trimmed, no tags or spaces, unique, capped.
	 *
	 * @param array $keys Raw keys.
	 * @return string[]
	 */
	public static function sanitize_meta_keys( $keys ) {
		$clean = array();

		foreach ( (array) $keys as $key ) {
			$key = trim( wp_strip_all_tags( (string) $key ), " \n\r\t\v\0" );
			if ( '' === $key || preg_match( '/\s/', $key ) || strlen( $key ) > 191 ) {
				continue;
			}
			$clean[ $key ] = true;
		}

		/**
		 * Filters how many custom field keys can be indexed.
		 *
		 * @since 2.2.0
		 * @param int $max Default 20.
		 */
		$max = max( 1, (int) apply_filters( 'nivo_search_max_index_meta_keys', self::MAX_META_KEYS ) );

		return array_slice( array_keys( $clean ), 0, $max );
	}

	/**
	 * Whether a slug is a registered taxonomy attached to products.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	private static function is_product_taxonomy( $taxonomy ) {
		return '' !== $taxonomy && taxonomy_exists( $taxonomy ) && is_object_in_taxonomy( 'product', $taxonomy );
	}
}
