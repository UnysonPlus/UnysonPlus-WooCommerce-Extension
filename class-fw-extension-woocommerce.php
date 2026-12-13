<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * WooCommerce integration extension.
 *
 * Makes the framework WooCommerce-aware and provides a theme-agnostic baseline
 * so any active theme renders WooCommerce reasonably:
 *
 *   - Inert unless WooCommerce is active (class_exists guard in _init()).
 *   - Generic theme-support fallback: if the ACTIVE theme hasn't declared
 *     WooCommerce support itself, this extension declares it (+ the product
 *     gallery features) and ships a small generic stylesheet. When a
 *     WooCommerce-aware theme is active (e.g. unysonplus-theme, which has its
 *     own compat layer), the extension steps aside and the theme leads.
 *
 * On top of that it ships the page-builder shop elements (shortcodes/), the
 * shop settings page (includes/class-fw-woocommerce-settings-page.php, wired to
 * the theme's unysonplus_woocommerce_* filters), the wishlist
 * (includes/wishlist.php) and the storefront behaviors below — catalog mode,
 * sticky add-to-cart, back-in-stock, compare, and variation swatches.
 */
class FW_Extension_Woocommerce extends FW_Extension {

	/**
	 * True when THIS extension declared WooCommerce theme support because the
	 * active theme did not. Gates the generic fallback stylesheet so we never
	 * double up on a theme that already integrates WooCommerce.
	 *
	 * @var bool
	 */
	private $declared_support = false;

	/**
	 * The closed-shop message to render in place of the Cart / Checkout content,
	 * set by _action_lock_cart_checkout() when the setting carries text.
	 *
	 * @var string
	 */
	private $closed_notice = '';

	/**
	 * @internal
	 */
	public function _init() {
		// AI Assistant abilities (only registered while that extension is active).
		require_once dirname( __FILE__ ) . '/includes/ai-abilities.php';

		// Hide WooCommerce shop elements from the page builder when the
		// WooCommerce plugin isn't active (the extension can be enabled before
		// WooCommerce is installed). Registered unconditionally so the filter
		// applies even on the early-return path below.
		add_filter( 'fw_ext_shortcodes_disable_shortcodes', array( $this, '_filter_disable_shortcodes' ) );

		// Dependency notice: this extension needs the WooCommerce PLUGIN. When the
		// extension is active but WooCommerce isn't, tell the admin to install /
		// activate it (the extension is otherwise inert). Registered before the
		// early return so it shows on exactly that misconfiguration.
		if ( is_admin() && ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, '_admin_notice_missing_woocommerce' ) );
			add_action( 'network_admin_notices', array( $this, '_admin_notice_missing_woocommerce' ) );
		}

		// Completely inert without WooCommerce — the theme / site is unaffected.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// The shop settings page, surfaced as its own Unyson+ menu entry instead of
		// living three clicks deep in the Extensions manager. Admin-only, and only
		// with WooCommerce active (we're past the guard above), so the menu entry
		// never leads to a page whose settings do nothing.
		if ( is_admin() ) {
			require_once dirname( __FILE__ ) . '/includes/class-fw-woocommerce-settings-page.php';
			new FW_Woocommerce_Settings_Page( $this );
		}

		// Shared mini-cart renderer + the "Mini Cart" header/footer element (registered
		// via the theme's unysonplus_hf_elements API). Loaded only when WooCommerce is
		// active, so the element simply doesn't exist otherwise.
		require_once dirname( __FILE__ ) . '/includes/mini-cart-render.php';
		require_once dirname( __FILE__ ) . '/includes/mini-cart-hf-element.php';

		// Shopper tools. Each file is self-contained (its own settings gate, its
		// own hooks) and does nothing until its setting is switched on, so they
		// are loaded unconditionally and stay cheap.
		require_once dirname( __FILE__ ) . '/includes/wishlist.php';
		require_once dirname( __FILE__ ) . '/includes/wishlist-hf-element.php';
		require_once dirname( __FILE__ ) . '/includes/compare.php';
		require_once dirname( __FILE__ ) . '/includes/back-in-stock.php';
		require_once dirname( __FILE__ ) . '/includes/swatches.php';
		require_once dirname( __FILE__ ) . '/includes/storefront.php';
		require_once dirname( __FILE__ ) . '/includes/widgets.php';

		$this->register_storefront_hooks();

		// The framework boots inside after_setup_theme (priority 10) and the
		// plugin loads before the theme, so this _init() runs BEFORE the theme's
		// own add_theme_support(). Defer the "did the theme declare support?"
		// check to a late after_setup_theme priority so the theme has had its say.
		add_action( 'after_setup_theme', array( $this, '_action_theme_support_fallback' ), 99 );

		if ( ! is_admin() ) {
			add_action( 'wp_enqueue_scripts', array( $this, '_action_enqueue_generic_styles' ), 20 );
		}
		// The [wc_products] Card Rows live preview is now provided by the SHARED
		// card-preview engine in the shortcodes extension (enqueued there on the
		// post-edit screens); no per-extension enqueue is needed here.

		// Live-refresh the Cart element's count / total via WooCommerce AJAX
		// fragments (works for any [wc_cart_link] currently in the DOM).
		add_filter( 'woocommerce_add_to_cart_fragments', array( $this, '_filter_cart_fragments' ) );

		// Mini-cart branding across the AJAX fragment refresh: the panel content is
		// re-rendered in a separate wc-ajax request where the shortcode's own scoped
		// relabel isn't present, so reapply the stored Subtotal/Checkout overrides
		// there (gated to those AJAX endpoints so it never leaks to cart/checkout).
		add_action( 'wc_ajax_add_to_cart', array( $this, '_action_minicart_ajax_relabel' ), 0 );
		add_action( 'wc_ajax_get_refreshed_fragments', array( $this, '_action_minicart_ajax_relabel' ), 0 );

		// Shop behavior settings (catalog mode, breadcrumb, badge style, AJAX cart,
		// product-gallery features).
		add_action( 'after_setup_theme', array( $this, '_action_apply_gallery_settings' ), 100 );
		add_action( 'wp', array( $this, '_action_apply_shop_behavior' ) );

		// Catalog Mode + "Disable Purchasing" — the hard lockdown. Registered here
		// (during after_setup_theme) rather than on `wp`, because WooCommerce's
		// add-to-cart form handler runs on wp_loaded, long before the query is set up.
		if ( upwc_wc_truthy( $this->get_setting( 'catalog_mode', 'no' ) )
			&& upwc_wc_truthy( $this->get_setting( 'catalog_lock_purchasing', 'no' ) ) ) {
			$this->register_catalog_lockdown();
		}
		add_filter( 'woocommerce_enable_ajax_add_to_cart', array( $this, '_filter_ajax_add_to_cart' ) );
		add_filter( 'woocommerce_sale_flash', array( $this, '_filter_sale_flash' ), 10, 3 );

		// AJAX: Products Load More + Quick View.
		add_action( 'wp_ajax_upwc_wc_products_load_more', array( $this, '_ajax_load_more' ) );
		add_action( 'wp_ajax_nopriv_upwc_wc_products_load_more', array( $this, '_ajax_load_more' ) );
		add_action( 'wp_ajax_upwc_wc_quick_view', array( $this, '_ajax_quick_view' ) );
		add_action( 'wp_ajax_nopriv_upwc_wc_quick_view', array( $this, '_ajax_quick_view' ) );
	}

	/**
	 * Place the shopper-tool controls on the single-product page and load their
	 * shared assets.
	 *
	 * The single-product hooks are registered unconditionally; each rendering
	 * function checks its own setting, so switching a feature on takes effect
	 * without anything here having to know the order they were added in.
	 */
	private function register_storefront_hooks() {
		// Beside the add-to-cart (priority 35 = just after it at 30).
		add_action( 'woocommerce_single_product_summary', 'upwc_wishlist_single_button', 35 );
		add_action( 'woocommerce_single_product_summary', 'upwc_compare_single_button', 36 );
		add_action( 'woocommerce_single_product_summary', 'upwc_size_guide_link', 37 );

		// In place of WooCommerce's dead "Out of stock" line.
		add_action( 'woocommerce_single_product_summary', 'upwc_bis_form', 31 );

		// The SHOP LOOP — WooCommerce's own archive template, which does not go
		// through our Card Rows renderer. Without this the controls would exist
		// only on the page-builder grids, and a plain shop page would have no way
		// to save or compare anything.
		add_action( 'woocommerce_after_shop_loop_item', array( $this, '_action_loop_tools' ), 15 );

		if ( ! is_admin() ) {
			// Keep WooCommerce's general scripts (and the jQuery they pull in) off
			// pages that show nothing from the shop. 9 = before WooCommerce queues
			// them, 11 = straight after.
			add_action( 'wp_enqueue_scripts', array( $this, '_action_note_shop_scripts' ), 9 );
			add_action( 'wp_enqueue_scripts', array( $this, '_action_trim_shop_scripts' ), 11 );
			add_action( 'wp_enqueue_scripts', array( $this, '_action_enqueue_storefront' ), 21 );
			add_filter( 'body_class', array( $this, '_filter_body_class' ) );
		}
	}

	/**
	 * Wishlist / compare / swatches on a WooCommerce loop card.
	 *
	 * Each piece returns an empty string when its feature is off, so a store with
	 * none of them on gets no wrapper at all rather than an empty div per product.
	 *
	 * @internal
	 */
	public function _action_loop_tools() {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$swatches = function_exists( 'upwc_swatches_card_html' ) ? upwc_swatches_card_html( $product ) : '';
		$wishlist = function_exists( 'upwc_wishlist_button_html' ) ? upwc_wishlist_button_html( $product->get_id() ) : '';
		$compare  = function_exists( 'upwc_compare_button_html' ) ? upwc_compare_button_html( $product->get_id() ) : '';

		if ( '' === $swatches && '' === $wishlist && '' === $compare ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput -- each piece escapes its own output.
		echo '<div class="upwc-loop-tools">' . $swatches . $wishlist . $compare . '</div>';
	}

	/**
	 * True when this request has anything the storefront script would drive.
	 *
	 * The assets are small, but a shop with every tool switched off should not
	 * pay for them at all — and a site that only sells from one page should not
	 * load them on the other forty.
	 *
	 * @return bool
	 */
	private function storefront_assets_needed() {
		if ( upwc_wishlist_enabled() || upwc_compare_enabled() || upwc_swatches_enabled() ) {
			return true;
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return upwc_sticky_atc_enabled() || upwc_size_guide_enabled() || upwc_bis_enabled();
		}

		return false;
	}

	/**
	 * WooCommerce's general front-end scripts, queued by it on every page.
	 *
	 * @var string[]
	 */
	private $shop_script_handles = array( 'woocommerce', 'wc-add-to-cart' );

	/** @var string[] Handles something else had already asked for before WooCommerce did. */
	private $shop_scripts_wanted = array();

	/**
	 * @internal
	 */
	public function _action_note_shop_scripts() {
		foreach ( $this->shop_script_handles as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				$this->shop_scripts_wanted[] = $handle;
			}
		}
	}

	/**
	 * Take WooCommerce's general scripts off pages that have nothing from the shop.
	 *
	 * WooCommerce queues `woocommerce` and `wc-add-to-cart` on every front-end page,
	 * and through them jQuery, jQuery Migrate, BlockUI and js-cookie, whether or not
	 * the page has a product on it. On a page without shop content they do nothing,
	 * and jQuery in the head delays the first paint.
	 *
	 * Only those two are removed, and only here, straight after WooCommerce queued
	 * them: anything that asks for one later (a product element, the sticky bar, a
	 * widget) gets it back, and the cart-fragments and order-attribution scripts are
	 * never touched. jQuery is not removed directly; it simply stops being printed
	 * once nothing on the page depends on it.
	 *
	 * @internal
	 */
	public function _action_trim_shop_scripts() {
		if ( ! upwc_wc_truthy( $this->get_setting( 'lean_scripts', 'yes' ) ) || $this->page_needs_shop_scripts() ) {
			return;
		}
		foreach ( $this->shop_script_handles as $handle ) {
			if ( ! in_array( $handle, $this->shop_scripts_wanted, true ) ) {
				wp_dequeue_script( $handle );
			}
		}
	}

	/**
	 * Does this request show something from the shop?
	 *
	 * @return bool
	 */
	private function page_needs_shop_scripts() {
		$needs = false;

		if ( ( function_exists( 'is_woocommerce' ) && is_woocommerce() )
			|| ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() )
			|| ( function_exists( 'is_store_notice_showing' ) && is_store_notice_showing() ) ) {
			$needs = true;
		} elseif ( ! is_singular() ) {
			// An archive, search or 404 page: its content is not one post we can read,
			// so leave WooCommerce as it is.
			$needs = true;
		} else {
			$post = get_queried_object();
			$text = ( $post instanceof WP_Post ) ? (string) $post->post_content : '';
			if ( $post instanceof WP_Post ) {
				// The page builder keeps its elements in this meta, not in the content.
				$json = get_post_meta( $post->ID, 'fw:opt:ext:pb:page-builder:json', true );
				if ( is_string( $json ) ) {
					$text .= ' ' . $json;
				}
			}
			$needs = '' !== $text && (bool) preg_match(
				'/\[(?:wc_|woocommerce_|products?\b|product_|add_to_cart|sale_products|best_selling_products|recent_products|featured_products|top_rated_products|related_products|shop_messages)|wp:woocommerce\/|"shortcode"\s*:\s*"wc_|\bclass="[^"]*\b(?:add_to_cart_button|woocommerce)\b/i',
				$text
			);
		}

		/**
		 * Whether WooCommerce's general scripts stay on this page.
		 *
		 * @param bool $needs
		 */
		return (bool) apply_filters( 'upwc_page_needs_shop_scripts', $needs );
	}

	/**
	 * @internal
	 */
	public function _action_enqueue_storefront() {
		if ( ! $this->storefront_assets_needed() ) {
			return;
		}

		$version = $this->manifest->get_version();

		wp_enqueue_style(
			'upwc-wc-storefront',
			fw_min_uri( $this->get_declared_URI( '/static/css/storefront.css' ) ),
			array(),
			$version
		);

		wp_enqueue_script(
			'upwc-wc-storefront',
			$this->get_declared_URI( '/static/js/storefront.js' ),
			array(),
			$version,
			true
		);

		wp_localize_script(
			'upwc-wc-storefront',
			'upwcStorefront',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'upwc_wc_storefront' ),
				'i18n'    => array(
					'wishlistAdd'    => __( 'Save to wishlist', 'fw' ),
					'wishlistRemove' => __( 'Remove from wishlist', 'fw' ),
					'compare'        => __( 'Compare', 'fw' ),
					'compareAdded'   => __( 'Added', 'fw' ),
					'remove'         => __( 'Remove', 'fw' ),
					'sending'        => __( 'Sending…', 'fw' ),
					'error'          => __( 'Something went wrong. Please try again.', 'fw' ),
				),
			)
		);

		// The sticky bar's simple-product button is a real WooCommerce AJAX
		// add-to-cart, so it needs Woo's own script wherever it appears.
		if ( upwc_sticky_atc_enabled() && wp_script_is( 'wc-add-to-cart', 'registered' ) ) {
			wp_enqueue_script( 'wc-add-to-cart' );
		}
	}

	/**
	 * Swatch shape is a store-wide choice, so it rides on the body rather than
	 * being written into every swatch's markup.
	 *
	 * @param string[] $classes
	 * @return string[]
	 * @internal
	 */
	public function _filter_body_class( $classes ) {
		if ( upwc_swatches_enabled() ) {
			$shape     = (string) $this->get_setting( 'swatches_shape', 'circle' );
			$classes[] = 'upwc-swatch-' . ( 'square' === $shape ? 'square' : 'circle' );
		}

		return $classes;
	}

	/**
	 * Admin notice shown when this extension is active but the WooCommerce plugin
	 * is missing — with a one-click Install or Activate action depending on whether
	 * WooCommerce is already installed. Uses self_admin_url() so it works in both
	 * single-site and network admin.
	 *
	 * @internal
	 */
	public function _admin_notice_missing_woocommerce() {
		if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$installed = file_exists( WP_PLUGIN_DIR . '/woocommerce/woocommerce.php' );
		if ( $installed ) {
			$url   = self_admin_url( 'plugins.php' );
			$label = __( 'Activate WooCommerce', 'fw' );
			$msg   = __( 'is active, but the WooCommerce plugin is installed yet not activated. Activate WooCommerce to use the shop features.', 'fw' );
		} else {
			$url   = self_admin_url( 'plugin-install.php?tab=search&type=term&s=WooCommerce' );
			$label = __( 'Install WooCommerce', 'fw' );
			$msg   = __( 'is active, but the WooCommerce plugin is not installed. Install and activate WooCommerce to use the shop features.', 'fw' );
		}

		echo '<div class="notice notice-warning"><p>'
			. '<strong>' . esc_html__( 'UnysonPlus WooCommerce extension', 'fw' ) . '</strong> '
			. esc_html( $msg )
			. ' <a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>'
			. '</p></div>';
	}

	/**
	 * AJAX: return the next page of product cards for the Products grid.
	 *
	 * @internal
	 */
	public function _ajax_load_more() {
		check_ajax_referer( 'upwc_wc_products', 'nonce' );

		// Shop pagination — same shape as the posts load-more above.
		fw_rate_limit_ajax( 'wc_products_load_more', 60, 60 );

		if ( ! function_exists( 'upwc_wc_products_resolve' ) ) {
			wp_send_json_error();
		}

		$atts = isset( $_POST['atts'] ) ? json_decode( wp_unslash( $_POST['atts'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! is_array( $atts ) ) {
			wp_send_json_error();
		}
		$page = isset( $_POST['page'] ) ? max( 2, (int) $_POST['page'] ) : 2;

		$r               = upwc_wc_products_resolve( $atts );
		$r['pagination'] = 'load_more';
		$args            = upwc_wc_products_query_args( $r, $page );
		if ( $args === false ) {
			wp_send_json_success( array( 'html' => '', 'has_more' => false ) );
		}

		$query = new WP_Query( $args );
		$html  = '';
		while ( $query->have_posts() ) {
			$query->the_post();
			$html .= upwc_wc_products_card( wc_get_product( get_the_ID() ), $r );
		}
		wp_reset_postdata();

		wp_send_json_success(
			array(
				'html'     => $html,
				'has_more' => $page < (int) $query->max_num_pages,
			)
		);
	}

	/**
	 * AJAX: return the Quick View contents for a product.
	 *
	 * @internal
	 */
	public function _ajax_quick_view() {
		check_ajax_referer( 'upwc_wc_products', 'nonce' );

		// Quick view renders a whole product template per call, so it is the more
		// expensive of the two WooCommerce endpoints and gets the tighter limit.
		fw_rate_limit_ajax( 'wc_quick_view', 40, 60 );

		$id      = isset( $_POST['product'] ) ? (int) $_POST['product'] : 0;
		$product = $id ? wc_get_product( $id ) : null;
		if ( ! $product instanceof WC_Product || $product->get_status() !== 'publish' ) {
			wp_send_json_error();
		}

		$GLOBALS['post'] = get_post( $id );
		setup_postdata( $GLOBALS['post'] );
		$GLOBALS['product'] = $product;

		ob_start();
		?>
		<div class="upwc-qv__media"><?php echo $product->get_image( 'woocommerce_single' ); // phpcs:ignore ?></div>
		<div class="upwc-qv__summary">
			<h2 class="upwc-qv__title"><?php echo esc_html( $product->get_name() ); ?></h2>
			<?php if ( (float) $product->get_average_rating() > 0 ) : ?>
				<div class="upwc-qv__rating"><?php echo wc_get_rating_html( $product->get_average_rating() ); // phpcs:ignore ?></div>
			<?php endif; ?>
			<?php $qv_price = $product->get_price_html(); ?>
			<?php if ( '' !== (string) $qv_price ) : ?>
				<div class="upwc-qv__price"><?php echo $qv_price; // phpcs:ignore ?></div>
			<?php endif; ?>
			<div class="upwc-qv__excerpt"><?php echo wp_kses_post( wpautop( $product->get_short_description() ) ); ?></div>
			<?php woocommerce_template_single_add_to_cart(); ?>
			<a class="upwc-qv__link" href="<?php echo esc_url( $product->get_permalink() ); ?>"><?php esc_html_e( 'View full details', 'fw' ); ?></a>
		</div>
		<?php
		$html = ob_get_clean();
		wp_reset_postdata();

		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Remove product-gallery theme support for any feature disabled in settings.
	 * Runs after the theme (p10) and the support fallback (p99) have declared theirs.
	 *
	 * @internal
	 */
	public function _action_apply_gallery_settings() {
		$map = array(
			'gallery_zoom'     => 'wc-product-gallery-zoom',
			'gallery_lightbox' => 'wc-product-gallery-lightbox',
			'gallery_slider'   => 'wc-product-gallery-slider',
		);
		foreach ( $map as $key => $feature ) {
			$value = $this->get_setting( $key, null );
			if ( $value !== null && ! upwc_wc_truthy( $value ) ) {
				remove_theme_support( $feature );
			}
		}
	}

	/**
	 * Apply catalog mode + breadcrumb toggle once the main query is known.
	 *
	 * @internal
	 */
	public function _action_apply_shop_behavior() {
		if ( $this->get_setting( 'show_breadcrumb', 'yes' ) !== 'yes' ) {
			remove_action( 'woocommerce_before_main_content', 'woocommerce_breadcrumb', 20 );
		}

		if ( upwc_wc_truthy( $this->get_setting( 'catalog_mode', 'no' ) ) ) {
			remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10 );
			remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10 );
			remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_price', 10 );
			remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );

			// Optional enquiry link in the vacated slot — a lookbook that still
			// wants to hear from people. Same priorities the add-to-cart templates
			// just gave up, so it lands exactly where the button was.
			if ( upwc_wc_truthy( $this->get_setting( 'catalog_enquiry', 'no' ) )
				&& '' !== trim( (string) $this->get_setting( 'catalog_enquiry_url', '' ) ) ) {
				add_action( 'woocommerce_after_shop_loop_item', array( $this, '_action_enquiry_button' ), 10 );
				add_action( 'woocommerce_single_product_summary', array( $this, '_action_enquiry_button' ), 30 );
			}
		}
	}

	/**
	 * Print the Catalog Mode enquiry button in the slot the hidden add-to-cart
	 * template just vacated. The markup itself is shared with our own product
	 * cards — see upwc_wc_enquiry_html().
	 *
	 * @internal
	 */
	public function _action_enquiry_button() {
		global $product;

		echo upwc_wc_enquiry_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the helper.
	}

	/**
	 * Close the shop for business: Catalog Mode's strict variant.
	 *
	 * Plain Catalog Mode only unhooks the price / add-to-cart templates, which
	 * hides the UI but leaves the store buyable — a crafted `?add-to-cart=<id>`
	 * URL, a stale AJAX button, or a bookmarked /cart/ still work. With
	 * "Disable Purchasing" on we take the store out of commission properly:
	 * products report themselves non-purchasable, every add-to-cart path is
	 * refused, price HTML resolves to nothing (so our own product cards and any
	 * third-party widget go quiet too), and the cart / checkout pages bounce to
	 * the shop. Order-received / order-pay endpoints are deliberately spared so
	 * orders placed before the switch can still be completed and viewed.
	 */
	private function register_catalog_lockdown() {
		add_filter( 'woocommerce_is_purchasable', '__return_false', 99 );
		add_filter( 'woocommerce_variation_is_purchasable', '__return_false', 99 );
		add_filter( 'woocommerce_get_price_html', '__return_empty_string', 99 );
		add_filter( 'woocommerce_loop_add_to_cart_link', '__return_empty_string', 99 );

		// Refuse every add-to-cart route (form post, AJAX, REST/Store API all funnel
		// through this validation filter).
		add_filter( 'woocommerce_add_to_cart_validation', '__return_false', 99 );

		// Belt and braces: unhook WooCommerce's own `?add-to-cart=` handler before it
		// runs (wp_loaded @20) and scrub the parameter so nothing downstream sees it.
		add_action( 'wp_loaded', array( $this, '_action_block_add_to_cart' ), 5 );

		add_action( 'template_redirect', array( $this, '_action_lock_cart_checkout' ) );
	}

	/**
	 * Disarm WooCommerce's add-to-cart request handler under the catalog lockdown.
	 *
	 * @internal
	 */
	public function _action_block_add_to_cart() {
		remove_action( 'wp_loaded', array( 'WC_Form_Handler', 'add_to_cart_action' ), 20 );
		unset( $_REQUEST['add-to-cart'], $_GET['add-to-cart'], $_POST['add-to-cart'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Send Cart / Checkout back to the shop under the catalog lockdown, leaving the
	 * order-received and order-pay endpoints reachable so existing orders survive.
	 *
	 * @internal
	 */
	public function _action_lock_cart_checkout() {
		if ( is_admin() || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			return;
		}
		if ( ! function_exists( 'is_cart' ) || ! function_exists( 'is_checkout' ) ) {
			return;
		}
		if ( ! is_cart() && ! is_checkout() ) {
			return;
		}
		if ( function_exists( 'is_wc_endpoint_url' )
			&& ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) ) {
			return;
		}

		// A message is friendlier than a silent bounce — someone who followed a
		// link to the cart deserves to be told the shop isn't taking orders, not
		// dumped on the shop page wondering whether they misclicked. Only when the
		// setting carries text; empty keeps the plain redirect.
		$notice = trim( (string) $this->get_setting( 'catalog_closed_notice', '' ) );
		if ( '' !== $notice ) {
			$this->closed_notice = $notice;
			add_filter( 'the_content', array( $this, '_filter_closed_notice_content' ), 0 );
			return;
		}

		$shop = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
		wp_safe_redirect( $shop ? $shop : home_url( '/' ) );
		exit;
	}

	/**
	 * Replace the Cart / Checkout page content with the closed-shop message.
	 *
	 * Runs at priority 0 so it pre-empts the WooCommerce (or page-builder)
	 * shortcodes that would otherwise render a cart, and only for the page being
	 * displayed — a cart shortcode dropped in some other loop on the page is left
	 * alone by the is_main_query()/in_the_loop() guard.
	 *
	 * @param string $content
	 * @return string
	 * @internal
	 */
	public function _filter_closed_notice_content( $content ) {
		if ( ! in_the_loop() || ! is_main_query() || '' === (string) $this->closed_notice ) {
			return $content;
		}

		$shop = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';

		$html = '<div class="woocommerce upwc-shop-closed"><div class="woocommerce-info">'
			. wp_kses_post( wpautop( $this->closed_notice ) )
			. '</div>';

		if ( $shop ) {
			$html .= '<p><a class="button wc-backward" href="' . esc_url( $shop ) . '">'
				. esc_html__( 'Continue browsing', 'fw' ) . '</a></p>';
		}

		return $html . '</div>';
	}

	/**
	 * Override AJAX add-to-cart on shop archives from the setting (when set).
	 *
	 * @param bool $enabled
	 * @return bool
	 * @internal
	 */
	public function _filter_ajax_add_to_cart( $enabled ) {
		$value = $this->get_setting( 'ajax_add_to_cart', null );
		return $value === null ? $enabled : upwc_wc_truthy( $value );
	}

	/**
	 * Show the discount percentage in the sale flash when the setting asks for it.
	 *
	 * @param string $html
	 * @param WP_Post $post
	 * @param WC_Product $product
	 * @return string
	 * @internal
	 */
	public function _filter_sale_flash( $html, $post, $product ) {
		if ( $this->get_setting( 'sale_badge_style', 'text' ) !== 'percent' || ! $product instanceof WC_Product ) {
			return $html;
		}
		$regular = (float) $product->get_regular_price();
		$sale    = (float) $product->get_sale_price();
		if ( $regular > 0 && $sale > 0 && $sale < $regular ) {
			$pct = (int) round( ( $regular - $sale ) / $regular * 100 );
			return '<span class="onsale">-' . $pct . '%</span>';
		}
		return $html;
	}

	/**
	 * Provide cart-count / cart-total fragments so the Cart element updates
	 * without a page reload when items are added via AJAX.
	 *
	 * @param array $fragments
	 * @return array
	 * @internal
	 */
	/**
	 * During the add-to-cart / refresh-fragments AJAX requests, reapply the mini-cart's
	 * stored Subtotal / Checkout label overrides (saved by the wc_mini_cart view) so the
	 * refreshed panel keeps its branding. Gated to these AJAX endpoints so the overrides
	 * never leak onto the Cart / Checkout pages.
	 *
	 * @return void
	 * @internal
	 */
	public function _action_minicart_ajax_relabel() {
		$labels = get_option( 'upwc_minicart_labels' );
		if ( ! is_array( $labels ) || ! $labels ) {
			return;
		}
		add_filter(
			'gettext',
			static function ( $translated, $text, $domain ) use ( $labels ) {
				return ( 'woocommerce' === $domain && isset( $labels[ $text ] ) ) ? $labels[ $text ] : $translated;
			},
			20,
			3
		);
	}

	public function _filter_cart_fragments( $fragments ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $fragments;
		}
		$count = (int) WC()->cart->get_cart_contents_count();
		$total = WC()->cart->get_cart_total();

		// Empty-cart badges carry the --empty modifier (hidden via CSS) — must match the
		// server-side render, or WC's on-load fragment refresh would re-show a "0" bubble.
		$empty = $count < 1 ? ' upwc-cart__count--empty' : '';
		$mc_empty = $count < 1 ? ' upwc-minicart__count--empty' : '';
		$fragments['.upwc-cart .upwc-cart__count']         = '<span class="upwc-cart__count' . $empty . '" aria-hidden="true">' . esc_html( $count ) . '</span>';
		$fragments['.upwc-cart .upwc-cart__total']         = '<span class="upwc-cart__total">' . wp_kses_post( $total ) . '</span>';
		$fragments['.upwc-minicart .upwc-minicart__count'] = '<span class="upwc-minicart__count' . $mc_empty . '" aria-hidden="true">' . esc_html( $count ) . '</span>';

		if ( function_exists( 'upwc_wc_free_shipping_bar_html' ) ) {
			$bar = upwc_wc_free_shipping_bar_html();
			if ( $bar !== '' ) {
				$fragments['.upwc-freeship .upwc-freeship__inner'] = $bar;
			}
		}

		return $fragments;
	}

	/**
	 * Disable this extension's shop shortcodes when WooCommerce is not active,
	 * so they don't show in the page-builder element list (and can't render).
	 *
	 * @param array $disabled Shortcode tags to disable.
	 * @return array
	 * @internal
	 */
	public function _filter_disable_shortcodes( $disabled ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$disabled = array_merge(
				$disabled,
				array(
					'wc_products',
					'wc_cart_link',
					'wc_product_categories',
					'wc_product',
					'wc_product_page',
					'wc_add_to_cart',
					'wc_cart',
					'wc_checkout',
					'wc_my_account',
					'wc_order_tracking',
					'wc_product_search',
					'wc_mini_cart',
					'wc_product_filters',
					'wc_account',
					'wc_free_shipping',
					'wc_wishlist',
					'wc_compare',
					'wc_upsells',
				)
			);
		}
		return $disabled;
	}

	/**
	 * Declare WooCommerce theme support only when the active theme hasn't.
	 *
	 * @internal
	 */
	public function _action_theme_support_fallback() {
		if ( current_theme_supports( 'woocommerce' ) ) {
			// A WooCommerce-aware theme is active (e.g. unysonplus-theme). It
			// owns the wrapper / layout integration; we feed our catalog
			// settings into ITS filters rather than WooCommerce's directly.
			$this->register_catalog_settings_bridge( false );
			return;
		}

		add_theme_support( 'woocommerce' );
		add_theme_support( 'wc-product-gallery-zoom' );
		add_theme_support( 'wc-product-gallery-lightbox' );
		add_theme_support( 'wc-product-gallery-slider' );

		$this->declared_support = true;

		// No theme integration present — drive WooCommerce's own filters.
		$this->register_catalog_settings_bridge( true );
	}

	/**
	 * Read one WooCommerce-extension setting, falling back to $default when the
	 * stored value is empty.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function get_setting( $key, $default = null ) {
		$value = fw_get_db_ext_settings_option( $this->get_name(), $key );
		return ( $value === null || $value === '' ) ? $default : $value;
	}

	/**
	 * Bridge the catalog settings to the right filters.
	 *
	 * @param bool $fallback True when a non-WooCommerce-aware theme is active,
	 *                       so we hook WooCommerce's own filters; false when a
	 *                       theme exposes the unysonplus_woocommerce_* contract.
	 */
	private function register_catalog_settings_bridge( $fallback ) {
		$columns    = (int) $this->get_setting( 'shop_columns', 3 );
		$per_page   = (int) $this->get_setting( 'products_per_page', 12 );
		$sidebar    = (string) $this->get_setting( 'shop_sidebar', 'none' );
		$related    = (int) $this->get_setting( 'related_count', 3 );
		$thumb_cols = (int) $this->get_setting( 'gallery_thumbnail_columns', 4 );

		if ( $fallback ) {
			add_filter( 'loop_shop_columns', static function () use ( $columns ) {
				return $columns;
			} );
			add_filter( 'loop_shop_per_page', static function () use ( $per_page ) {
				return $per_page;
			}, 20 );
			add_filter( 'woocommerce_product_thumbnails_columns', static function () use ( $thumb_cols ) {
				return $thumb_cols;
			} );
			add_filter( 'woocommerce_output_related_products_args', static function ( $args ) use ( $related, $columns ) {
				$args['posts_per_page'] = $related;
				$args['columns']        = $columns;
				return $args;
			} );
			return;
		}

		add_filter( 'unysonplus_woocommerce_loop_columns', static function () use ( $columns ) {
			return $columns;
		} );
		add_filter( 'unysonplus_woocommerce_products_per_page', static function () use ( $per_page ) {
			return $per_page;
		} );
		add_filter( 'unysonplus_woocommerce_sidebar', static function () use ( $sidebar ) {
			return $sidebar;
		} );
		add_filter( 'unysonplus_woocommerce_related_count', static function () use ( $related ) {
			return $related;
		} );
		add_filter( 'unysonplus_woocommerce_thumbnail_columns', static function () use ( $thumb_cols ) {
			return $thumb_cols;
		} );
	}

	/**
	 * Whether the extension supplied the WooCommerce theme support itself
	 * (i.e. the active theme has no WooCommerce integration of its own).
	 *
	 * @return bool
	 */
	public function declared_support() {
		return $this->declared_support;
	}

	/**
	 * Enqueue the generic fallback stylesheet — ONLY for themes that don't
	 * integrate WooCommerce on their own (otherwise the theme's styles lead).
	 *
	 * @internal
	 */
	public function _action_enqueue_generic_styles() {
		if ( ! $this->declared_support ) {
			return;
		}

		$uri = $this->locate_css_URI( 'style' );
		if ( $uri ) {
			wp_enqueue_style(
				'fw-ext-woocommerce-generic',
				$uri,
				array(),
				$this->manifest->get_version()
			);
		}
	}

}
