<?php
namespace WitsValley\Members\Tests\Integration;

use WitsValley\Members\Domain\Access\LevelResolver;
use WitsValley\Members\Domain\Library\MemberLibrary;
use WitsValley\Members\Domain\Subscription\SubscriptionService;
use WitsValley\Members\Support\DomainError;
use WitsValley\Members\Support\Settings;
use WitsValley\Members\Tests\TestCase;
use WitsValley\Members\Woo\EmailSuppressor;
use WitsValley\Members\Woo\MemberBooks;
use WitsValley\Members\Woo\ProductSync;

/** Free books for members: rules, one-click claim (no checkout), downloads, emails. */
final class MemberBooksTest extends TestCase {

	private function book( string $rule = '', array $cats = array(), bool $downloadable = true, string $name = 'The WitsValley Journal' ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( $name );
		$p->set_regular_price( '25000' );
		$p->set_status( 'publish' );
		if ( $downloadable ) {
			$p->set_virtual( true );
			$p->set_downloadable( true );
			$d = new \WC_Product_Download();
			$d->set_id( wp_generate_uuid4() );
			$d->set_name( 'Book PDF' );
			$up = wp_upload_dir();
			if ( ! file_exists( $up['basedir'] . '/wvm-test-book.pdf' ) ) {
				wp_mkdir_p( $up['basedir'] );
				file_put_contents( $up['basedir'] . '/wvm-test-book.pdf', '%PDF-1.4 test' ); // phpcs:ignore
			}
			$d->set_file( $up['baseurl'] . '/wvm-test-book.pdf' );
			$p->set_downloads( array( $d ) );
		}
		if ( $cats ) {
			$p->set_category_ids( $cats );
		}
		if ( '' !== $rule ) {
			$p->update_meta_data( MemberLibrary::META, $rule );
		}
		$p->save();
		return wc_get_product( $p->get_id() );
	}

	private function lib(): MemberLibrary {
		$lib = wvm( MemberLibrary::class );
		$lib->flush();
		return $lib;
	}

