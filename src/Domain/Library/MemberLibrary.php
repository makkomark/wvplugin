<?php
declare( strict_types=1 );

namespace WitsValley\Members\Domain\Library;

use WitsValley\Members\Domain\Access\LevelResolver;
use WitsValley\Members\Domain\Audit\Audit;
use WitsValley\Members\Domain\Member\MemberRepository;
use WitsValley\Members\Domain\Notification\Notifier;
use WitsValley\Members\Domain\Notification\Urls;
use WitsValley\Members\Support\DomainError;
use WitsValley\Members\Support\Settings;
use WitsValley\Members\Woo\ProductSync;

/**
 * Free books for members: downloadable WooCommerce products that members with a high enough
 * plan claim in one click, without the cart or checkout. A claim is a real £0 WooCommerce
 * order (completed straight away), so download links, the customer's order history and the
 * shop's records all work as usual.
 *
 * Who gets a product free, first match wins:
 *   1. the product's own "Free for members" setting (or "Not free for members"),
 *   2. its categories' setting (the lowest level of any of them),
 *   3. Settings › Payments › "Free books for members" (downloadable products only).
 * The value is the minimum access level: 0 = any member (Free plan included), 1 = Basic, 2 = Premium, 3 = Enterprise.
 */
final class MemberLibrary {

	public const META      = '_wvm_member_free';
	public const META_NONE = 'none';
	/** Order meta: the plan name the claim was made with. */
	public const ORDER_META = '_wvm_member_claim';
	/** User meta prefix: product id → order id (also a lock against double claims). */
	public const CLAIM_PREFIX = '_wvm_claim_';
	public const CREATED_VIA  = 'wvm_member_library';

	public function __construct(
		private LevelResolver $levels,
		private Settings $settings,
		private MemberRepository $members,
		private Audit $audit,
		private Notifier $notifier
	) {}

	/** Level labels for "Free for …" choices. */
	public static function choices(): array {
		return array(
			'0' => __( 'All members (Free plan included)', 'wv-members' ),
			'1' => __( 'Basic members and above', 'wv-members' ),
			'2' => __( 'Premium members and above', 'wv-members' ),
			'3' => __( 'Enterprise members', 'wv-members' ),
		);
	}

	public static function levelLabel( int $level ): string {
		return 0 === $level ? __( 'All members', 'wv-members' ) : LevelResolver::label( $level ) . ( $level < 3 ? __( ' and above', 'wv-members' ) : '' );
	}

	/** Clean a stored/posted rule value: '' | 'none' | '0'..'3'. */
	public static function cleanRule( mixed $value, bool $allowNone = true ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( $allowNone && self::META_NONE === $value ) {
			return self::META_NONE;
		}
		return in_array( $value, array( '0', '1', '2', '3' ), true ) ? $value : '';
	}

	/** Shop-wide default for downloadable products ('' = off). */
	public function defaultRule(): string {
		return self::cleanRule( $this->settings->get( 'payments', 'member_books', '' ), false );
	}

