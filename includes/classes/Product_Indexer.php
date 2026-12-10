<?php
/**
 * Product Index Manager
 *
 * Builds and maintains the wp_nivo_search_index table used by the index-first
 * search and Fuzzy_Search. Each published product is tokenised into individual
 * word tokens, stored with a field label and a weight. Which product data is
 * indexed is set on the Index settings tab (see Index_Fields). The index is kept
 * up to date automatically via post, term and post meta hooks.
 *
 * @package NivoSearch
 * @since 2.0.2
 */

namespace NivoSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Product_Indexer Class
 *
 * Usage:
 *   // Create / update table (called from activation hook + Migrator):
 *   Product_Indexer::maybe_create_table();
 *
 *   // Get stats:
 *   $stats = Product_Indexer::get_stats(); // ['indexed', 'total', 'last_rebuilt']
 *
 *   // Trigger a full rebuild via WP-CLI or admin UI:
 *   $indexer = new Product_Indexer();
 *   $indexer->rebuild_all();
 *
 * @since 2.0.2
 */
class Product_Indexer {

	/**
	 * Unprefixed table name.
	 *
	 * @since 2.0.2
	 * @var string
	 */
	const TABLE_NAME = 'nivo_search_index';

	/**
	 * Index layout version. Bump when the stored tokens change shape so the
	 * index-first search path stays off until the index has been rebuilt.
	 * 3 = adds product codes (GTIN/UPC/EAN/ISBN) and attribute values.
	 * 4 = short description stored as 'excerpt' (was 'content'); optional ID, brand,
	 *     custom taxonomy and custom field rows (see Index_Fields).
	 *
	 * @since 2.0.8
	 * @var int
	 */
	const INDEX_VERSION = 4;

	/**
	 * Hook that re-indexes a list of products in the background.
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const REINDEX_HOOK = 'nivo_search_reindex_products';

	/**
	 * Products re-indexed in the same request when their terms or custom fields
	 * change; larger sets go to the background.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const INLINE_REINDEX_LIMIT = 50;

	/**
	 * Maximum tokens stored per custom field value.
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const MAX_META_TOKENS = 20;

	/**
	 * Products waiting to be re-indexed at the end of the request.
	 *
	 * @since 2.2.0
	 * @var array<int,true>
	 */
	private static $pending = array();

	/**
	 * Term names before an edit, so only a real rename triggers a re-index.
	 *
	 * @since 2.2.0
	 * @var array<int,string>
	 */
	private static $names_before_edit = array();

	/**
	 * Maximum unique description tokens stored per product (keeps the table small).
	 *
	 * @since 2.0.8
	 * @var int
	 */
	const MAX_CONTENT_TOKENS = 30;

	/**
	 * Return the full (prefixed) table name.
	 *
	 * @since 2.0.2
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create the index table if it does not already exist.
	 *
	 * Uses dbDelta() so it is safe to call on every activation / migration.
	 *
	 * Schema:
	 *   id           – auto-increment primary key
	 *   product_id   – references wp_posts.ID
	 *   token        – individual word/term in lowercase (max 200 chars)
	 *   field        – where the token came from (see Index_Fields)
	 *   weight       – relevance weight (title=3, sku=3, brand/category/attribute=2, others 1)
	 *
	 * @since 2.0.2
	 * @return void
	 */
	public static function maybe_create_table() {
		global $wpdb;

		$table           = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NOT NULL,
			token varchar(200) NOT NULL,
			field varchar(20) NOT NULL DEFAULT 'title',
			weight tinyint unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_token_product_field (token(100),product_id,field),
			KEY idx_token (token(50)),
			KEY idx_product_id (product_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		self::ensure_cover_index();
	}

	/**
	 * Add the covering index used by the index-first search (token prefix lookups
	 * answered from the index alone, with no table row reads).
	 *
	 * Added separately from CREATE TABLE and with errors suppressed: very old
	 * MySQL row formats reject a full-width varchar key, and the plugin must still
	 * work without it (just slower on very large catalogs).
	 *
	 * @since 2.0.8
	 * @return void
	 */
	public static function ensure_cover_index() {
		global $wpdb;

		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", 'idx_cover' ) );
		if ( $exists ) {
			return;
		}

		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "ALTER TABLE {$table} ADD KEY idx_cover (token, field, weight, product_id)" );
		$wpdb->suppress_errors( $previous );
	}