	private function dirs(): \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register {
		return wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class );
	}

	public function set_up(): void {
		parent::set_up();
		// The test file lives in uploads; skip WooCommerce's approved-directories check for it.
		$this->dirs()->set_mode( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::MODE_DISABLED );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		wvm( Settings::class )->set( 'payments', 'member_books', '' );
		parent::tear_down();
	}

	public function test_rules_product_then_category_then_shop_default(): void {
		$lib = $this->lib();
		$cat = (int) wp_insert_term( 'Books ' . wp_generate_password( 4, false ), 'product_cat' )['term_id'];
		update_term_meta( $cat, MemberLibrary::META, '2' );

		$this->assertNull( $lib->requiredLevel( $this->book() ), 'Off by default' );
		$this->assertSame( 1, $lib->requiredLevel( $this->book( '1' ) ) );
		$this->assertSame( 2, $lib->requiredLevel( $this->book( '', array( $cat ) ) ), 'Category rule' );
		$this->assertSame( 0, $lib->requiredLevel( $this->book( '0', array( $cat ) ) ), 'Product beats category' );
		$this->assertNull( $lib->requiredLevel( $this->book( 'none', array( $cat ) ) ), '"Not free" beats category' );
		$this->assertNull( $lib->requiredLevel( $this->book( '1', array(), false ) ), 'Only downloadable products' );

		wvm( Settings::class )->set( 'payments', 'member_books', '1' );
		$this->assertSame( 1, $lib->requiredLevel( $this->book() ), 'Shop-wide default' );
		$this->assertNull( $lib->requiredLevel( $this->book( '', array(), false ) ) );
		$this->assertTrue( $lib->isActive() );

		$plan = $this->book( '0' );
		$plan->update_meta_data( ProductSync::META_PLAN, 99 );
		$plan->save();
		$this->assertNull( $lib->requiredLevel( wc_get_product( $plan->get_id() ) ), 'Plan products never' );
	}

	public function test_basic_member_claims_in_one_click_and_gets_the_download(): void {
		$book = $this->book( '1' );
		$paid = $this->paidMember( 'basic' );
		$user = (int) $paid['member']['user_id'];
		$lib  = $this->lib();

		$this->assertSame( 'locked', $lib->stateFor( 0, $book )['state'], 'Visitors buy it or join' );
		$this->assertSame( 'available', $lib->stateFor( $user, $book )['state'] );

		$out = $lib->claim( $user, $book->get_id() );
		$this->assertSame( 'owned', $out['state'] );
		$this->assertCount( 1, $out['downloads'] );
		$this->assertStringContainsString( 'download_file=' . $book->get_id(), $out['downloads'][0]['url'] );

		$order_id = (int) get_user_meta( $user, MemberLibrary::CLAIM_PREFIX . $book->get_id(), true );
		$order    = wc_get_order( $order_id );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 0.0, (float) $order->get_total() );
		$this->assertSame( $user, (int) $order->get_customer_id() );
		$this->assertSame( MemberLibrary::CREATED_VIA, $order->get_created_via() );
		$this->assertNotEmpty( $order->get_meta( MemberLibrary::ORDER_META ) );

		// Claiming again doesn't create another order.
		$again = $lib->claim( $user, $book->get_id() );
		$this->assertSame( 'owned', $again['state'] );
		$this->assertCount( 1, wc_get_orders( array( 'customer_id' => $user, 'created_via' => MemberLibrary::CREATED_VIA, 'return' => 'ids' ) ) );

		// Our branded email is queued; WooCommerce's own emails are switched off for claims.
		global $wpdb;
		$queued = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \WitsValley\Members\Support\Db::table( 'notifications' ) . ' WHERE template_key = %s AND member_id = %d', 'book_claimed', (int) $paid['member']['id'] ) );
		$this->assertSame( 1, $queued );
		$sup = wvm( EmailSuppressor::class );
		$this->assertFalse( $sup->maybeDisable( true, $order ) );
		$this->assertFalse( $sup->maybeDisableClaim( true, $order ) );
		$this->assertTrue( $sup->maybeDisableClaim( true, new \WC_Order() ) );

		$list = $lib->forUser( $user );
		$this->assertSame( $book->get_id(), $list[0]['id'] );
		$this->assertSame( 'owned', $list[0]['state'] );
	}

	public function test_lower_plans_and_visitors_cannot_claim(): void {
		$book   = $this->book( '2' );
		$member = $this->member();
		wvm( SubscriptionService::class )->startFree( (int) $member['id'] );
		wvm( LevelResolver::class )->flush();
		$user = (int) $member['user_id'];
		$lib  = $this->lib();

		$this->assertTrue( $lib->isMember( $user ) );
		$this->assertSame( 'locked', $lib->stateFor( $user, $book )['state'] );
		try {
			$lib->claim( $user, $book->get_id() );
			$this->fail( 'Free member claimed a Premium book' );
		} catch ( DomainError $e ) {
			$this->assertStringContainsString( 'Premium', $e->getMessage() );
		}

		// "All members" includes the Free plan.
		$open = $this->book( '0', array(), true, 'Starter guide' );
		$this->assertSame( 'owned', $lib->claim( $user, $open->get_id() )['state'] );

		$this->expectException( DomainError::class );
		$lib->claim( 0, $open->get_id() );
	}

	public function test_storefront_swaps_add_to_cart_for_get_it_free(): void {
		$book = $this->book( '1' );
		$paid = $this->paidMember( 'basic' );
		$this->lib();
		$hooks = wvm( MemberBooks::class );

		wp_set_current_user( 0 );
		$this->assertTrue( $hooks->purchasable( true, $book ), 'Visitors can still buy it' );
		$this->assertSame( '<span>25,000</span>', $hooks->priceHtml( '<span>25,000</span>', $book ) );

		wp_set_current_user( (int) $paid['member']['user_id'] );
		$this->assertFalse( $hooks->purchasable( true, $book ), 'Members get it free instead' );
		$this->assertStringContainsString( 'Free with your membership', $hooks->priceHtml( '<span>25,000</span>', $book ) );
		$this->assertStringContainsString( 'Get it free', $hooks->loopButton( '<a>Add to cart</a>', $book ) );
	}
}
