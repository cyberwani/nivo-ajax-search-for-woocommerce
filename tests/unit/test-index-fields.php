<?php
/**
 * Indexed Content settings (Index tab): which data is indexed, the new ID / brand /
 * taxonomy / custom field indexers, preset Scope options and both search paths.
 */

class Test_Index_Fields extends WP_UnitTestCase {

	public static function wpSetUpBeforeClass() {
		NivoSearch\Product_Indexer::maybe_create_table();
	}

	/**
	 * Taxonomies this test registered (WooCommerce 9.6+ registers product_brand itself).
	 *
	 * @var string[]
	 */
	private $registered = array();

	public function set_up() {
		parent::set_up();

		$this->registered = array();
		foreach ( array( 'product_brand' => 'Brands', 'product_collection' => 'Collections' ) as $taxonomy => $name ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, 'product', array( 'show_ui' => true, 'labels' => array( 'name' => $name ) ) );
				$this->registered[] = $taxonomy;
			}
		}

		update_option( 'nivo_search_enable_fuzzy_search', 0 );
		update_option( 'nivo_search_enable_typo_tolerance', 0 );
		update_option( 'nivo_search_index_has_content', 1 );
		delete_option( NivoSearch\Index_Fields::OPTION_FIELDS );
		delete_option( NivoSearch\Index_Fields::OPTION_TAXONOMIES );
		delete_option( NivoSearch\Index_Fields::OPTION_META_KEYS );
		delete_option( NivoSearch\Index_Fields::OPTION_BUILT );
	}

	public function tear_down() {
		foreach ( $this->registered as $taxonomy ) {
			unregister_taxonomy( $taxonomy );
		}
		parent::tear_down();
	}

	/**
	 * Turn on every new index field, as the Index tab would.
	 */
	private function enable_all() {
		NivoSearch\Index_Fields::save(
			array(
				'fields'     => array_keys( NivoSearch\Index_Fields::definitions() ),
				'taxonomies' => array( 'product_collection' ),
				'meta_keys'  => "_kures_code\nmaterial_note",
			)
		);
	}

	/**
	 * Mark the index as built with the current settings and switch the index path on.
	 */
	private function mark_index_built() {
		NivoSearch\Index_Fields::mark_built();
		update_option( 'nivo_search_index_version', NivoSearch\Product_Indexer::INDEX_VERSION );
		update_option( 'nivo_search_index_count', 1 );
	}

	private function make_product( $title, $callback = null ) {
		$product = new WC_Product_Simple();
		$product->set_name( $title );
		$product->set_status( 'publish' );
		$product->set_regular_price( '10' );
		if ( $callback ) {
			$callback( $product );
		}
		$id = $product->save();

		( new NivoSearch\Product_Indexer() )->index_product( $id );

		return $id;
	}

	private function fields_for( $id ) {
		global $wpdb;
		$table = NivoSearch\Product_Indexer::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT field FROM {$table} WHERE product_id = %d", $id ) );
	}

	private function titles( $query, $fields ) {
		$algorithm = new NivoSearch\Search_Algorithm();
		$result    = $algorithm->search( $query, array( 'limit' => 20, 'search_fields' => $fields ) );

		return wp_list_pluck( $result['products'], 'post_title' );
	}

	private function make_brand_product() {
		$id   = $this->make_product( 'Plain Runner' );
		$term = wp_insert_term( 'Zorbrand', 'product_brand' );
		wp_set_object_terms( $id, array( (int) $term['term_id'] ), 'product_brand' );
		( new NivoSearch\Product_Indexer() )->index_product( $id );

		return $id;
	}

	// ------------------------------------------------------------------
	// Settings
	// ------------------------------------------------------------------

	public function test_defaults_match_what_was_indexed_before() {
		$this->assertSame(
			array( 'title', 'sku', 'codes', 'content', 'excerpt', 'category', 'tag', 'attributes' ),
			NivoSearch\Index_Fields::get_fields()
		);
		$this->assertFalse( NivoSearch\Index_Fields::needs_rebuild() );
	}

	public function test_save_drops_unknown_fields_taxonomies_and_bad_meta_keys() {
		NivoSearch\Index_Fields::save(
			array(
				'fields'     => array( 'title', 'brand', 'evil' ),
				'taxonomies' => array( 'product_collection', 'product_cat', 'nope' ),
				'meta_keys'  => "_ok_key\nhas space\n\n_ok_key",
			)
		);

		$this->assertSame( array( 'title', 'brand' ), NivoSearch\Index_Fields::get_fields() );
		$this->assertSame( array( 'product_collection' ), NivoSearch\Index_Fields::get_stored_lists()['taxonomies'] );
		$this->assertSame( array( '_ok_key' ), NivoSearch\Index_Fields::get_stored_lists()['meta_keys'] );
	}

	public function test_changing_settings_needs_a_rebuild() {
		$this->enable_all();

		$this->assertTrue( NivoSearch\Index_Fields::needs_rebuild() );

		NivoSearch\Index_Fields::mark_built();
		$this->assertFalse( NivoSearch\Index_Fields::needs_rebuild() );
	}

	public function test_brand_is_offered_only_when_a_brand_taxonomy_exists() {
		NivoSearch\Index_Fields::save( array( 'fields' => array( 'title', 'brand' ) ) );
		$this->assertTrue( NivoSearch\Index_Fields::is_scope_available( 'search_in_brand' ) );

		add_filter( 'nivo_search_brand_taxonomy', '__return_empty_string' );
		$this->assertFalse( NivoSearch\Index_Fields::is_scope_available( 'search_in_brand' ) );
		remove_filter( 'nivo_search_brand_taxonomy', '__return_empty_string' );
	}

	// ------------------------------------------------------------------
	// Indexer
	// ------------------------------------------------------------------

	public function test_disabled_fields_are_not_indexed() {
		NivoSearch\Index_Fields::save( array( 'fields' => array( 'title' ) ) );

		$id = $this->make_product(
			'Lone Title',
			static function ( $product ) {
				$product->set_sku( 'LT-100' );
				$product->set_description( 'Wonderful description words' );
			}
		);

		$this->assertSame( array( 'title' ), $this->fields_for( $id ) );
	}

	public function test_short_description_is_stored_apart_from_the_description() {
		$id = $this->make_product(
			'Split Text',
			static function ( $product ) {
				$product->set_description( 'Longdescword' );
				$product->set_short_description( 'Shortdescword' );
			}
		);

		$this->assertContains( 'content', $this->fields_for( $id ) );
		$this->assertContains( 'excerpt', $this->fields_for( $id ) );
	}

	public function test_new_fields_are_indexed_under_their_labels() {
		$this->enable_all();

		$id = $this->make_brand_product();
		update_post_meta( $id, '_kures_code', 'KC-778' );
		$collection = wp_insert_term( 'Winterline', 'product_collection' );
		wp_set_object_terms( $id, array( (int) $collection['term_id'] ), 'product_collection' );
		( new NivoSearch\Product_Indexer() )->index_product( $id );

		$fields = $this->fields_for( $id );
		$this->assertContains( 'id', $fields );
		$this->assertContains( 'brand', $fields );
		$this->assertContains( NivoSearch\Index_Fields::taxonomy_label( 'product_collection' ), $fields );
		$this->assertContains( NivoSearch\Index_Fields::meta_label( '_kures_code' ), $fields );
	}

	public function test_changing_an_indexed_custom_field_reindexes_the_product() {
		$this->enable_all();
		$this->mark_index_built();

		$id = $this->make_product( 'Meta Mug' );
		update_post_meta( $id, '_kures_code', 'Quorbix' );

		( new NivoSearch\Product_Indexer() )->flush_pending();

		$this->assertContains( 'Meta Mug', $this->titles( 'quorbix', array( 'meta:_kures_code' ) ) );
	}

	// ------------------------------------------------------------------
	// Search: index path and WP_Query path
	// ------------------------------------------------------------------

	public function test_index_path_needs_the_field_in_the_built_index() {
		$args = array(
			'post_types'    => array( 'product' ),
			'search_fields' => array( 'title', 'brand' ),
		);
		update_option( 'nivo_search_index_version', NivoSearch\Product_Indexer::INDEX_VERSION );
		update_option( 'nivo_search_index_count', 1 );

		NivoSearch\Index_Fields::save( array( 'fields' => array( 'title', 'brand' ) ) );
		$this->assertFalse( NivoSearch\Index_Query::can_handle( $args ), 'Not built with brand yet.' );

		NivoSearch\Index_Fields::mark_built();
		$this->assertTrue( NivoSearch\Index_Query::can_handle( $args ) );
	}

	public function test_brand_is_found_on_both_search_paths() {
		$this->enable_all();
		$this->make_brand_product();

		// WP_Query path (index not built).
		$this->assertContains( 'Plain Runner', $this->titles( 'zorbrand', array( 'title', 'brand' ) ) );

		// Index path.
		$this->mark_index_built();
		$this->assertContains( 'Plain Runner', $this->titles( 'zorbrand', array( 'title', 'brand' ) ) );
		$this->assertSame( array(), $this->titles( 'zorbrand', array( 'title' ) ) );
	}

	public function test_brand_and_title_words_combine() {
		$this->enable_all();
		$this->make_brand_product();
		$this->mark_index_built();

		$this->assertContains( 'Plain Runner', $this->titles( 'zorbrand runner', array( 'title', 'brand' ) ) );
		$this->assertSame( array(), $this->titles( 'zorbrand qqzzk', array( 'title', 'brand' ) ) );
	}

	public function test_product_id_matches_only_the_whole_search() {
		$this->enable_all();
		$id = $this->make_product( 'Numbered Thing' );
		$this->mark_index_built();

		$this->assertContains( 'Numbered Thing', $this->titles( (string) $id, array( 'id' ) ) );
		$this->assertContains( 'Numbered Thing', $this->titles( '#' . $id, array( 'id' ) ) );
		$this->assertSame( array(), $this->titles( substr( (string) $id, 0, -1 ), array( 'id' ) ) );
	}

	public function test_category_and_tag_scope() {
		$this->enable_all();
		$id  = $this->make_product( 'Quiet Kettle' );
		$cat = wp_insert_term( 'Brewgear', 'product_cat' );
		wp_set_object_terms( $id, array( (int) $cat['term_id'] ), 'product_cat' );
		( new NivoSearch\Product_Indexer() )->index_product( $id );
		$this->mark_index_built();

		$this->assertContains( 'Quiet Kettle', $this->titles( 'brewgear', array( 'title', 'category' ) ) );
		$this->assertSame( array(), $this->titles( 'brewgear', array( 'title', 'tag' ) ) );
	}

	// ------------------------------------------------------------------
	// Preset Scope
	// ------------------------------------------------------------------

	public function test_preset_scope_is_limited_to_indexed_data() {
		$this->enable_all();

		$fields = NivoSearch\Index_Fields::search_fields_for(
			array(
				'search_in_title'         => 1,
				'search_in_brand'         => 1,
				'search_in_taxonomies'    => 1,
				'search_taxonomies'       => array(),
				'search_in_custom_fields' => 1,
				'search_custom_fields'    => array( 'material_note', 'not_indexed' ),
			)
		);

		$this->assertSame( array( 'title', 'brand', 'tax:product_collection', 'meta:material_note' ), $fields );

		NivoSearch\Index_Fields::save( array( 'fields' => array( 'sku' ) ) );
		$this->assertSame( array(), NivoSearch\Index_Fields::search_fields_for( array( 'search_in_title' => 1, 'search_in_brand' => 1 ) ) );
	}

	public function test_hidden_scope_options_keep_their_saved_value() {
		$this->enable_all();
		$preset = $this->factory()->post->create( array( 'post_type' => 'nivo_search_preset', 'post_status' => 'publish' ) );
		update_post_meta( $preset, '_nivo_search_query', array( 'search_in_brand' => 1 ) );

		// Brand no longer indexed, so its toggle is not on the form.
		NivoSearch\Index_Fields::save( array( 'fields' => array( 'title' ) ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nivo_preset_nonce'] = wp_create_nonce( 'nivo_preset_meta' );
		$_POST['nivo_settings']     = array( 'search_in_title' => 1 );
		( new NivoSearch\Search_Preset_CPT() )->save_preset_meta( $preset, get_post( $preset ) );
		unset( $_POST['nivo_preset_nonce'], $_POST['nivo_settings'] );

		$query = get_post_meta( $preset, '_nivo_search_query', true );
		$this->assertSame( 1, $query['search_in_brand'] );
		$this->assertSame( 1, $query['search_in_title'] );
	}

	public function test_preset_custom_fields_are_picked_from_the_indexed_keys() {
		$this->enable_all();
		$preset = $this->factory()->post->create( array( 'post_type' => 'nivo_search_preset', 'post_status' => 'publish' ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['nivo_preset_nonce'] = wp_create_nonce( 'nivo_preset_meta' );
		$_POST['nivo_settings']     = array(
			'search_in_custom_fields' => 1,
			'search_custom_fields'    => array( 'material_note', '_not_indexed' ),
		);
		( new NivoSearch\Search_Preset_CPT() )->save_preset_meta( $preset, get_post( $preset ) );
		unset( $_POST['nivo_preset_nonce'], $_POST['nivo_settings'] );

		$query = get_post_meta( $preset, '_nivo_search_query', true );
		$this->assertSame( array( 'material_note' ), $query['search_custom_fields'] );
	}

	public function test_meta_keys_are_not_printed_in_the_page() {
		$public = NivoSearch\Helper::public_preset_settings(
			array(
				'limit'                => 10,
				'search_custom_fields' => array( '_secret_key' ),
				'search_taxonomies'    => array( 'product_collection' ),
			)
		);

		$this->assertSame( array( 'limit' => 10 ), $public );
	}
}
