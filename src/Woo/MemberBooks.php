<?php
declare( strict_types=1 );

namespace WitsValley\Members\Woo;

use WitsValley\Members\Domain\Library\MemberLibrary;
use WitsValley\Members\Domain\Notification\Urls;
use WitsValley\Members\Support\DomainError;

/**
 * Storefront and admin side of free books for members.
 *
 * Product page (when the shop is on): members who qualify see "Get it free" in place of
 * Add to cart; one click creates the £0 order and the page comes back with Download buttons.
 * Everyone else sees the normal price plus "Free for Basic members and above".
 * Admin: a "Free for members" choice on each product (General tab) and each product category.
 */
final class MemberBooks {

	private bool $printed = false;

	public function __construct( private MemberLibrary $library ) {}

	public function register(): void {
		// Admin fields.
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'productField' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'saveProduct' ) );
		add_action( 'product_cat_add_form_fields', array( $this, 'termAddField' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'termEditField' ) );
		add_action( 'created_product_cat', array( $this, 'saveTerm' ) );
		add_action( 'edited_product_cat', array( $this, 'saveTerm' ) );

		// Storefront.
		add_filter( 'woocommerce_get_price_html', array( $this, 'priceHtml' ), 20, 2 );
		add_filter( 'woocommerce_is_purchasable', array( $this, 'purchasable' ), 20, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'loopButton' ), 20, 2 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'printBox' ), 31 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'appendToBlock' ), 20, 1 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'appendToBlock' ), 20, 1 );
		add_action( 'admin_post_wvm_claim_book', array( $this, 'handleClaim' ) );
		add_action( 'admin_post_nopriv_wvm_claim_book', array( $this, 'handleClaim' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'styles' ) );
	}

	/* ---------- Admin ---------- */

	public function productField(): void {
		global $post;
		$product = $post ? wc_get_product( (int) $post->ID ) : null;
		if ( $product && $product->get_meta( ProductSync::META_PLAN ) ) {
			return;
		}
		$default = $this->library->defaultRule();
		$inherit = '' === $default ? __( 'Use the category setting (not free if none)', 'wv-members' ) : sprintf(
			/* translators: %s: e.g. "Basic members and above" */
			__( 'Use the category or shop setting (shop: %s)', 'wv-members' ),
			MemberLibrary::choices()[ $default ]
		);
		echo '<div class="options_group show_if_downloadable">';
		woocommerce_wp_select(
			array(
				'id'          => MemberLibrary::META,
				'label'       => __( 'Free for members', 'wv-members' ),
				'options'     => array( '' => $inherit ) + MemberLibrary::choices() + array( MemberLibrary::META_NONE => __( 'Not free for members', 'wv-members' ) ),
				'desc_tip'    => true,
				'description' => __( 'Members on these plans get this download free in one click ("Get it free"), with no cart or checkout. Everyone else buys it as normal.', 'wv-members' ),
			)
		);
		echo '</div>';
	}

	public function saveProduct( \WC_Product $product ): void {
		// WooCommerce verifies its own nonce before this action runs.
		$value = MemberLibrary::cleanRule( wp_unslash( $_POST[ MemberLibrary::META ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $value ) {
			$product->delete_meta_data( MemberLibrary::META );
		} else {
			$product->update_meta_data( MemberLibrary::META, $value );
		}
	}

	private function termOptions( string $current ): string {
		$html = '<option value="">' . esc_html__( 'Not free for members', 'wv-members' ) . '</option>';
		foreach ( MemberLibrary::choices() as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html;
	}

	public function termAddField(): void {
		wp_nonce_field( 'wvm_term_books', 'wvm_term_books_nonce' );
		echo '<div class="form-field"><label for="wvm_member_free">' . esc_html__( 'Free for members', 'wv-members' ) . '</label>';
		echo '<select name="wvm_member_free" id="wvm_member_free">' . $this->termOptions( '' ) . '</select>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html__( 'Downloadable products in this category are free for these members (a product can override it).', 'wv-members' ) . '</p></div>';
	}

	public function termEditField( \WP_Term $term ): void {
		$current = MemberLibrary::cleanRule( get_term_meta( $term->term_id, MemberLibrary::META, true ), false );
		echo '<tr class="form-field"><th scope="row"><label for="wvm_member_free">' . esc_html__( 'Free for members', 'wv-members' ) . '</label></th><td>';
		wp_nonce_field( 'wvm_term_books', 'wvm_term_books_nonce' );
		echo '<select name="wvm_member_free" id="wvm_member_free">' . $this->termOptions( $current ) . '</select>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p class="description">' . esc_html__( 'Downloadable products in this category are free for these members (a product can override it).', 'wv-members' ) . '</p></td></tr>';
	}

	public function saveTerm( int $termId ): void {
		if ( ! isset( $_POST['wvm_term_books_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wvm_term_books_nonce'] ) ), 'wvm_term_books' ) || ! current_user_can( 'manage_product_terms' ) ) {  // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return;
		}
		$value = MemberLibrary::cleanRule( wp_unslash( $_POST['wvm_member_free'] ?? '' ), false ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $value ) {
			delete_term_meta( $termId, MemberLibrary::META );
		} else {
			update_term_meta( $termId, MemberLibrary::META, $value );
		}
	}

	/* ---------- Storefront ---------- */

	private function frontEnd(): bool {
		return ! is_admin() || wp_doing_ajax();
	}

	/** Members who qualify see the price crossed out; owners see "In your library". */
	public function priceHtml( string $html, \WC_Product $product ): string {
		if ( ! $this->frontEnd() || '' === $html ) {
			return $html;
		}
		$s = $this->library->stateFor( get_current_user_id(), $product );
		if ( 'owned' === $s['state'] ) {
			return '<span class="wvm-book-price is-owned">' . esc_html__( 'In your library', 'wv-members' ) . '</span>';
		}
		if ( 'available' === $s['state'] ) {
			return '<del aria-hidden="true">' . $html . '</del> <span class="wvm-book-price">' . esc_html__( 'Free with your membership', 'wv-members' ) . '</span>';
		}
		return $html;
	}

	/** No cart for books the member owns or gets free; the "Get it free" box replaces Add to cart. */
	public function purchasable( bool $purchasable, \WC_Product $product ): bool {
		if ( ! $purchasable || ! $this->frontEnd() || ! is_user_logged_in() ) {
			return $purchasable;
		}
		$state = $this->library->stateFor( get_current_user_id(), $product )['state'];
		return ! in_array( $state, array( 'owned', 'available' ), true );
	}

	public function loopButton( string $html, \WC_Product $product ): string {
		$state = $this->library->stateFor( get_current_user_id(), $product )['state'];
		if ( 'owned' === $state || 'available' === $state ) {
			$label = 'owned' === $state ? __( 'Download', 'wv-members' ) : __( 'Get it free', 'wv-members' );
			return '<a href="' . esc_url( (string) get_permalink( $product->get_id() ) ) . '" class="button wp-element-button wvm-book-loopbtn">' . esc_html( $label ) . '</a>';
		}
		return $html;
	}

	public function printBox(): void {
		echo $this->box(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function appendToBlock( string $content ): string {
		return $content . $this->box();
	}

	/** The box under the price: Get it free / Download / "Free for … members". Printed once per page. */
	public function box(): string {
		if ( $this->printed || ! is_product() ) {
			return '';
		}
		$product = wc_get_product( (int) get_queried_object_id() );
		if ( ! $product ) {
			return '';
		}
		$user = get_current_user_id();
		$s    = $this->library->stateFor( $user, $product );
		if ( 'none' === $s['state'] ) {
			return '';
		}
		$this->printed = true;
		$notice        = '';
		$flag          = isset( $_GET['wvm_book'] ) ? sanitize_key( wp_unslash( $_GET['wvm_book'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error         = isset( $_GET['wvm_book_error'] ) ? sanitize_text_field( wp_unslash( $_GET['wvm_book_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'claimed' === $flag && 'owned' === $s['state'] ) {
			$notice = '<p class="wvm-claim__ok" role="status">' . esc_html__( "It's yours. We've emailed you the link too.", 'wv-members' ) . '</p>';
		} elseif ( $error ) {
			$notice = '<p class="wvm-claim__err" role="alert">' . esc_html( $error ) . '</p>';
		}

		ob_start();
		echo '<div class="wvm-claim is-' . esc_attr( $s['state'] ) . '">';
		echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( 'owned' === $s['state'] ) {
			echo '<p class="wvm-claim__title">' . esc_html__( 'In your library', 'wv-members' ) . '</p>';
			echo '<div class="wvm-claim__actions">';
			foreach ( $s['downloads'] as $d ) {
				$label = count( $s['downloads'] ) > 1 && $d['name'] ? sprintf( /* translators: %s: file name */ __( 'Download %s', 'wv-members' ), $d['name'] ) : __( 'Download', 'wv-members' );
				echo '<a class="button alt wvm-claim__btn" href="' . esc_url( $d['url'] ) . '">' . esc_html( $label ) . '</a>';
			}
			echo '</div><p class="wvm-claim__note"><a href="' . esc_url( Urls::dashboard( 'books' ) ) . '">' . esc_html__( 'All my books', 'wv-members' ) . '</a></p>';
		} elseif ( 'available' === $s['state'] ) {
			echo '<p class="wvm-claim__title">' . esc_html__( 'Free with your membership', 'wv-members' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="wvm_claim_book"><input type="hidden" name="product_id" value="' . (int) $product->get_id() . '">';
			wp_nonce_field( 'wvm_claim_book_' . $product->get_id(), '_wvmnonce' );
			echo '<button type="submit" class="button alt wvm-claim__btn">' . esc_html__( 'Get it free', 'wv-members' ) . '</button></form>';
			echo '<p class="wvm-claim__note">' . esc_html__( 'No checkout. It goes straight to your library and your email.', 'wv-members' ) . '</p>';
		} else {
			$level = (int) $s['required'];
			$url   = add_query_arg( 'wvm_ref', 'book', Urls::pricing() );
			$title = 0 === $level ? __( 'Free for WitsValley members', 'wv-members' ) : sprintf(
				/* translators: %s: e.g. "Basic and above" */
				__( 'Free for WitsValley members: %s', 'wv-members' ),
				MemberLibrary::levelLabel( $level )
			);
			echo '<p class="wvm-claim__title">' . esc_html( $title ) . '</p>';
			$cta = $this->library->isMember( $user ) ? __( 'Upgrade to get it free', 'wv-members' ) : __( 'Become a member to get it free', 'wv-members' );
			echo '<p class="wvm-claim__note"><a href="' . esc_url( $url ) . '">' . esc_html( $cta ) . '</a></p>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/** admin-post: claim, then back to the product page. */
	public function handleClaim(): void {
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$back       = $product_id ? (string) get_permalink( $product_id ) : home_url( '/' );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $back ) );
			exit;
		}
		if ( ! isset( $_POST['_wvmnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wvmnonce'] ) ), 'wvm_claim_book_' . $product_id ) ) {
			wp_safe_redirect( add_query_arg( 'wvm_book_error', rawurlencode( __( 'That link expired. Please try again.', 'wv-members' ) ), $back ) );
			exit;
		}
		try {
			$this->library->claim( get_current_user_id(), $product_id );
			$back = add_query_arg( 'wvm_book', 'claimed', $back );
		} catch ( DomainError $e ) {
			$back = add_query_arg( 'wvm_book_error', rawurlencode( $e->getMessage() ), $back );
		} catch ( \Throwable $e ) {
			error_log( 'WVM book claim failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$back = add_query_arg( 'wvm_book_error', rawurlencode( __( 'Something went wrong. Please try again.', 'wv-members' ) ), $back );
		}
		wp_safe_redirect( $back );
		exit;
	}

	public function styles(): void {
		if ( ! function_exists( 'is_woocommerce' ) || ! ( is_product() || is_shop() || is_product_taxonomy() ) ) {
			return;
		}
		wp_register_style( 'wvm-books', false, array(), WVM_VERSION );
		wp_enqueue_style( 'wvm-books' );
		wp_add_inline_style(
			'wvm-books',
			'.wvm-claim{margin:16px 0 20px;padding:16px 18px;border:1px solid rgba(11,76,37,.18);border-radius:12px;background:rgba(11,76,37,.04)}'
			. '.wvm-claim__title{margin:0 0 10px;font-weight:700;color:#0B4C25}'
			. '.wvm-claim__actions{display:flex;flex-wrap:wrap;gap:8px}'
			. '.wvm-claim .wvm-claim__btn{background:#0B4C25!important;color:#fff!important;border-radius:999px!important;padding:.7em 1.6em!important;border:0!important}'
			. '.wvm-claim .wvm-claim__btn:hover{background:#093d1e!important}'
			. '.wvm-claim__note{margin:10px 0 0;font-size:.9em;opacity:.85}.wvm-claim__note a{color:#0B4C25;font-weight:600}'
			. '.wvm-claim__ok{margin:0 0 10px;color:#0B4C25;font-weight:600}.wvm-claim__err{margin:0 0 10px;color:#b42318}'
			. '.wvm-book-price{color:#0B4C25;font-weight:700}'
			. '.wvm-book-loopbtn{display:inline-block;background:#0B4C25!important;color:#fff!important;border-radius:999px!important;padding:.6em 1.4em!important;text-decoration:none!important;border:0!important}'
			. '.wc-block-components-product-button .wvm-book-loopbtn,.wc-block-product > .wvm-book-loopbtn{display:table;margin:0 auto 1rem}'
			. '.wvm-claim.is-locked{background:rgba(255,172,4,.08);border-color:rgba(255,172,4,.45)}'
		);
	}
}
