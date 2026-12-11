<?php
/**
 * [2026-12-08] One small, dismissible request for a WordPress.org review.
 *
 * Shown only when all of these hold:
 *  - the review page is known: AICT_Woo_Review::URL (empty until the plugin is approved on
 *    WordPress.org; filter `aict_woo_review_url`). Empty = never shown;
 *  - the shop has had at least MIN_OK successful descriptions written through the plugin
 *    (product screen and bulk; counted in AICT_Woo_Descriptions::generate());
 *  - at least MIN_AGE since the plugin first ran on this site;
 *  - not snoozed ("Later" = SNOOZE) and not answered ("Rate now" or "Never");
 *  - on the plugin's own screens only (product edit / list, settings, drafts) and for a user
 *    who can manage WooCommerce (WordPress.org guideline 11: limited in scope, dismissible).
 * No feature depends on it, nothing is offered for a review (guideline 9), no star count is
 * asked for. State: the option aict_woo_review (installed, ok, snooze, done), per site.
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AICT_Woo_Review {

	/** Fill in once the plugin is live on WordPress.org: https://wordpress.org/support/plugin/aict-woo-descriptions/reviews/#new-post */
	const URL     = '';
	const OPT     = 'aict_woo_review';
	const ACTION  = 'aict_woo_review';
	const MIN_OK  = 5;
	const MIN_AGE = 3 * 86400;
	const SNOOZE  = 14 * 86400;

	public static function init(): void {
		add_action( 'admin_init', [ __CLASS__, 'ensure_installed' ] );
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle' ] );
		add_filter( 'allowed_redirect_hosts', [ __CLASS__, 'redirect_hosts' ] );
	}

	/* ---------------- pure logic (tests/php/ext_woo_review.php) ---------------- */

	/** A state array with every field, from whatever is stored. */
	public static function normalize( $s ): array {
		$s = is_array( $s ) ? $s : [];
		$done = (string) ( $s['done'] ?? '' );
		return [
			'installed' => max( 0, (int) ( $s['installed'] ?? 0 ) ),
			'ok'        => max( 0, (int) ( $s['ok'] ?? 0 ) ),
			'snooze'    => max( 0, (int) ( $s['snooze'] ?? 0 ) ),
			'done'      => in_array( $done, [ 'rated', 'never' ], true ) ? $done : '',
		];
	}

	/** Only an https URL is a review page. */
	public static function valid_url( string $url ): bool {
		return 1 === preg_match( '#^https://[a-z0-9.-]+\.[a-z]{2,}(/[^\s"<>]*)?$#i', $url );
	}

	public static function should_show( array $s, string $url, int $now ): bool {
		$s = self::normalize( $s );
		return self::valid_url( $url )
			&& '' === $s['done']
			&& $s['ok'] >= self::MIN_OK
			&& $s['installed'] > 0
			&& $now - $s['installed'] >= self::MIN_AGE
			&& $now >= $s['snooze'];
	}

	/** One more successful description; the first one also starts the clock if nothing did. */
	public static function note_success( array $s, int $now ): array {
		$s = self::normalize( $s );
		if ( 0 === $s['installed'] ) {
			$s['installed'] = $now;
		}
		$s['ok'] = min( $s['ok'] + 1, 1000000 );
		return $s;
	}

	/** rate / never: answered for good; later: asked again after SNOOZE. Anything else: unchanged. */
	public static function act( array $s, string $what, int $now ): array {
		$s = self::normalize( $s );
		if ( 'rate' === $what ) {
			$s['done'] = 'rated';
		} elseif ( 'never' === $what ) {
			$s['done'] = 'never';
		} elseif ( 'later' === $what ) {
			$s['snooze'] = $now + self::SNOOZE;
		}
		return $s;
	}

	/* ---------------- WordPress glue ---------------- */

	public static function url(): string {
		$u = (string) apply_filters( 'aict_woo_review_url', self::URL );
		return self::valid_url( $u ) ? $u : '';
	}

	public static function state(): array {
		return self::normalize( get_option( self::OPT, [] ) );
	}

	public static function save( array $s ): void {
		update_option( self::OPT, self::normalize( $s ), false );
	}

	/** The first admin request after install / update starts the 3-day clock. */
	public static function ensure_installed(): void {
		if ( false === get_option( self::OPT, false ) ) {
			add_option( self::OPT, self::normalize( [ 'installed' => time() ] ), '', false );
		}
	}

	/** Called after every successful description (product screen and bulk). */
	public static function record_success(): void {
		self::save( self::note_success( self::state(), time() ) );
	}

	/** The plugin's own screens: product edit and list, the settings page, the drafts page. */
	public static function on_plugin_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		return 'product' === $id || 'edit-product' === $id
			|| false !== strpos( $id, AICT_Woo_Descriptions::PAGE )
			|| false !== strpos( $id, 'aict-woo-drafts' );
	}

	public static function notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::on_plugin_screen() ) {
			return;
		}
		$url = self::url();
		if ( ! self::should_show( self::state(), $url, time() ) ) {
			return;
		}
		$link = static function ( string $what ): string {
			return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&do=' . $what ), self::ACTION );
		};
		echo '<div class="notice notice-info aict-woo-review"><p><strong>' . esc_html__( 'Enjoying AI Central Tools? Leave a review', 'aict-woo-descriptions' ) . '</strong><br>'
			. esc_html__( 'A short, honest review on WordPress.org helps other shop owners decide whether the plugin fits them.', 'aict-woo-descriptions' ) . '</p><p>'
			. '<a class="button button-primary" href="' . esc_url( $link( 'rate' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Rate now', 'aict-woo-descriptions' ) . '</a> '
			. '<a class="button" href="' . esc_url( $link( 'later' ) ) . '">' . esc_html__( 'Later', 'aict-woo-descriptions' ) . '</a> '
			. '<a class="button-link" href="' . esc_url( $link( 'never' ) ) . '">' . esc_html__( 'Never', 'aict-woo-descriptions' ) . '</a>'
			. '</p></div>';
	}

	/** admin-post: record the answer; "Rate now" then goes to the review page, the others back. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot edit products.', 'aict-woo-descriptions' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$what = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		self::save( self::act( self::state(), $what, time() ) );
		$url = self::url();
		if ( 'rate' === $what && '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=' . AICT_Woo_Descriptions::PAGE ) );
		exit;
	}

	/** wp_safe_redirect may go to the review page's host (and only after "Rate now"). */
	public static function redirect_hosts( $hosts ) {
		$host = (string) wp_parse_url( self::url(), PHP_URL_HOST );
		if ( '' !== $host && is_array( $hosts ) ) {
			$hosts[] = $host;
		}
		return $hosts;
	}
}
