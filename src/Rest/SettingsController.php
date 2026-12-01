<?php
declare( strict_types=1 );

namespace WitsValley\Members\Rest;

use WitsValley\Members\Domain\Audit\Audit;
use WitsValley\Members\Domain\Tools\ToolsService;
use WitsValley\Members\Install\Seeder;
use WitsValley\Members\Support\DomainError;
use WitsValley\Members\Support\Settings;

final class SettingsController extends Controller {

	public function __construct( private Settings $settings, private ToolsService $tools ) {}

	public function routes(): void {
		$cap = 'wvm_manage_settings';
		$this->route( 'GET', '/settings', fn() => array_combine( Settings::groups(), array_map( array( $this->settings, 'publicGroup' ), Settings::groups() ) ), $cap );
		$this->route( 'GET', '/settings/(?P<group>[a-z]+)', fn( $r ) => $this->settings->publicGroup( $this->group( $r ) ), $cap );
		$this->route(
			'PATCH',
			'/settings/(?P<group>[a-z]+)',
			function ( $r ) {
				$group = $this->group( $r );
				$body  = $this->body( $r );
				if ( 'branding' === $group ) {
					$body = self::cleanBranding( $body );
				}
				if ( 'kit' === $group ) {
					$body = self::cleanKit( $body );
				}
				if ( 'popup' === $group ) {
					$body = self::cleanPopup( $body );
				}
				if ( 'payments' === $group && array_key_exists( 'member_books', $body ) ) {
					$body['member_books'] = \WitsValley\Members\Domain\Library\MemberLibrary::cleanRule( $body['member_books'], false );
				}
				$diff = $this->settings->update( $group, $body );
				wvm( Audit::class )->log( 'settings.updated', 'settings', null, $diff['before'], $diff['after'], $group );
				if ( 'kit' === $group ) {
					delete_transient( 'wvm_kit_account' );
					delete_transient( 'wvm_kit_tags' );
				}
				if ( 'general' === $group ) {
					flush_rewrite_rules( false );
				}
				return $this->settings->publicGroup( $group );
			},
			$cap
		);
		$this->route( 'POST', '/tools/export', fn() => $this->tools->export(), $cap );
		$this->route( 'POST', '/tools/import', fn( $r ) => $this->tools->import( (array) ( $this->body( $r )['data'] ?? $this->body( $r ) ) ), $cap );
		$this->route( 'GET', '/tools/health', fn() => $this->tools->health(), array( 'any' => array( $cap, 'wvm_access' ) ) );
		$this->route( 'POST', '/tools/backup-now', fn() => $this->tools->backup(), $cap );
		$this->route(
			'POST',
			'/tools/create-pages',
			function () {
				Seeder::pages( true );
				wvm( Audit::class )->log( 'tools.pages_created', 'settings', null );
				return $this->settings->publicGroup( 'general' );
			},
			$cap
		);
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	private static function cleanBranding( array $b ): array {
		$errors = array();
		foreach ( array( 'primary_color', 'accent_color' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$hex = \WitsValley\Members\Support\Branding::hex( (string) $b[ $k ], '' );
				if ( '' === $hex ) {
					$errors[ $k ] = 'Use a hex colour like #0B4C25.';
				}
				$b[ $k ] = $hex;
			}
		}
		if ( isset( $b['font_source'] ) && ! in_array( $b['font_source'], \WitsValley\Members\Support\Branding::FONT_SOURCES, true ) ) {
			$errors['font_source'] = 'Unknown font source.';
		}
		foreach ( array( 'body_font', 'heading_font', 'adobe_kit_id' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = trim( (string) preg_replace( '/[^A-Za-z0-9 ,\-_"\']/', '', (string) $b[ $k ] ) );
			}
		}
		if ( isset( $b['custom_css_url'] ) ) {
			$b['custom_css_url'] = esc_url_raw( (string) $b['custom_css_url'], array( 'https' ) );
		}
		foreach ( array(
			'admin_fonts' => array( 'match', 'system' ),
			'dark_mode'   => array( 'auto', 'off' ),
		) as $k => $allowed ) {
			if ( isset( $b[ $k ] ) && ! in_array( $b[ $k ], $allowed, true ) ) {
				$errors[ $k ] = 'Invalid choice.';
			}
		}
		if ( $errors ) {
			throw DomainError::validation( $errors );
		}
		return $b;
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	private static function cleanKit( array $b ): array {
		// Managed by "Connect Kit webhooks" and the reconcile job, never by the form.
		foreach ( array( 'webhook_secret', 'webhook_ids', 'webhooks_connected_at', 'last_reconcile_at', 'last_reconcile_errors' ) as $k ) {
			unset( $b[ $k ] );
		}
		if ( isset( $b['marketing_tag'] ) ) {
			$tag = strtoupper( trim( (string) preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $b['marketing_tag'] ) ) );
			if ( '' !== $tag && ! str_starts_with( $tag, \WitsValley\Members\Domain\Kit\TagMap::PREFIX ) ) {
				throw DomainError::validation( array( 'marketing_tag' => 'The marketing tag must start with WV- so the plugin can manage it.' ) );
			}
			$b['marketing_tag'] = $tag;
		}
		return $b;
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	private static function cleanPopup( array $b ): array {
		$errors = array();
		foreach ( array( 'offer_tag', 'lead_tag' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$tag = strtoupper( trim( (string) preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $b[ $k ] ) ) );
				if ( '' !== $tag && ! str_starts_with( $tag, \WitsValley\Members\Domain\Kit\TagMap::PREFIX ) ) {
					$errors[ $k ] = 'Kit tags managed by the plugin must start with WV-.';
				}
				$b[ $k ] = $tag;
			}
		}
		if ( isset( $b['mode'] ) && ! in_array( $b['mode'], array( 'join', 'email', 'link' ), true ) ) {
			$errors['mode'] = 'Invalid choice.';
		}
		foreach ( array( 'image_url', 'book_url' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = esc_url_raw( trim( (string) $b[ $k ] ), array( 'https', 'http' ) );
			}
		}
		foreach ( array(
			'delay_seconds'  => array( 0, 600 ),
			'scroll_percent' => array( 0, 100 ),
			'min_pageviews'  => array( 1, 20 ),
			'dismiss_days'   => array( 0, 365 ),
		) as $k => [ $min, $max ] ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = min( $max, max( $min, (int) $b[ $k ] ) );
			}
		}
		foreach ( array( 'bullets', 'post_types', 'exclude_paths' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = array_values( array_filter( array_map( static fn( $v ) => sanitize_text_field( (string) $v ), (array) $b[ $k ] ) ) );
			}
		}
		if ( isset( $b['link_plan'] ) ) {
			$b['link_plan'] = sanitize_key( (string) $b['link_plan'] );
		}
		if ( isset( $b['post_types'] ) ) {
			$b['post_types'] = array_values( array_filter( array_map( 'sanitize_key', $b['post_types'] ) ) );
		}
		foreach ( array( 'eyebrow', 'headline', 'headline_b', 'button', 'email_button', 'link_button', 'note', 'success_title', 'upgrade_eyebrow', 'upgrade_headline', 'upgrade_button', 'upgrade_plan' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = sanitize_text_field( (string) $b[ $k ] );
			}
		}
		foreach ( array( 'body', 'success_body', 'email_success', 'upgrade_body' ) as $k ) {
			if ( isset( $b[ $k ] ) ) {
				$b[ $k ] = sanitize_textarea_field( (string) $b[ $k ] );
			}
		}
		if ( $errors ) {
			throw DomainError::validation( $errors );
		}
		return $b;
	}

	private function group( \WP_REST_Request $r ): string {
		$g = (string) $r['group'];
		if ( ! in_array( $g, Settings::groups(), true ) ) {
			throw DomainError::notFound( 'settings group' );
		}
		return $g;
	}
}