	/** Is any product free for members at all? (Cheap check for showing the dashboard tab.) */
	public function isActive(): bool {
		if ( '' !== $this->defaultRule() ) {
			return true;
		}
		global $wpdb;
		$on_product = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ('0','1','2','3') LIMIT 1", self::META ) ); // phpcs:ignore WordPress.DB
		if ( $on_product ) {
			return true;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value IN ('0','1','2','3') LIMIT 1", self::META ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Minimum level that gets this product free, or null when it isn't free for members.
	 * Only downloadable products qualify (books, guides); plan products never do.
	 */
	public function requiredLevel( \WC_Product $product ): ?int {
		if ( ! $product->is_downloadable() || $product->get_meta( ProductSync::META_PLAN ) || ! in_array( $product->get_type(), array( 'simple' ), true ) ) {
			return null;
		}
		$own = self::cleanRule( $product->get_meta( self::META ) );
		if ( self::META_NONE === $own ) {
			return null;
		}
		if ( '' !== $own ) {
			return (int) $own;
		}
		$from_terms = null;
		foreach ( $product->get_category_ids() as $term_id ) {
			$rule = self::cleanRule( get_term_meta( (int) $term_id, self::META, true ), false );
			if ( '' !== $rule ) {
				$from_terms = null === $from_terms ? (int) $rule : min( $from_terms, (int) $rule );
			}
		}
		if ( null !== $from_terms ) {
			return $from_terms;
		}
		$default = $this->defaultRule();
		return '' === $default ? null : (int) $default;
	}

	/** Does the user hold a live membership (any plan, or an organisation seat)? */
	public function isMember( int $userId ): bool {
		if ( $userId <= 0 ) {
			return false;
		}
		$ent = $this->levels->entitlements( $userId );
		return ! empty( $ent['plan_slugs'] ) || ! empty( $ent['org_ids'] );
	}

	public function canClaim( int $userId, \WC_Product $product ): bool {
		$required = $this->requiredLevel( $product );
		return null !== $required && $this->isMember( $userId ) && $this->levels->levelFor( $userId ) >= $required;
	}

	/**
	 * The state of one product for one user.
	 *
	 * @return array{state:'owned'|'available'|'locked'|'none', required:?int, downloads:list<array{name:string,url:string,remaining:?int,expires:?string}>}
	 */
	public function stateFor( int $userId, \WC_Product $product ): array {
		$required  = $this->requiredLevel( $product );
		$downloads = $userId > 0 ? $this->downloadsFor( $userId, (int) $product->get_id() ) : array();
		if ( $downloads ) {
			$state = 'owned';
		} elseif ( null === $required ) {
			$state = 'none';
		} elseif ( $this->canClaim( $userId, $product ) ) {
			$state = 'available';
		} else {
			$state = 'locked';
		}
		return array(
			'state'     => $state,
			'required'  => $required,
			'downloads' => $downloads,
		);
	}

	/**
	 * Claim a free book: creates a completed £0 order and grants the downloads. Idempotent.
	 *
	 * @return array<string,mixed> The presented book (state "owned").
	 */
	public function claim( int $userId, int $productId ): array {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : null;
		if ( ! $product || 'publish' !== $product->get_status() ) {
			throw DomainError::notFound( 'book' );
		}
		if ( $this->downloadsFor( $userId, $productId ) ) {
			return $this->present( $userId, $product );
		}
		$required = $this->requiredLevel( $product );
		if ( null === $required ) {
			throw DomainError::forbidden( __( "This one isn't free with membership.", 'wv-members' ) );
		}
		if ( ! $this->canClaim( $userId, $product ) ) {
			/* translators: %s: e.g. "Premium and above" */
			throw DomainError::forbidden( sprintf( __( 'This book is free for %s. Upgrade your plan to get it.', 'wv-members' ), self::levelLabel( $required ) ) );
		}

		$key = self::CLAIM_PREFIX . $productId;
		// add_user_meta with $unique = true is our lock: a second click at the same moment fails here.
		$prior    = (int) get_user_meta( $userId, $key, true );
		$existing = $prior ? wc_get_order( $prior ) : null;
		if ( $existing && ! in_array( $existing->get_status(), array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
			wc_downloadable_product_permissions( $prior );
			unset( $this->downloadCache[ $userId ] );
			return $this->present( $userId, $product );
		}
		delete_user_meta( $userId, $key );
		if ( ! add_user_meta( $userId, $key, 'pending', true ) ) {
			throw DomainError::conflict( __( 'Already on its way. Refresh the page in a moment.', 'wv-members' ) );
		}

		try {
			$order = $this->createOrder( $userId, $product );
		} catch ( \Throwable $e ) {
			delete_user_meta( $userId, $key );
			throw $e;
		}
		update_user_meta( $userId, $key, (int) $order->get_id() );
		unset( $this->downloadCache[ $userId ] );

		$member = $this->members->byUser( $userId );
		$this->audit->log(
			'library.claimed',
			'member',
			$member ? (int) $member['id'] : null,
			null,
			array(
				'product_id' => $productId,
				'order_id'   => (int) $order->get_id(),
			)
		);
		$book = $this->present( $userId, $product );
		if ( $member ) {
			$first = $book['downloads'][0]['url'] ?? '';
			$this->notifier->member(
				(int) $member['id'],
				'book_claimed',
				array(
					'book_title'   => $product->get_name(),
					'download_url' => $first ?: Urls::dashboard( 'books' ),
					'library_url'  => Urls::dashboard( 'books' ),
				),
				'library',
				/* translators: %s: book title */
				sprintf( __( '%s is in your library', 'wv-members' ), $product->get_name() ),
				__( 'Download it any time from My books.', 'wv-members' ),
				Urls::dashboard( 'books' )
			);
		}
		do_action( 'wvm/library/claimed', $userId, $productId, (int) $order->get_id() );
		return $book;
	}

	private function createOrder( int $userId, \WC_Product $product ): \WC_Order {
		$user  = get_userdata( $userId );
		$ent   = $this->levels->entitlements( $userId );
		$order = wc_create_order(
			array(
				'customer_id' => $userId,
				'created_via' => self::CREATED_VIA,
			)
		);
		if ( is_wp_error( $order ) ) {
			throw new \RuntimeException( $order->get_error_message() );
		}
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => 0,
				'total'    => 0,
			)
		);
		if ( $user ) {
			$order->set_billing_email( $user->user_email );
			$order->set_billing_first_name( (string) ( $user->first_name ?: $user->display_name ) );
			$order->set_billing_last_name( (string) $user->last_name );
		}
		$plan = (string) ( $ent['plan_name'] ?? '' ) ?: __( 'membership', 'wv-members' );
		$order->set_payment_method( '' );
		/* translators: %s: plan name */
		$order->set_payment_method_title( sprintf( __( 'Free with %s', 'wv-members' ), $plan ) );
		$order->update_meta_data( self::ORDER_META, $plan );
		$order->calculate_totals( false );
		$order->set_total( '0' );
		$order->save();
		/* translators: %s: plan name */
		$order->update_status( 'completed', sprintf( __( 'Claimed free with WitsValley membership (%s).', 'wv-members' ), $plan ) );
		wc_downloadable_product_permissions( (int) $order->get_id() );
		return $order;
	}

	/**
	 * Everything for the dashboard's My books: what they own (claimed or bought) and what
	 * membership gives them, including books on higher plans.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function forUser( int $userId ): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}
		$ids = array();
		foreach ( $this->allDownloads( $userId ) as $d ) {
			$ids[ (int) $d['product_id'] ] = true;
		}
		$candidates = wc_get_products(
			array(
				'status'       => 'publish',
				'downloadable' => true,
				'type'         => array( 'simple' ),
				'limit'        => 300,
				'orderby'      => 'title',
				'order'        => 'ASC',
				'return'       => 'ids',
			)
		);
		foreach ( (array) $candidates as $id ) {
			$ids[ (int) $id ] = $ids[ (int) $id ] ?? false;
		}
		$out = array();
		foreach ( array_keys( $ids ) as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$book = $this->present( $userId, $product );
			if ( 'none' !== $book['state'] ) {
				$out[] = $book;
			}
		}
		$rank = array(
			'owned'     => 0,
			'available' => 1,
			'locked'    => 2,
		);
		usort( $out, static fn( $a, $b ) => array( $rank[ $a['state'] ], $a['name'] ) <=> array( $rank[ $b['state'] ], $b['name'] ) );
		return $out;
	}

	/** @return array<string,mixed> */
	public function present( int $userId, \WC_Product $product ): array {
		$s     = $this->stateFor( $userId, $product );
		$image = (int) $product->get_image_id();
		$shop  = (bool) $this->settings->get( 'payments', 'woo_shop', false );
		return array(
			'id'          => (int) $product->get_id(),
			'name'        => $product->get_name(),
			'excerpt'     => wp_strip_all_tags( (string) ( $product->get_short_description() ?: wp_trim_words( (string) $product->get_description(), 30 ) ) ),
			'image'       => $image ? (string) wp_get_attachment_image_url( $image, 'medium' ) : null,
			'url'         => $shop && 'publish' === $product->get_status() ? (string) get_permalink( $product->get_id() ) : null,
			'price'       => wp_strip_all_tags( (string) wc_price( (float) $product->get_regular_price() ) ),
			'state'       => $s['state'],
			'required'    => $s['required'],
			'level_label' => null === $s['required'] ? null : self::levelLabel( (int) $s['required'] ),
			'downloads'   => $s['downloads'],
		);
	}

	/**
	 * The user's download links for one product.
	 *
	 * @return list<array{name:string,url:string,remaining:?int,expires:?string}>
	 */
	public function downloadsFor( int $userId, int $productId ): array {
		$out = array();
		foreach ( $this->allDownloads( $userId ) as $d ) {
			if ( (int) $d['product_id'] !== $productId ) {
				continue;
			}
			$out[] = array(
				'name'      => (string) ( $d['file']['name'] ?? $d['download_name'] ?? '' ),
				'url'       => (string) $d['download_url'],
				'remaining' => '' === $d['downloads_remaining'] || null === $d['downloads_remaining'] ? null : (int) $d['downloads_remaining'],
				'expires'   => ! empty( $d['access_expires'] ) ? (string) $d['access_expires'] : null,
			);
		}
		return $out;
	}

	/** @var array<int,list<array<string,mixed>>> */
	private array $downloadCache = array();

	/** @return list<array<string,mixed>> */
	private function allDownloads( int $userId ): array {
		if ( $userId <= 0 || ! function_exists( 'wc_get_customer_available_downloads' ) ) {
			return array();
		}
		if ( ! isset( $this->downloadCache[ $userId ] ) ) {
			$this->downloadCache[ $userId ] = array_values( (array) wc_get_customer_available_downloads( $userId ) );
		}
		return $this->downloadCache[ $userId ];
	}

	public function flush(): void {
		$this->downloadCache = array();
		$this->levels->flush();
	}
}
