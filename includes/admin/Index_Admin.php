<?php
/**
 * Admin tab: Index (which product data goes into the search index).
 *
 * Saving a change rebuilds the index: immediately for small catalogs, in the
 * background for large ones. Until it finishes, search uses the standard path
 * for the fields the index does not hold yet (see Index_Query::can_handle()).
 *
 * @package NivoSearch
 * @since   2.2.0
 */

namespace NivoSearch;

defined( 'ABSPATH' ) || exit;

class Index_Admin {

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'nivo_render_index_tab', array( $this, 'render_tab' ) );
		add_action( 'admin_init', array( $this, 'handle_post' ) );
	}

	/**
	 * Tab URL.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	private function tab_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'nivo-search', 'tab' => 'index' ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Save the form, then rebuild the index when what it should hold changed.
	 *
	 * @return void
	 */
	public function handle_post() {
		if ( ! isset( $_POST['nivo_index_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'nivo_index_settings', '_nivo_index_nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is validated by Index_Fields::save().
		$raw = isset( $_POST['nivo_index'] ) && is_array( $_POST['nivo_index'] ) ? wp_unslash( $_POST['nivo_index'] ) : array();

		Index_Fields::save(
			array(
				'fields'     => isset( $raw['fields'] ) ? (array) $raw['fields'] : array(),
				'taxonomies' => isset( $raw['taxonomies'] ) ? (array) $raw['taxonomies'] : array(),
				'meta_keys'  => isset( $raw['meta_keys'] ) ? sanitize_textarea_field( (string) $raw['meta_keys'] ) : '',
			)
		);

		$rebuild = 'none';
		if ( Index_Fields::needs_rebuild() ) {
			$rebuild = self::rebuild();
		}

		Nivo_Ajax_Search::invalidate_search_cache();

		wp_safe_redirect( $this->tab_url( array( 'saved' => 1, 'rebuild' => $rebuild ) ) );
		exit;
	}

	/**
	 * Rebuild the index like the "Rebuild Index" button: inline for small catalogs,
	 * in the background for large ones.
	 *
	 * @return string 'inline' or 'queued'.
	 */
	private static function rebuild() {
		if ( (int) wp_count_posts( 'product' )->publish > (int) apply_filters( 'nivo_search_sync_rebuild_limit', Index_Rebuilder::SYNC_LIMIT ) ) {
			Index_Rebuilder::start();
			return 'queued';
		}

		( new Product_Indexer() )->rebuild_all();
		return 'inline';
	}

	/**
	 * Render the tab.
	 *
	 * @return void
	 */
	public function render_tab() {
		$definitions = Index_Fields::definitions();
		$enabled     = Index_Fields::get_fields();
		$lists       = Index_Fields::get_stored_lists();
		$brand       = Index_Fields::get_brand_taxonomy();
		$available   = Index_Fields::get_available_taxonomies();
		$state       = Index_Rebuilder::get_state();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$saved   = isset( $_GET['saved'] );
		$rebuild = isset( $_GET['rebuild'] ) ? sanitize_key( wp_unslash( $_GET['rebuild'] ) ) : '';
		// phpcs:enable
		?>
		<form method="post" action="<?php echo esc_url( $this->tab_url() ); ?>" class="nivo-index-settings">
			<?php wp_nonce_field( 'nivo_index_settings', '_nivo_index_nonce' ); ?>
			<input type="hidden" name="nivo_index_action" value="save_index">

			<div class="nivo-card nivo-accuracy-card">
				<div class="nivo-settings-card__header">
					<span class="nivo-settings-card__icon">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
					</span>
					<div>
						<h2 class="nivo-settings-card__title"><?php esc_html_e( 'Indexed Content', 'nivo-ajax-search-for-woocommerce' ); ?></h2>
						<p class="nivo-settings-card__sub"><?php esc_html_e( 'Choose which product data goes into the search index. Only indexed data can be picked in a Search Preset\'s Scope. Saving a change rebuilds the index.', 'nivo-ajax-search-for-woocommerce' ); ?></p>
					</div>
				</div>

				<?php $this->render_status( $saved, $rebuild, $state ); ?>

				<?php foreach ( $definitions as $key => $definition ) : ?>
					<?php
					$is_on    = in_array( $key, $enabled, true );
					$disabled = 'brand' === $key && '' === $brand;
					$help     = $definition['help'];

					if ( 'brand' === $key ) {
						$help = '' === $brand
							? __( 'No brand taxonomy found on this site (WooCommerce Brands or a brands plugin).', 'nivo-ajax-search-for-woocommerce' )
							/* translators: %s: taxonomy slug */
							: sprintf( __( 'Names of the product\'s brands (taxonomy: %s).', 'nivo-ajax-search-for-woocommerce' ), $brand );
					}

					$reveal_id = in_array( $key, array( 'taxonomies', 'custom_fields' ), true ) ? 'nivo-index-sub-' . $key : '';
					?>
					<div class="nivo-setting-row">
						<div class="nivo-setting-row__info">
							<strong class="nivo-setting-row__title"><?php echo esc_html( $definition['label'] ); ?></strong>
							<p class="nivo-setting-row__desc"><?php echo esc_html( $help ); ?></p>
						</div>
						<div class="nivo-setting-row__control">
							<label class="nivo-gs-toggle">
								<input type="checkbox" name="nivo_index[fields][]" value="<?php echo esc_attr( $key ); ?>"
									<?php checked( $is_on && ! $disabled ); ?> <?php disabled( $disabled ); ?>
									<?php echo '' !== $reveal_id ? 'data-nivo-reveal="' . esc_attr( $reveal_id ) . '"' : ''; ?>>
								<span class="nivo-gs-toggle__slider"></span>
							</label>
						</div>
					</div>

					<?php if ( 'taxonomies' === $key ) : ?>
						<div class="nivo-setting-row nivo-setting-row--sub" id="<?php echo esc_attr( $reveal_id ); ?>">
							<div class="nivo-setting-row__info">
								<?php if ( empty( $available ) ) : ?>
									<p class="nivo-setting-row__desc"><?php esc_html_e( 'No other product taxonomies are registered on this site.', 'nivo-ajax-search-for-woocommerce' ); ?></p>
								<?php else : ?>
									<p class="nivo-setting-row__desc"><?php esc_html_e( 'Taxonomies to index:', 'nivo-ajax-search-for-woocommerce' ); ?></p>
									<?php foreach ( $available as $slug => $label ) : ?>
										<label style="display:block;margin:4px 0;">
											<input type="checkbox" name="nivo_index[taxonomies][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $lists['taxonomies'], true ) ); ?>>
											<?php echo esc_html( $label ); ?> <code><?php echo esc_html( $slug ); ?></code>
										</label>
									<?php endforeach; ?>
								<?php endif; ?>
							</div>
						</div>
					<?php elseif ( 'custom_fields' === $key ) : ?>
						<div class="nivo-setting-row nivo-setting-row--sub" id="<?php echo esc_attr( $reveal_id ); ?>">
							<div class="nivo-setting-row__info">
								<label for="nivo-index-meta-keys" class="nivo-setting-row__desc" style="display:block;"><?php esc_html_e( 'Custom field (meta) keys to index, one per line:', 'nivo-ajax-search-for-woocommerce' ); ?></label>
								<textarea id="nivo-index-meta-keys" name="nivo_index[meta_keys]" rows="5" class="large-text code" placeholder="_my_meta_key"><?php echo esc_textarea( implode( "\n", $lists['meta_keys'] ) ); ?></textarea>
								<p class="nivo-setting-row__desc">
									<?php
									/* translators: %d: maximum number of keys */
									echo esc_html( sprintf( __( 'Up to %d keys. Indexed values can be found by any shopper, so do not index private data such as cost prices or supplier codes.', 'nivo-ajax-search-for-woocommerce' ), (int) apply_filters( 'nivo_search_max_index_meta_keys', Index_Fields::MAX_META_KEYS ) ) );
									?>
								</p>
							</div>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<div class="nivo-settings-footer">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save and rebuild index', 'nivo-ajax-search-for-woocommerce' ); ?></button>
			</div>
		</form>
		<script>
		( function () {
			document.querySelectorAll( '.nivo-index-settings [data-nivo-reveal]' ).forEach( function ( toggle ) {
				var target = document.getElementById( toggle.getAttribute( 'data-nivo-reveal' ) );
				if ( ! target ) {
					return;
				}
				// .nivo-setting-row sets display:flex, which would override the hidden attribute.
				var sync = function () {
					target.style.display = toggle.checked ? '' : 'none';
				};
				toggle.addEventListener( 'change', sync );
				sync();
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Notices: saved, rebuild started / done, or settings not in the index yet.
	 *
	 * @param bool   $saved   Form was just saved.
	 * @param string $rebuild inline | queued | none.
	 * @param array  $state   Rebuild job state.
	 * @return void
	 */
	private function render_status( $saved, $rebuild, $state ) {
		if ( $saved ) {
			if ( 'inline' === $rebuild ) {
				$message = __( 'Settings saved and the index rebuilt.', 'nivo-ajax-search-for-woocommerce' );
			} elseif ( 'queued' === $rebuild ) {
				$message = __( 'Settings saved. The index is rebuilding in the background; search keeps working meanwhile.', 'nivo-ajax-search-for-woocommerce' );
			} else {
				$message = __( 'Settings saved. The index already holds this data, so no rebuild was needed.', 'nivo-ajax-search-for-woocommerce' );
			}
			echo '<div class="notice notice-success inline"><p>' . esc_html( $message ) . '</p></div>';
		}

		if ( 'running' === $state['status'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: products indexed, 2: total products */
					__( 'Rebuilding the index in the background (%1$d of %2$d products).', 'nivo-ajax-search-for-woocommerce' ),
					(int) $state['processed'],
					(int) $state['total']
				)
			) . '</p></div>';
		} elseif ( Index_Fields::needs_rebuild() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The index does not hold all of these settings yet. Save to rebuild it.', 'nivo-ajax-search-for-woocommerce' ) . '</p></div>';
		}
	}
}