	/**
	 * Register WordPress hooks to keep the index current.
	 *
	 * Called from Nivo_Ajax_Search::init_components().
	 *
	 * @since 2.0.2
	 * @return void
	 */
	public function init() {
		add_action( 'save_post_product',                    array( $this, 'on_product_save' ),   10, 1 );
		add_action( 'deleted_post',                         array( $this, 'on_product_delete' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'on_product_save' ),   10, 1 );
		add_action( 'save_post_product_variation',          array( $this, 'on_variation_save' ), 10, 1 );

		// WooCommerce CSV importer — fires after each product is created or updated
		// during a bulk import. save_post_product does not fire reliably in that flow.
		add_action( 'woocommerce_product_import_inserted',  array( $this, 'on_import_product' ), 10, 2 );
		add_action( 'woocommerce_product_import_updated',   array( $this, 'on_import_product' ), 10, 2 );

		// Full import finished — also bump the search result cache.
		add_action( 'woocommerce_product_import_inserted', array( 'NivoSearch\Nivo_Ajax_Search', 'invalidate_search_cache' ), 20 );

		// Indexed terms and custom fields can change without a product save
		// (bulk edit, term rename, plugins saving meta after save_post_product).
		add_action( 'set_object_terms',  array( $this, 'on_object_terms_set' ), 10, 6 );
		add_action( 'edit_terms',        array( $this, 'on_term_editing' ),     10, 2 );
		add_action( 'edited_term',       array( $this, 'on_term_changed' ),     10, 3 );
		add_action( 'pre_delete_term',   array( $this, 'on_term_deleting' ),    10, 2 );
		add_action( 'added_post_meta',   array( $this, 'on_meta_changed' ),     10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_meta_changed' ),     10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta_changed' ),     10, 3 );
		add_action( self::REINDEX_HOOK,  array( $this, 'reindex_products' ),    10, 1 );
		add_action( 'shutdown',          array( $this, 'flush_pending' ) );
	}

	/**
	 * Re-index a product inserted or updated via the WooCommerce CSV importer.
	 *
	 * @since 2.0.2
	 * @param WC_Product $product    The imported product object.
	 * @param array      $data       Raw CSV data for the row (unused but part of hook signature).
	 * @return void
	 */
	public function on_import_product( $product, $data ) {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		if ( $product->get_status() === 'publish' ) {
			$this->index_product( $product->get_id() );
		} else {
			$this->deindex_product( $product->get_id() );
		}
	}

	/**
	 * Re-index (or de-index) a product when it is saved.
	 *
	 * @since 2.0.2
	 * @param int $post_id WordPress post ID.
	 * @return void
	 */
	public function on_product_save( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== 'product' ) {
			return;
		}

		if ( $post->post_status === 'publish' ) {
			$this->index_product( $post_id );
		} else {
			$this->deindex_product( $post_id );
		}
	}

	/**
	 * Re-index the parent product when one of its variations (and so its SKU) changes.
	 *
	 * @since 2.0.8
	 * @param int $variation_id Variation post ID.
	 * @return void
	 */
	public function on_variation_save( $variation_id ) {
		$parent_id = (int) wp_get_post_parent_id( $variation_id );
		if ( $parent_id > 0 ) {
			$this->on_product_save( $parent_id );
		}
	}

	/**
	 * Remove a product from the index when it is deleted.
	 *
	 * @since 2.0.2
	 * @param int $post_id WordPress post ID.
	 * @return void
	 */
	public function on_product_delete( $post_id ) {
		// get_post() still works before deletion for the post_type check.
		$post = get_post( $post_id );
		if ( $post && $post->post_type !== 'product' ) {
			return;
		}
		$this->deindex_product( $post_id );
	}

	/**
	 * Index a single product.
	 *
	 * Removes any existing rows for the product first, then inserts fresh tokens.
	 * Tokens are deduplicated per field before insertion.
	 *
	 * @since 2.0.2
	 * @param int $product_id WooCommerce product ID.
	 * @return void
	 */
	public function index_product( $product_id ) {
		global $wpdb;

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		// Remove stale rows first.
		$this->deindex_product( $product_id );

		// The product is (re)indexed now: no need to do it again at the end of the request.
		unset( self::$pending[ (int) $product_id ] );

		$rows = array();

		// Title tokens (weight 3).
		if ( Index_Fields::is_enabled( 'title' ) ) {
			foreach ( $this->tokenize( $product->get_name() ) as $token ) {
				$rows[] = array( 'token' => $token, 'field' => 'title', 'weight' => 3 );
			}
		}

		$index_sku   = Index_Fields::is_enabled( 'sku' );
		$index_codes = Index_Fields::is_enabled( 'codes' );

		// SKU tokens (weight 3) — also store the full SKU as a single token.
		if ( $index_sku ) {
			$rows = array_merge( $rows, $this->sku_rows( $product->get_sku() ) );
		}

		// GTIN / UPC / EAN / ISBN on the product itself.
		if ( $index_codes ) {
			$rows = array_merge( $rows, $this->code_rows( $product_id ) );
		}

		// Attribute values (size, colour, material...).
		if ( Index_Fields::is_enabled( 'attributes' ) ) {
			$rows = array_merge( $rows, $this->attribute_rows( $product ) );
		}

		// Variation SKUs and codes (weight 3) — a variation match returns the parent product.
		if ( ( $index_sku || $index_codes ) && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				if ( $index_codes ) {
					$rows = array_merge( $rows, $this->code_rows( $child_id ) );
				}
				if ( $index_sku ) {
					$rows = array_merge( $rows, $this->sku_rows( get_post_meta( $child_id, '_sku', true ) ) );
				}
			}
		}

		// Description (weight 1) and short description (weight 1) — first words only,
		// capped so the index stays small on large catalogs.
		if ( apply_filters( 'nivo_search_index_content', true ) ) {
			if ( Index_Fields::is_enabled( 'content' ) ) {
				$rows = array_merge( $rows, $this->content_rows( mb_substr( $product->get_description(), 0, 1500 ), 'content' ) );
			}
			if ( Index_Fields::is_enabled( 'excerpt' ) ) {
				$rows = array_merge( $rows, $this->content_rows( $product->get_short_description(), 'excerpt' ) );
			}
		}

		// Category tokens (weight 2).
		if ( Index_Fields::is_enabled( 'category' ) ) {
			$rows = array_merge( $rows, $this->term_rows( $product_id, 'product_cat', 'category', 2 ) );
		}

		// Tag tokens (weight 1).
		if ( Index_Fields::is_enabled( 'tag' ) ) {
			$rows = array_merge( $rows, $this->term_rows( $product_id, 'product_tag', 'tag', 1 ) );
		}

		// Product ID (weight 3) — matched only when the whole search is the ID (see Index_Query).
		if ( Index_Fields::is_enabled( 'id' ) ) {
			$rows[] = array( 'token' => (string) (int) $product_id, 'field' => 'id', 'weight' => 3 );
		}

		// Brand names (weight 2).
		if ( Index_Fields::is_enabled( 'brand' ) ) {
			$rows = array_merge( $rows, $this->term_rows( $product_id, Index_Fields::get_brand_taxonomy(), 'brand', 2 ) );
		}

		// Custom product taxonomies (weight 1), one label per taxonomy so presets can pick.
		foreach ( Index_Fields::get_taxonomies() as $taxonomy ) {
			$rows = array_merge( $rows, $this->term_rows( $product_id, $taxonomy, Index_Fields::taxonomy_label( $taxonomy ), 1 ) );
		}

		// Custom fields (weight 1), one label per meta key so presets can pick.
		foreach ( Index_Fields::get_meta_keys() as $meta_key ) {
			$rows = array_merge( $rows, $this->meta_rows( $product_id, $meta_key ) );
		}

		/**
		 * Filter the token rows before they are inserted into the index.
		 *
		 * @since 2.0.2
		 * @param array      $rows       Array of ['token'=>string, 'field'=>string, 'weight'=>int].
		 * @param int        $product_id Product ID.
		 * @param WC_Product $product    Product object.
		 */
		$rows = apply_filters( 'nivo_search_index_tokens', $rows, $product_id, $product );

		// Deduplicate: keep the highest weight row for each token+field pair.
		$seen = array();
		foreach ( $rows as $row ) {
			$key = $row['token'] . '|' . $row['field'];
			if ( ! isset( $seen[ $key ] ) || $row['weight'] > $seen[ $key ]['weight'] ) {
				$seen[ $key ] = $row;
			}
		}

		$table = self::get_table_name();

		// One multi-row INSERT per product (and per 500 rows) instead of one query per token.
		foreach ( array_chunk( array_values( $seen ), 500 ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $row ) {
				$placeholders[] = '(%d,%s,%s,%d)';
				$values[]       = (int) $product_id;
				$values[]       = mb_substr( $row['token'], 0, 190 );
				$values[]       = $row['field'];
				$values[]       = (int) $row['weight'];
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- table name is internal; values are prepared.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (product_id, token, field, weight) VALUES " . implode( ',', $placeholders ), $values ) );
		}
	}

	/**
	 * Remove all index rows for a product.
	 *
	 * @since 2.0.2
	 * @param int $product_id Product ID.
	 * @return void
	 */
	public function deindex_product( $product_id ) {
		global $wpdb;
		$wpdb->delete(
			self::get_table_name(),
			array( 'product_id' => (int) $product_id ),
			array( '%d' )
		);
	}

	/**
	 * Rebuild the entire index from scratch.
	 *
	 * Truncates the table and re-indexes all published products in batches.
	 * Stores the rebuild timestamp and count in options.
	 *
	 * @since 2.0.2
	 * @param int $batch_size Number of products per batch (default 100).
	 * @return int Number of products indexed.
	 */
	public function rebuild_all( $batch_size = 100 ) {
		global $wpdb;

		// Search must not use a half-built index: turn the index-first path off until this finishes.
		delete_option( 'nivo_search_index_version' );

		// Clear existing index.
		$wpdb->query( 'TRUNCATE TABLE ' . self::get_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Cheap on an empty table; makes sure the covering index exists before the
		// index-first search is switched on at the end of the rebuild.
		self::ensure_cover_index();

		$last_id = 0;
		$count   = 0;

		do {
			// Keyset pagination: an OFFSET scan would get slower with every batch.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
						$last_id,
						$batch_size
					)
				)
			);

			if ( empty( $ids ) ) {
				break;
			}

			// Prime post, meta and term caches for the whole batch in a few queries.
			_prime_post_caches( $ids, true, true );

			foreach ( $ids as $id ) {
				$this->index_product( $id );
				$count++;
			}

			$last_id = end( $ids );
		} while ( count( $ids ) === $batch_size );

		update_option( 'nivo_search_index_last_rebuilt', time() );
		update_option( 'nivo_search_index_count', $count );
		update_option( 'nivo_search_index_has_content', apply_filters( 'nivo_search_index_content', true ) ? 1 : 0 );
		Index_Fields::mark_built();
		update_option( 'nivo_search_index_version', self::INDEX_VERSION );

		return $count;
	}

	/**
	 * Return index statistics for the admin UI.
	 *
	 * @since 2.0.2
	 * @return array {
	 *   @type int $indexed      Number of distinct products in the index.
	 *   @type int $total        Total published products.
	 *   @type int $last_rebuilt Unix timestamp of the last full rebuild (0 = never).
	 * }
	 */
	public static function get_stats() {
		global $wpdb;

		$table = self::get_table_name();

		// Guard: table may not exist yet on a fresh install before activation.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
		if ( ! $exists ) {
			return array( 'indexed' => 0, 'total' => 0, 'last_rebuilt' => 0 );
		}

		$indexed      = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT product_id) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total        = (int) wp_count_posts( 'product' )->publish;
		$last_rebuilt = (int) get_option( 'nivo_search_index_last_rebuilt', 0 );

		return compact( 'indexed', 'total', 'last_rebuilt' );
	}

	/**
	 * Index rows for a SKU: the whole SKU as one token plus its pieces.
	 *
	 * @since 2.2.0
	 * @param string $sku SKU.
	 * @return array[] Rows of token/field/weight.
	 */
	private function sku_rows( $sku ) {
		$sku = trim( (string) $sku, " \n\r\t\v\0" );
		if ( '' === $sku ) {
			return array();
		}

		$rows = array( array( 'token' => strtolower( $sku ), 'field' => 'sku', 'weight' => 3 ) );
		foreach ( $this->tokenize( $sku ) as $token ) {
			$rows[] = array( 'token' => $token, 'field' => 'sku', 'weight' => 3 );
		}

		return $rows;
	}

	/**
	 * Index rows for description text: unique words of 3+ characters, capped.
	 *
	 * @since 2.2.0
	 * @param string $text  HTML or plain text.
	 * @param string $field Index field label (content | excerpt).
	 * @return array[] Rows of token/field/weight.
	 */
	private function content_rows( $text, $field ) {
		$rows  = array();
		$count = 0;
		$limit = (int) apply_filters( 'nivo_search_index_content_token_limit', self::MAX_CONTENT_TOKENS, $field );

		foreach ( array_unique( $this->tokenize( wp_strip_all_tags( (string) $text ) ) ) as $token ) {
			if ( $count >= $limit ) {
				break;
			}
			if ( strlen( $token ) < 3 ) {
				continue;
			}
			$rows[] = array( 'token' => $token, 'field' => $field, 'weight' => 1 );
			++$count;
		}

		return $rows;
	}

	/**
	 * Index rows for the names of a product's terms in one taxonomy.
	 *
	 * @since 2.2.0
	 * @param int    $product_id Product ID.
	 * @param string $taxonomy   Taxonomy.
	 * @param string $field      Index field label.
	 * @param int    $weight     Weight.
	 * @return array[] Rows of token/field/weight.
	 */
	private function term_rows( $product_id, $taxonomy, $field, $weight ) {
		if ( '' === (string) $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}

		$names = wp_get_post_terms( $product_id, $taxonomy, array( 'fields' => 'names' ) );
		if ( is_wp_error( $names ) ) {
			return array();
		}

		$rows = array();
		foreach ( (array) $names as $name ) {
			foreach ( $this->tokenize( (string) $name ) as $token ) {
				$rows[] = array( 'token' => $token, 'field' => $field, 'weight' => $weight );
			}
		}

		return $rows;
	}

	/**
	 * Index rows for one custom field.
	 *
	 * Scalar values and arrays of scalars are indexed; objects are skipped. Short
	 * values are also stored whole, so codes like "AB-1234" match as typed.
	 *
	 * @since 2.2.0
	 * @param int    $product_id Product ID.
	 * @param string $meta_key   Meta key.
	 * @return array[] Rows of token/field/weight.
	 */
	private function meta_rows( $product_id, $meta_key ) {
		$field  = Index_Fields::meta_label( $meta_key );
		$values = array();

		foreach ( (array) get_post_meta( $product_id, $meta_key, false ) as $value ) {
			if ( is_array( $value ) ) {
				array_walk_recursive(
					$value,
					static function ( $item ) use ( &$values ) {
						if ( is_scalar( $item ) ) {
							$values[] = (string) $item;
						}
					}
				);
			} elseif ( is_scalar( $value ) ) {
				$values[] = (string) $value;
			}
		}

		$rows  = array();
		$limit = (int) apply_filters( 'nivo_search_index_meta_token_limit', self::MAX_META_TOKENS, $meta_key );

		foreach ( $values as $value ) {
			$value = trim( wp_strip_all_tags( $value ), " \n\r\t\v\0" );
			if ( '' === $value ) {
				continue;
			}

			if ( mb_strlen( $value ) <= 64 && preg_match( '/[^\p{L}\p{N}\s]/u', $value ) ) {
				$rows[] = array( 'token' => mb_strtolower( $value ), 'field' => $field, 'weight' => 1 );
			}

			$count = 0;
			foreach ( array_unique( $this->tokenize( $value ) ) as $token ) {
				if ( $count >= $limit ) {
					break;
				}
				$rows[] = array( 'token' => $token, 'field' => $field, 'weight' => 1 );
				++$count;
			}
		}

		return $rows;
	}

	/**
	 * A product's terms changed: re-index it when the taxonomy is indexed.
	 *
	 * @since 2.2.0
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms.
	 * @param array  $tt_ids     New term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Append mode.
	 * @param array  $old_tt_ids Previous term taxonomy IDs.
	 * @return void
	 */
	public function on_object_terms_set( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( ! self::is_indexed_taxonomy( $taxonomy ) ) {
			return;
		}

		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );
		sort( $new );
		sort( $old );

		if ( $new !== $old && 'product' === get_post_type( $object_id ) ) {
			self::queue_reindex( array( (int) $object_id ) );
		}
	}

	/**
	 * Remember a term's name before it is edited.
	 *
	 * @since 2.2.0
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function on_term_editing( $term_id, $taxonomy ) {
		if ( ! self::is_indexed_taxonomy( $taxonomy ) ) {
			return;
		}

		$term = get_term( (int) $term_id, $taxonomy );
		if ( $term instanceof \WP_Term ) {
			self::$names_before_edit[ (int) $term_id ] = $term->name;
		}
	}

	/**
	 * A term was renamed: re-index the products that use it.
	 *
	 * Edits that keep the name (description, slug, parent) change nothing in the index.
	 *
	 * @since 2.2.0
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function on_term_changed( $term_id, $tt_id, $taxonomy ) {
		if ( ! self::is_indexed_taxonomy( $taxonomy ) ) {
			return;
		}

		$term_id = (int) $term_id;
		if ( isset( self::$names_before_edit[ $term_id ] ) ) {
			$term   = get_term( $term_id, $taxonomy );
			$before = self::$names_before_edit[ $term_id ];
			unset( self::$names_before_edit[ $term_id ] );

			if ( $term instanceof \WP_Term && $term->name === $before ) {
				return;
			}
		}

		self::reindex_term_products( $term_id, $taxonomy );
	}

	/**
	 * Queue a re-index of every product that has a term.
	 *
	 * @since 2.2.0
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	private static function reindex_term_products( $term_id, $taxonomy ) {
		$ids = get_objects_in_term( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $ids ) ) {
			self::queue_reindex( array_map( 'intval', (array) $ids ) );
		}
	}

	/**
	 * A term is about to be deleted: re-index its products once it is gone.
	 *
	 * The products have to be read before the term is removed.
	 *
	 * @since 2.2.0
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function on_term_deleting( $term_id, $taxonomy ) {
		if ( self::is_indexed_taxonomy( $taxonomy ) ) {
			self::reindex_term_products( (int) $term_id, $taxonomy );
		}
	}

	/**
	 * An indexed custom field changed on a product: re-index it at the end of the request.
	 *
	 * @since 2.2.0
	 * @param int|int[] $meta_id   Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	public function on_meta_changed( $meta_id, $object_id, $meta_key ) {
		$keys = Index_Fields::get_meta_keys();
		if ( empty( $keys ) || ! in_array( (string) $meta_key, $keys, true ) ) {
			return;
		}

		if ( 'product' === get_post_type( $object_id ) ) {
			self::queue_reindex( array( (int) $object_id ) );
		}
	}

	/**
	 * Re-index products: in this request for a few, in the background for many.
	 *
	 * @since 2.2.0
	 * @param int[] $ids Product IDs.
	 * @return void
	 */
	public static function queue_reindex( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		if ( count( $ids ) + count( self::$pending ) <= self::INLINE_REINDEX_LIMIT ) {
			foreach ( $ids as $id ) {
				self::$pending[ $id ] = true;
			}
			return;
		}

		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			if ( function_exists( 'as_enqueue_async_action' ) && apply_filters( 'nivo_search_use_action_scheduler', true ) ) {
				as_enqueue_async_action( self::REINDEX_HOOK, array( $chunk ), 'nivo-search' );
			} else {
				wp_schedule_single_event( time() + 5, self::REINDEX_HOOK, array( $chunk ) );
			}
		}
	}

	/**
	 * Re-index the products queued during this request.
	 *
	 * @since 2.2.0
	 * @return void
	 */
	public function flush_pending() {
		if ( empty( self::$pending ) ) {
			return;
		}

		$ids           = array_keys( self::$pending );
		self::$pending = array();

		$this->reindex_products( $ids );
	}

	/**
	 * Re-index (or remove) a list of products, then refresh the search cache.
	 *
	 * @since 2.2.0
	 * @param int[] $ids Product IDs.
	 * @return void
	 */
	public function reindex_products( $ids ) {
		// Safe while a full rebuild runs: index_product() replaces a product's rows.
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$this->on_product_save( $id );
		}

		Nivo_Ajax_Search::invalidate_search_cache();
	}

	/**
	 * Whether terms of a taxonomy are written to the index.
	 *
	 * @since 2.2.0
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	private static function is_indexed_taxonomy( $taxonomy ) {
		$taxonomy = (string) $taxonomy;

		if ( 'product_cat' === $taxonomy ) {
			return Index_Fields::is_enabled( 'category' );
		}
		if ( 'product_tag' === $taxonomy ) {
			return Index_Fields::is_enabled( 'tag' );
		}
		if ( 0 === strpos( $taxonomy, 'pa_' ) ) {
			return Index_Fields::is_enabled( 'attributes' );
		}
		if ( Index_Fields::is_enabled( 'brand' ) && Index_Fields::get_brand_taxonomy() === $taxonomy ) {
			return true;
		}

		return in_array( $taxonomy, Index_Fields::get_taxonomies(), true );
	}

	/**
	 * Post meta keys that hold product codes besides the SKU.
	 *
	 * `_global_unique_id` is WooCommerce's own GTIN/UPC/EAN/ISBN field; the others are
	 * used by popular GTIN plugins and imports.
	 *
	 * @since 2.0.8
	 * @return string[]
	 */
	public static function code_meta_keys() {
		return (array) apply_filters(
			'nivo_search_code_meta_keys',
			array( '_global_unique_id', '_gtin', '_upc', '_ean', '_isbn', '_barcode' )
		);
	}

	/**
	 * Index rows for the product codes stored on one post (product or variation).
	 *
	 * Codes are indexed under the 'sku' field, so the "Search in SKU" option also
	 * finds them. The whole code is one token (leading zeros kept), and its pieces
	 * are indexed too when it contains separators.
	 *
	 * @since 2.0.8
	 * @param int $post_id Product or variation ID.
	 * @return array[] Rows of token/field/weight.
	 */
	private function code_rows( $post_id ) {
		$rows = array();

		foreach ( self::code_meta_keys() as $key ) {
			$value = trim( (string) get_post_meta( $post_id, $key, true ) );
			if ( '' === $value ) {
				continue;
			}

			$rows[] = array( 'token' => strtolower( $value ), 'field' => 'sku', 'weight' => 3 );

			foreach ( $this->tokenize( $value ) as $token ) {
				$rows[] = array( 'token' => $token, 'field' => 'sku', 'weight' => 3 );
			}
		}

		return $rows;
	}

	/**
	 * Index rows for a product's attribute values (taxonomy terms and custom values).
	 *
	 * @since 2.0.8
	 * @param \WC_Product $product Product.
	 * @return array[] Rows of token/field/weight.
	 */
	private function attribute_rows( $product ) {
		$rows = array();

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute ) {
				continue;
			}

			$values = array();
			if ( $attribute->is_taxonomy() ) {
				$names = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) );
				if ( is_array( $names ) ) {
					$values = $names;
				}
			} else {
				$values = $attribute->get_options();
			}

			foreach ( (array) $values as $value ) {
				foreach ( $this->tokenize( (string) $value ) as $token ) {
					$rows[] = array( 'token' => $token, 'field' => 'attribute', 'weight' => 2 );
				}
			}
		}

		return $rows;
	}

	/**
	 * Tokenise a string into lowercase word tokens.
	 *
	 * Strips punctuation, splits on whitespace, removes tokens shorter than
	 * 2 characters, and removes common English stopwords.
	 *
	 * @since 2.0.2
	 * @param string $text Input text.
	 * @return string[] Array of tokens.
	 */
	public static function tokenize( $text ) {
		if ( empty( $text ) ) {
			return array();
		}

		// Normalize diacritics (café → cafe) then lowercase.
		$text = Search_Algorithm::normalize_diacritics( $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text );

		$tokens = preg_split( '/\s+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		$stopwords = array( 'a', 'an', 'the', 'and', 'or', 'but', 'in', 'on', 'at',
			'to', 'for', 'of', 'with', 'by', 'is', 'it', 'as', 'be', 'are' );

		return array_values(
			array_filter(
				$tokens,
				static function ( $token ) use ( $stopwords ) {
					return strlen( $token ) >= 2 && ! in_array( $token, $stopwords, true );
				}
			)
		);
	}
}
