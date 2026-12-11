<?php
/**
 * Plugin Name:       AI Central Tools – Product Descriptions for WooCommerce
 * Plugin URI:        https://aicentraltools.com/api/
 * Description:       Product descriptions from your own product data, with a before/after preview, Undo, bulk drafts in the background, your brand voice, and translation into your shop's other languages with WPML or Polylang. Uses your AI Central Tools API key.
 * Version:           2.0.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            AI Central Tools
 * Author URI:        https://aicentraltools.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       aict-woo-descriptions
 * Domain Path:       /languages
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AICT_WOO_VERSION', '2.0.2' );
define( 'AICT_WOO_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-aict-woo-core.php';
require_once __DIR__ . '/includes/class-aict-woo-bulk.php';
require_once __DIR__ . '/includes/class-aict-woo-history.php';
require_once __DIR__ . '/includes/class-aict-woo-translate.php';
require_once __DIR__ . '/includes/class-aict-desc-score.php'; // [2.0.1] the site's quality scorer, byte copy
require_once __DIR__ . '/includes/class-aict-woo-review.php'; // [2026-12-08] review request (inert while its URL is empty)

final class AICT_Woo_Descriptions {

	const OPT_KEY   = 'aict_woo_api_key';
	const OPT_LANG  = 'aict_woo_language';
	const OPT_META  = 'aict_woo_write_meta';
	const OPT_BASE  = 'aict_woo_api_base'; // only for staging tests; empty = production
	const ACCOUNT   = 'aict_woo_account';  // [1.2.0] transient: the last GET /api/me answer (plan, descriptions, credits)
	const OPT_TONE  = 'aict_woo_tone';     // [2.0.0] one of AICT_Woo_Core::TONES or ''
	const OPT_VOICE = 'aict_woo_voice';    // [2.0.0] free-text brand voice, ≤ AICT_Woo_Core::VOICE_MAX
	const OPT_AUTO  = 'aict_woo_auto_apply'; // [2.0.0] '1' = bulk drafts without a [verify] mark are applied at once
	const NONCE     = 'aict_woo_generate';
	const PAGE      = 'aict-woo-descriptions';

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'load_textdomain' ] );
		add_action( 'admin_menu', [ __CLASS__, 'menu' ], 60 );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'add_meta_boxes_product', [ __CLASS__, 'meta_box' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
		add_action( 'wp_ajax_aict_woo_generate', [ __CLASS__, 'ajax_generate' ] );
		add_action( 'save_post_product', [ __CLASS__, 'save_meta' ], 20, 2 );
		add_action( 'pre_post_update', [ 'AICT_Woo_History', 'before_update' ], 10, 2 );
		add_action( 'wp_ajax_aict_woo_restore', [ __CLASS__, 'ajax_restore' ] );
		add_action( 'wp_ajax_aict_woo_translate', [ __CLASS__, 'ajax_translate' ] );
		add_action( 'admin_post_aict_woo_check_account', [ __CLASS__, 'check_account_action' ] );
		add_action( 'update_option_' . self::OPT_KEY, [ __CLASS__, 'key_saved' ], 10, 2 );
		add_action( 'add_option_' . self::OPT_KEY, [ __CLASS__, 'key_added' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ __CLASS__, 'action_links' ] );
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'aict-woo-descriptions', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	public static function api_base(): string {
		$b = (string) get_option( self::OPT_BASE, '' );
		return ( '' !== $b && 0 === strpos( $b, 'https://' ) ) ? $b : AICT_Woo_Core::API_BASE;
	}

	/** [1.1.1] Yoast SEO or Rank Math is active: the only places a meta description is saved to. */
	public static function seo_plugin_active(): bool {
		return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' );
	}

	/**
	 * [1.1.1] Write (and pay for) a meta description only when the setting is on AND an SEO
	 * plugin will store it. Before, the second paid call ran without one and its text was
	 * thrown away on Update.
	 */
	public static function writes_meta(): bool {
		return '1' === (string) get_option( self::OPT_META, '1' ) && self::seo_plugin_active();
	}

	/** [2.0.0] The brand voice line for the prompt ('' when none is set). */
	public static function voice(): string {
		return AICT_Woo_Core::voice_line( (string) get_option( self::OPT_TONE, '' ), (string) get_option( self::OPT_VOICE, '' ) );
	}

	/** [2.0.0] Bulk drafts (and translations) without a [verify] mark are applied without review. */
	public static function auto_apply(): bool {
		return '1' === (string) get_option( self::OPT_AUTO, '0' );
	}

	public static function language(): string {
		$l = (string) get_option( self::OPT_LANG, '' );
		return in_array( $l, AICT_Woo_Core::LANGS, true ) ? $l : AICT_Woo_Core::lang_from_locale( get_locale() );
	}

	/* ---------------------------------------------------------------- */
	/* Settings                                                          */
	/* ---------------------------------------------------------------- */

	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'AI Central Tools', 'aict-woo-descriptions' ), __( 'AI Central Tools', 'aict-woo-descriptions' ), 'manage_woocommerce', self::PAGE, [ __CLASS__, 'settings_page' ] );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'aict-woo-descriptions' ) . '</a>' );
		return $links;
	}

	public static function register_settings(): void {
		register_setting( self::PAGE, self::OPT_KEY, [
			'type'              => 'string',
			'sanitize_callback' => [ __CLASS__, 'sanitize_key' ],
			'show_in_rest'      => false,
		] );
		register_setting( self::PAGE, self::OPT_LANG, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $v ) { return in_array( $v, AICT_Woo_Core::LANGS, true ) ? $v : ''; },
		] );
		register_setting( self::PAGE, self::OPT_META, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $v ) { return '1' === (string) $v ? '1' : '0'; },
		] );
		register_setting( self::PAGE, self::OPT_TONE, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $v ) { return in_array( $v, AICT_Woo_Core::TONES, true ) ? $v : ''; },
		] );
		register_setting( self::PAGE, self::OPT_VOICE, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $v ) { return mb_substr( sanitize_textarea_field( (string) $v ), 0, AICT_Woo_Core::VOICE_MAX ); },
		] );
		register_setting( self::PAGE, self::OPT_AUTO, [
			'type'              => 'string',
			'sanitize_callback' => static function ( $v ) { return '1' === (string) $v ? '1' : '0'; },
		] );
	}

	/** An empty field keeps the stored key; "-" removes it; anything else must look like a key. */
	public static function sanitize_key( $v ): string {
		$v   = trim( (string) $v );
		$old = (string) get_option( self::OPT_KEY, '' );
		if ( '' === $v ) {
			return $old;
		}
		if ( '-' === $v ) {
			return '';
		}
		if ( ! AICT_Woo_Core::valid_key( $v ) ) {
			add_settings_error( self::OPT_KEY, 'bad_key', __( 'That does not look like an AI Central Tools API key (it starts with aict_).', 'aict-woo-descriptions' ) );
			return $old;
		}
		return $v;
	}

	public static function settings_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$key  = (string) get_option( self::OPT_KEY, '' );
		$lang = (string) get_option( self::OPT_LANG, '' );
		echo '<div class="wrap"><h1>' . esc_html__( 'AI Central Tools – Product Descriptions', 'aict-woo-descriptions' ) . '</h1>';
		settings_errors( self::OPT_KEY );
		echo '<p>' . wp_kses_post( sprintf(
			/* translators: %s: link to the API keys page */
			__( 'Create an API key in your AI Central Tools account at %s and paste it here. The key works with the Pro plan (credits per run) or, when description packs are on sale, with a description pack (one description per product, meta description included). A failed run costs nothing.', 'aict-woo-descriptions' ),
			'<a href="https://aicentraltools.com/account/?utm_source=woo-plugin&utm_medium=plugin#api-keys" target="_blank" rel="noopener">aicentraltools.com/account</a>'
		) ) . '</p>';
		if ( '' !== $key ) {
			self::account_box();
		}
		echo '<form method="post" action="options.php">';
		settings_fields( self::PAGE );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="aict-woo-key">' . esc_html__( 'API key', 'aict-woo-descriptions' ) . '</label></th><td>'
			. '<input type="password" id="aict-woo-key" name="' . esc_attr( self::OPT_KEY ) . '" value="" class="regular-text" autocomplete="off" placeholder="' . esc_attr( '' !== $key ? AICT_Woo_Core::mask_key( $key ) : 'aict_…' ) . '">'
			. '<p class="description">' . esc_html__( 'Leave empty to keep the saved key. Enter - to remove it.', 'aict-woo-descriptions' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="aict-woo-lang">' . esc_html__( 'Language', 'aict-woo-descriptions' ) . '</label></th><td><select id="aict-woo-lang" name="' . esc_attr( self::OPT_LANG ) . '">'
			. '<option value="">' . esc_html__( 'Same as the site', 'aict-woo-descriptions' ) . '</option>';
		foreach ( AICT_Woo_Core::LANG_NAMES as $code => $name ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $lang, $code, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Meta description', 'aict-woo-descriptions' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( self::OPT_META ) . '" value="1"' . checked( get_option( self::OPT_META, '1' ), '1', false ) . '> '
			. esc_html__( 'Also write a meta description. It is saved to Yoast SEO or Rank Math when you update the product. With a description pack it is part of the same description; on the Pro plan it is one more run.', 'aict-woo-descriptions' ) . '</label>'
			. ( self::seo_plugin_active() ? '' : '<p class="description">' . esc_html__( 'Neither Yoast SEO nor Rank Math is active, so no meta description is written and no credit is spent on it.', 'aict-woo-descriptions' ) . '</p>' )
			. '</td></tr>';
		$tone  = (string) get_option( self::OPT_TONE, '' );
		$tones = [
			'friendly'     => __( 'Friendly', 'aict-woo-descriptions' ),
			'professional' => __( 'Professional', 'aict-woo-descriptions' ),
			'premium'      => __( 'Premium', 'aict-woo-descriptions' ),
			'playful'      => __( 'Playful', 'aict-woo-descriptions' ),
			'technical'    => __( 'Technical', 'aict-woo-descriptions' ),
			'plain'        => __( 'Plain and short', 'aict-woo-descriptions' ),
		];
		echo '<tr><th scope="row"><label for="aict-woo-tone">' . esc_html__( 'Tone', 'aict-woo-descriptions' ) . '</label></th><td><select id="aict-woo-tone" name="' . esc_attr( self::OPT_TONE ) . '"><option value="">' . esc_html__( 'No preference', 'aict-woo-descriptions' ) . '</option>';
		foreach ( $tones as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $tone, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="aict-woo-voice">' . esc_html__( 'Brand voice', 'aict-woo-descriptions' ) . '</label></th><td>'
			. '<textarea id="aict-woo-voice" name="' . esc_attr( self::OPT_VOICE ) . '" rows="3" class="large-text" maxlength="' . esc_attr( (string) AICT_Woo_Core::VOICE_MAX ) . '">' . esc_textarea( (string) get_option( self::OPT_VOICE, '' ) ) . '</textarea>'
			. '<p class="description">' . esc_html__( 'How your shop talks, in a sentence or two, for example: "A family bakery. Warm, plain words, no superlatives, address the customer informally." It is saved once and used for every description. It changes the wording, never the facts.', 'aict-woo-descriptions' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Bulk results', 'aict-woo-descriptions' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( self::OPT_AUTO ) . '" value="1"' . checked( self::auto_apply(), true, false ) . '> '
			. esc_html__( 'Apply automatically: put descriptions and translations from bulk runs live without the review step. A text with a [verify: …] mark still waits for you, and every replaced text is kept for Undo.', 'aict-woo-descriptions' ) . '</label></td></tr>';
		if ( '' !== AICT_Woo_Translate::provider() ) {
			/* translators: %s: WPML or Polylang */
			echo '<tr><th scope="row">' . esc_html__( 'Translations', 'aict-woo-descriptions' ) . '</th><td><p>' . esc_html( sprintf( __( '%s is active: product descriptions can be translated into your shop\'s other languages from the product screen or with a bulk action. Each language is one API call (credits on the Pro plan).', 'aict-woo-descriptions' ), self::provider_label() ) ) . '</p></td></tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form></div>';
	}

	public static function provider_label(): string {
		return AICT_Woo_Translate::provider_name();
	}

	/* ---------------------------------------------------------------- */
	/* [1.2.0] Account status (GET /api/me)                              */
	/* ---------------------------------------------------------------- */

	/** Ask the API what the saved key may do; the answer is kept for 10 minutes. */
	public static function refresh_account(): array {
		$key = (string) get_option( self::OPT_KEY, '' );
		if ( '' === $key ) {
			delete_transient( self::ACCOUNT );
			return [];
		}
		$r = wp_remote_get( AICT_Woo_Core::me_url( self::api_base() ), [
			'timeout' => 15,
			'headers' => [
				'Authorization' => 'Bearer ' . $key,
				'User-Agent'    => 'aict-woo-descriptions/' . AICT_WOO_VERSION . '; WordPress',
			],
		] );
		$me = is_wp_error( $r )
			? AICT_Woo_Core::parse_me( 0, '' )
			: AICT_Woo_Core::parse_me( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
		set_transient( self::ACCOUNT, $me, 10 * MINUTE_IN_SECONDS );
		return $me;
	}

	/** A new key was saved: check it once (the shop owner just clicked Save Changes). */
	public static function key_saved( $old, $new ): void {
		if ( (string) $old !== (string) $new ) {
			self::refresh_account();
		}
	}

	public static function key_added( $option, $value ): void {
		self::refresh_account();
	}

	/** The "Check my account" button (admin-post). */
	public static function check_account_action(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot edit products.', 'aict-woo-descriptions' ), 403 );
		}
		check_admin_referer( 'aict_woo_check_account' );
		self::refresh_account();
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/** What the saved key may do now, from the last check; and the button to check again. */
	public static function account_box(): void {
		$me = get_transient( self::ACCOUNT );
		echo '<div class="notice notice-info inline"><p>';
		if ( is_array( $me ) && ! empty( $me['ok'] ) ) {
			echo esc_html( implode( ' · ', array_filter( [
				'' !== $me['plan'] ? sprintf( /* translators: %s: plan name, e.g. Pro or Free */ __( 'Plan: %s', 'aict-woo-descriptions' ), ucfirst( $me['plan'] ) ) : '',
				/* translators: %d: descriptions left in the account's description packs */
				sprintf( __( 'Descriptions left in your packs: %d', 'aict-woo-descriptions' ), (int) $me['desc_rows'] ),
				/* translators: %d: credits left in the AI Central Tools account */
				$me['api_plan'] ? sprintf( __( 'Credits left: %d', 'aict-woo-descriptions' ), (int) $me['credits'] ) : '',
			] ) ) );
			if ( ! $me['api_plan'] && (int) $me['desc_rows'] <= 0 ) {
				echo '<br>' . esc_html( self::error_text( [ 'error' => 'pack_required', 'message' => '' ] ) );
			}
		} elseif ( is_array( $me ) && ! empty( $me['error'] ) ) {
			echo esc_html( self::error_text( [ 'error' => (string) $me['error'], 'message' => '' ] ) );
		}
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'aict_woo_check_account' );
		echo '<input type="hidden" name="action" value="aict_woo_check_account">';
		submit_button( __( 'Check my account', 'aict-woo-descriptions' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/* ---------------------------------------------------------------- */
	/* Product screen                                                    */
	/* ---------------------------------------------------------------- */

	public static function meta_box(): void {
		add_meta_box( 'aict-woo-box', __( 'AI Central Tools', 'aict-woo-descriptions' ), [ __CLASS__, 'render_box' ], 'product', 'side', 'high' );
	}

	public static function render_box( $post ): void {
		if ( '' === (string) get_option( self::OPT_KEY, '' ) ) {
			echo '<p>' . wp_kses_post( sprintf(
				/* translators: %s: settings page URL */
				__( 'Add your API key in <a href="%s">WooCommerce → AI Central Tools</a> first.', 'aict-woo-descriptions' ),
				esc_url( admin_url( 'admin.php?page=' . self::PAGE ) )
			) ) . '</p>';
			return;
		}
		wp_nonce_field( 'aict_woo_save_' . $post->ID, 'aict_woo_save_nonce' );
		if ( is_array( get_post_meta( $post->ID, AICT_Woo_Bulk::META_DRAFT, true ) ) ) {
			echo '<p><a href="' . esc_url( AICT_Woo_Bulk::review_url() ) . '">' . esc_html__( 'A bulk draft for this product is waiting for review.', 'aict-woo-descriptions' ) . '</a></p>';
		}
		echo '<p><button type="button" class="button button-primary" id="aict-woo-generate">' . esc_html__( 'Generate description (AI Central Tools)', 'aict-woo-descriptions' ) . '</button></p>'
			. '<p class="description">' . esc_html__( 'Uses the product name, categories, attributes and short description. You see the new text next to the current one first; Apply puts it into the editor, and nothing is saved until you click Update.', 'aict-woo-descriptions' ) . '</p>'
			. '<p id="aict-woo-status" role="status" aria-live="polite"></p>'
			. '<input type="hidden" name="aict_woo_applied" id="aict-woo-applied" value="">';
		if ( self::writes_meta() ) {
			echo '<p><label for="aict-woo-meta"><strong>' . esc_html__( 'Meta description', 'aict-woo-descriptions' ) . '</strong></label>'
				. '<textarea id="aict-woo-meta" name="aict_woo_meta" rows="4" style="width:100%" maxlength="320"></textarea></p>';
		}
		self::render_history( (int) $post->ID );
		self::render_translations( (int) $post->ID );
		// The preview dialog, filled by assets/aict-woo.js.
		echo '<dialog id="aict-woo-dialog" class="aict-woo-dialog" aria-labelledby="aict-woo-dialog-title">'
			. '<h2 id="aict-woo-dialog-title">' . esc_html__( 'Preview: now and after Apply', 'aict-woo-descriptions' ) . '</h2>'
			. '<div class="aict-woo-compare"><div><strong>' . esc_html__( 'Now', 'aict-woo-descriptions' ) . '</strong><div class="aict-woo-pane" id="aict-woo-before"></div></div>'
			. '<div><strong>' . esc_html__( 'After Apply', 'aict-woo-descriptions' ) . '</strong><div class="aict-woo-pane" id="aict-woo-after"></div></div></div>'
			. '<p id="aict-woo-dialog-meta" class="description"></p><p id="aict-woo-dialog-missing" class="description"></p>'
			. '<div id="aict-woo-dialog-score" class="description"></div>' // [2.0.1] quality score + hints
			. '<p class="aict-woo-actions"><button type="button" class="button button-primary" id="aict-woo-apply">' . esc_html__( 'Apply', 'aict-woo-descriptions' ) . '</button> '
			. '<button type="button" class="button" id="aict-woo-cancel">' . esc_html__( 'Discard', 'aict-woo-descriptions' ) . '</button></p></dialog>';
	}

	/** [2.0.0] Earlier descriptions of this product, each with Restore. */
	public static function render_history( int $id ): void {
		$h = AICT_Woo_History::get( $id );
		if ( ! $h ) {
			return;
		}
		echo '<details class="aict-woo-history"><summary>' . esc_html__( 'Earlier descriptions (Undo)', 'aict-woo-descriptions' ) . '</summary><ul>';
		foreach ( $h as $i => $e ) {
			echo '<li><span class="description">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $e['t'] ?? 0 ) ) . ', ' . AICT_Woo_History::src_label( (string) ( $e['src'] ?? '' ) ) ) . '</span><br>'
				. esc_html( '' !== trim( (string) $e['html'] ) ? AICT_Woo_Core::excerpt( (string) $e['html'] ) : __( '(empty)', 'aict-woo-descriptions' ) ) . '<br>'
				. '<button type="button" class="button button-small aict-woo-restore" data-index="' . esc_attr( (string) $i ) . '">' . esc_html__( 'Restore', 'aict-woo-descriptions' ) . '</button></li>';
		}
		echo '</ul></details>';
	}

	/** [2.0.0] WPML / Polylang: translate this original's saved description into the other languages. */
	public static function render_translations( int $id ): void {
		if ( '' === AICT_Woo_Translate::provider() ) {
			return;
		}
		echo '<div class="aict-woo-translate"><p><strong>' . esc_html__( 'Translations', 'aict-woo-descriptions' ) . '</strong></p>';
		$targets = AICT_Woo_Translate::targets( $id );
		if ( ! $targets ) {
			/* translators: %s: WPML or Polylang */
			echo '<p class="description">' . esc_html( sprintf( __( 'Translate from the original product (the one in your default language in %s).', 'aict-woo-descriptions' ), self::provider_label() ) ) . '</p></div>';
			return;
		}
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Languages', 'aict-woo-descriptions' ) . '</legend>';
		foreach ( $targets as $lang => $t ) {
			$why = '' === $t['api'] ? __( 'not available', 'aict-woo-descriptions' )
				: ( $t['target'] ? __( 'translation exists: the new text waits as a draft', 'aict-woo-descriptions' )
					: ( $t['creatable'] ? __( 'no translation yet: a draft product is created', 'aict-woo-descriptions' )
						: __( 'no translation yet: create it in your translation plugin first', 'aict-woo-descriptions' ) ) );
			$off = '' === $t['api'] || ( ! $t['target'] && ! $t['creatable'] );
			echo '<label style="display:block"><input type="checkbox" class="aict-woo-lang" value="' . esc_attr( (string) $lang ) . '"' . ( $off ? ' disabled' : ' checked' ) . '> '
				. esc_html( $t['name'] ) . ' <span class="description">(' . esc_html( $why ) . ')</span></label>';
		}
		echo '</fieldset><p><button type="button" class="button" id="aict-woo-translate">' . esc_html__( 'Translate the description to these languages', 'aict-woo-descriptions' ) . '</button></p>'
			. '<p class="description">' . esc_html__( 'Translates the saved description, name and short description: click Update first. One API call per language, in the background; results appear under WooCommerce → AI description drafts.', 'aict-woo-descriptions' ) . '</p>'
			. '<p id="aict-woo-translate-status" role="status" aria-live="polite"></p></div>';
	}

	public static function assets( string $hook ): void {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style( 'aict-woo', plugins_url( 'assets/aict-woo.css', __FILE__ ), [], AICT_WOO_VERSION );
		wp_enqueue_script( 'aict-woo', plugins_url( 'assets/aict-woo.js', __FILE__ ), [], AICT_WOO_VERSION, true );
		wp_localize_script( 'aict-woo', 'AICT_WOO', [
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( self::NONCE ),
			'str'   => [
				'working'   => __( 'Writing… this takes 5–20 seconds.', 'aict-woo-descriptions' ),
				'done'      => __( 'Done. Check the text, then click Update to save.', 'aict-woo-descriptions' ),
				'applied'   => __( 'Applied in the editor. Click Update to save; the current text is kept for Undo.', 'aict-woo-descriptions' ),
				'undo'      => __( 'Undo', 'aict-woo-descriptions' ),
				'undone'    => __( 'The earlier text is back in the editor.', 'aict-woo-descriptions' ),
				'discarded' => __( 'Discarded. Nothing changed.', 'aict-woo-descriptions' ),
				'empty'     => __( '(empty)', 'aict-woo-descriptions' ),
				'restore'   => __( 'Put this earlier description back now? The current one is kept, so you can undo this too.', 'aict-woo-descriptions' ),
				'restored'  => __( 'Restored and saved.', 'aict-woo-descriptions' ),
				'queued'    => __( 'Queued. The translations are written in the background; see WooCommerce → AI description drafts.', 'aict-woo-descriptions' ),
				'nolang'    => __( 'Pick at least one language.', 'aict-woo-descriptions' ),
				/* translators: %d: credits left in the AI Central Tools account */
				'left'      => __( 'Credits left: %d', 'aict-woo-descriptions' ),
				/* translators: %d: descriptions left in the account's description packs */
				'rows'      => __( 'Descriptions left in your packs: %d', 'aict-woo-descriptions' ),
				'failed'    => __( 'Could not generate the description.', 'aict-woo-descriptions' ),
			],
		] );
	}

	/** The product facts the input is built from. */
	public static function product_facts( int $post_id, array $override = [] ): array {
		$p     = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$facts = [ 'name' => get_the_title( $post_id ), 'short' => '', 'attributes' => [], 'categories' => [] ];
		if ( $p ) {
			$facts['name']  = $p->get_name();
			$facts['short'] = $p->get_short_description();
			foreach ( $p->get_attributes() as $attr ) {
				if ( is_object( $attr ) && method_exists( $attr, 'get_name' ) ) {
					$label = wc_attribute_label( $attr->get_name() );
					$vals  = $attr->is_taxonomy() ? wc_get_product_terms( $post_id, $attr->get_name(), [ 'fields' => 'names' ] ) : $attr->get_options();
					$facts['attributes'][ $label ] = array_map( 'strval', (array) $vals );
				}
			}
			$facts['categories'] = wp_get_post_terms( $post_id, 'product_cat', [ 'fields' => 'names' ] );
			if ( is_wp_error( $facts['categories'] ) ) {
				$facts['categories'] = [];
			}
		}
		foreach ( [ 'name', 'short' ] as $k ) { // unsaved edits from the screen win
			if ( isset( $override[ $k ] ) && '' !== trim( (string) $override[ $k ] ) ) {
				$facts[ $k ] = (string) $override[ $k ];
			}
		}
		return $facts;
	}

	/** One paid API call. */
	public static function call( string $slug, string $input, array $extra = [] ): array {
		$r = wp_remote_post( AICT_Woo_Core::run_url( $slug, self::api_base() ), [
			'timeout' => 60,
			'headers' => [
				'Authorization' => 'Bearer ' . (string) get_option( self::OPT_KEY, '' ),
				'Content-Type'  => 'application/json',
				'User-Agent'    => 'aict-woo-descriptions/' . AICT_WOO_VERSION . '; WordPress',
			],
			'body'    => AICT_Woo_Core::body( $input, self::language(), $extra ),
		] );
		if ( is_wp_error( $r ) ) {
			return AICT_Woo_Core::parse_reply( 0, '' );
		}
		return AICT_Woo_Core::parse_reply( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	public static function error_text( array $r ): string {
		switch ( $r['error'] ) {
			case 'missing_api_key':
			case 'invalid_api_key':
				return __( 'The API key is missing, wrong or revoked. Check it in WooCommerce → AI Central Tools.', 'aict-woo-descriptions' );
			case 'plan_required':
				return __( 'The API needs a Pro plan or higher on aicentraltools.com.', 'aict-woo-descriptions' );
			case 'pack_required':
				return __( 'This account has no descriptions left. Buy a description pack (or the Pro plan) at aicentraltools.com.', 'aict-woo-descriptions' );
			case 'insufficient_credits':
				return __( 'Not enough credits in your AI Central Tools account. Buy a credit pack at aicentraltools.com/pricing/.', 'aict-woo-descriptions' );
			case 'rate_limited':
				return __( 'Too many requests. Wait a minute and try again.', 'aict-woo-descriptions' );
			case 'network_error':
				return __( 'Could not reach aicentraltools.com. Try again.', 'aict-woo-descriptions' );
			case 'http_404':
			case 'rest_no_route':
				return __( 'The AI Central Tools API is not available right now.', 'aict-woo-descriptions' );
			case 'not_original':
				return __( 'Only the original product (in the default language) is translated.', 'aict-woo-descriptions' );
			case 'create_translation_first':
				return __( 'This product type gets no automatic translation draft. Create the translation in your translation plugin first, then translate again.', 'aict-woo-descriptions' );
			case 'no_description':
				return __( 'The product has no saved description to translate.', 'aict-woo-descriptions' );
			case 'unsupported_language':
				return __( 'AI Central Tools does not write this language.', 'aict-woo-descriptions' );
			case 'no_multilingual':
				return __( 'WPML or Polylang is not active (or products are not set as translatable).', 'aict-woo-descriptions' );
			case 'create_failed':
				return __( 'The translated product could not be created.', 'aict-woo-descriptions' );
			case 'language_mismatch':
			case 'run_failed':
				return __( 'The text came back empty or in another language. Nothing was charged; try again.', 'aict-woo-descriptions' );
		}
		return '' !== $r['message'] ? $r['message'] : __( 'Could not generate the description.', 'aict-woo-descriptions' );
	}

	public static function ajax_generate(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || 'product' !== get_post_type( $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You cannot edit this product.', 'aict-woo-descriptions' ) ], 403 );
		}
		if ( '' === (string) get_option( self::OPT_KEY, '' ) ) {
			wp_send_json_error( [ 'message' => self::error_text( [ 'error' => 'missing_api_key', 'message' => '' ] ) ], 400 );
		}
		$override = [
			'name'  => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'short' => isset( $_POST['short'] ) ? sanitize_textarea_field( wp_unslash( $_POST['short'] ) ) : '',
		];
		$r = self::generate( self::product_facts( $post_id, $override ) );
		if ( ! $r['ok'] ) {
			wp_send_json_error( [ 'message' => $r['message'], 'error' => $r['error'] ], 'no_name' === $r['error'] ? 400 : 502 );
		}
		wp_send_json_success( [
			'html'    => $r['html'],
			'meta'    => $r['meta'],
			'credits' => $r['credits'],
			'rows'    => $r['rows'],
			'missing' => $r['missing'],
			'quality' => $r['quality'] ?? null, // [2.0.1]
		] );
	}

	/** The fingerprint of what a description for these facts is written from (1.1.0). */
	public static function fingerprint_for( array $facts ): string {
		$lang = self::language();
		return AICT_Woo_Core::fingerprint( AICT_Woo_Core::build_input( $facts, AICT_Woo_Core::lang_name( $lang ), self::voice() ), $lang, self::writes_meta() );
	}

	/**
	 * Description (+ meta when on) for these product facts: the paid API, one or two calls.
	 * Shared by the product screen button and the bulk queue (1.1.0). Writes nothing.
	 *
	 * [1.2.0] With the meta description on, the description call also sends `meta_input`. An
	 * account paying with a description pack gets the meta description back in the same reply
	 * (`meta_output`, one description = one product, meta included) and no second call is made;
	 * on the Pro plan the API ignores it and the meta description is its own run, as before.
	 *
	 * @return array ok, error, message, html, meta, credits, rows, missing, verify, fp
	 */
	public static function generate( array $facts ): array {
		$out = [ 'ok' => false, 'error' => '', 'message' => '', 'html' => '', 'meta' => '', 'credits' => null, 'rows' => null, 'missing' => '', 'verify' => false, 'fp' => '' ];
		if ( '' === trim( (string) $facts['name'] ) ) {
			return [ 'error' => 'no_name', 'message' => __( 'Give the product a name first.', 'aict-woo-descriptions' ) ] + $out;
		}
		$lang = self::language();
		$meta_in = self::writes_meta() ? AICT_Woo_Core::meta_input( $facts, AICT_Woo_Core::lang_name( $lang ) ) : '';
		$desc    = self::call( AICT_Woo_Core::TOOL_DESC, AICT_Woo_Core::build_input( $facts, AICT_Woo_Core::lang_name( $lang ), self::voice() ), '' !== $meta_in ? [ 'meta_input' => $meta_in ] : [] );
		if ( ! $desc['ok'] ) {
			return [ 'error' => $desc['error'], 'message' => self::error_text( $desc ), 'api_message' => (string) $desc['message'] ] + $out;
		}
		if ( isset( $desc['description'] ) ) {
			// [1.1.1] The API's own publishable text and missing facts, when the reply has them.
			list( $body_md, $missing ) = AICT_Woo_Core::split_missing( (string) $desc['description'] );
			if ( '' !== (string) ( $desc['missing_facts'] ?? '' ) ) {
				$missing = (string) $desc['missing_facts'];
			}
		} else {
			list( $body_md, $missing ) = AICT_Woo_Core::split_missing( AICT_Woo_Core::description_only( (string) $desc['output'] ) );
		}
		$out['ok']      = true;
		$out['html']    = wp_kses_post( AICT_Woo_Core::md_to_html( $body_md ) );
		$out['credits'] = $desc['credits_remaining'];
		$out['rows']    = $desc['rows_remaining'] ?? null;
		$out['missing'] = $missing;
		$out['verify']  = AICT_Woo_Core::has_verify_marker( $body_md );
		$out['fp']      = self::fingerprint_for( $facts );
		if ( isset( $desc['meta_output'] ) ) {
			// [1.2.0] Paid with a description pack: the meta description came with the description.
			$out['meta'] = '' !== $meta_in ? AICT_Woo_Core::meta_from_output( (string) $desc['meta_output'] ) : '';
		} elseif ( '' !== $meta_in ) {
			$meta = self::call( AICT_Woo_Core::TOOL_META, $meta_in, [ 'num_variations' => '1' ] );
			if ( $meta['ok'] ) {
				$out['meta']    = AICT_Woo_Core::meta_from_output( $meta['output'] );
				$out['credits'] = $meta['credits_remaining'];
			}
		}
		$out['quality'] = self::quality( $facts, (string) $out['html'], (string) $out['meta'], $lang ); // [2.0.1]
		if ( class_exists( 'AICT_Woo_Review', false ) ) {
			AICT_Woo_Review::record_success(); // [2026-12-08] counts toward the review request, nothing else
		}
		return $out;
	}

	/**
	 * [2.0.1] Quality score of the new description: AICT_Desc_Score (the same deterministic
	 * checks as on aicentraltools.com, no API call, no credit): length, product name, the
	 * product's attributes, placeholders, leftover markdown, meta description length,
	 * claims the product data does not support, paragraphs. Shown in the preview as the
	 * score with up to three hints, never as a bare number.
	 *
	 * @return array score (int|null), label, hints (sentences)
	 */
	public static function quality( array $facts, string $html, string $meta, string $lang ): array {
		if ( ! class_exists( 'AICT_Desc_Score', false ) || '' === trim( $html ) ) {
			return [ 'score' => null, 'label' => '', 'hints' => [] ];
		}
		$lines = [];
		if ( '' !== trim( (string) ( $facts['short'] ?? '' ) ) ) {
			$lines[] = wp_strip_all_tags( (string) $facts['short'] );
		}
		foreach ( (array) ( $facts['attributes'] ?? [] ) as $label => $vals ) {
			$lines[] = $label . ': ' . implode( ', ', (array) $vals );
		}
		$r     = AICT_Desc_Score::score( [
			'text'  => $html,
			'name'  => (string) ( $facts['name'] ?? '' ),
			'facts' => implode( "\n", $lines ),
			'lang'  => $lang,
			'meta'  => '' !== trim( $meta ) ? $meta : null,
		] );
		$hints = [];
		foreach ( $r['hints'] as $h ) {
			$t = self::hint_text( (string) $h['code'], (array) $h['args'] );
			if ( '' !== $t ) {
				$hints[] = $t;
			}
		}
		return [
			'score' => (int) $r['score'],
			/* translators: %1$s: the score, 0-100 */
			'label' => sprintf( __( 'Quality score: %1$s/100', 'aict-woo-descriptions' ), (int) $r['score'] ),
			'hints' => $hints ? $hints : [ __( 'Nothing to improve.', 'aict-woo-descriptions' ) ],
		];
	}

	/** [2.0.1] One hint of AICT_Desc_Score as a sentence. */
	private static function hint_text( string $code, array $a ): string {
		$a = array_map( 'strval', $a ) + [ '', '', '' ];
		switch ( $code ) {
			case 'len_short':
				/* translators: %1$s: characters now, %2$s: characters to aim for */
				return sprintf( __( 'Too short (%1$s characters). Aim for at least %2$s.', 'aict-woo-descriptions' ), $a[0], $a[1] );
			case 'len_long':
				/* translators: %1$s: characters now, %2$s: the limit */
				return sprintf( __( 'Too long (%1$s characters). Shops cut descriptions after %2$s.', 'aict-woo-descriptions' ), $a[0], $a[1] );
			case 'name_missing':
				return __( 'The product name is missing from the text.', 'aict-woo-descriptions' );
			case 'attrs_missing':
				/* translators: %1$s: attribute names */
				return sprintf( __( 'Facts from your input are not used: %1$s.', 'aict-woo-descriptions' ), $a[0] );
			case 'placeholder':
				/* translators: %1$s: the placeholder text */
				return sprintf( __( 'Remove the placeholder "%1$s".', 'aict-woo-descriptions' ), $a[0] );
			case 'markdown':
				return __( 'Remove leftover formatting marks (#, **, `).', 'aict-woo-descriptions' );
			case 'meta_len':
				/* translators: %1$s: characters now, %2$s and %3$s: the range to aim for */
				return sprintf( __( 'The meta description has %1$s characters. Aim for %2$s–%3$s.', 'aict-woo-descriptions' ), $a[0], $a[1], $a[2] );
			case 'claim':
				/* translators: %1$s: the claim */
				return sprintf( __( 'Check this claim, your input does not support it: "%1$s".', 'aict-woo-descriptions' ), $a[0] );
			case 'structure':
				return __( 'Split the text into paragraphs or bullet points.', 'aict-woo-descriptions' );
		}
		return '';
	}

	/** [2.0.0] One paid translation call (POST /api/translate). */
	public static function translate_call( string $html, string $title, string $short, string $target, string $source = '' ): array {
		$r = wp_remote_post( AICT_Woo_Core::translate_url( self::api_base() ), [
			'timeout' => 90,
			'headers' => [
				'Authorization' => 'Bearer ' . (string) get_option( self::OPT_KEY, '' ),
				'Content-Type'  => 'application/json',
				'User-Agent'    => 'aict-woo-descriptions/' . AICT_WOO_VERSION . '; WordPress',
			],
			'body'    => AICT_Woo_Core::translate_body( $html, $title, $short, $target, $source ),
		] );
		if ( is_wp_error( $r ) ) {
			return AICT_Woo_Core::parse_translate( 0, '' );
		}
		return AICT_Woo_Core::parse_translate( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	/** [2.0.0] Restore an earlier description (product screen). */
	public static function ajax_restore(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$idx     = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || 'product' !== get_post_type( $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You cannot edit this product.', 'aict-woo-descriptions' ) ], 403 );
		}
		$html = AICT_Woo_History::restore( $post_id, $idx );
		if ( null === $html ) {
			wp_send_json_error( [ 'message' => __( 'That earlier description is no longer there. Reload the page.', 'aict-woo-descriptions' ) ], 404 );
		}
		wp_send_json_success( [ 'html' => $html ] );
	}

	/** [2.0.0] Queue translations of this product into the chosen languages (product screen). */
	public static function ajax_translate(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) || 'product' !== get_post_type( $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'You cannot edit this product.', 'aict-woo-descriptions' ) ], 403 );
		}
		$langs = isset( $_POST['langs'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['langs'] ) ) : [];
		if ( ! $langs ) {
			wp_send_json_error( [ 'message' => __( 'Pick at least one language.', 'aict-woo-descriptions' ) ], 400 );
		}
		if ( '' === trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) ) ) {
			wp_send_json_error( [ 'message' => self::error_text( [ 'error' => 'no_description', 'message' => '' ] ) ], 400 );
		}
		$n = AICT_Woo_Bulk::queue_translations( [ $post_id ], ! empty( $_POST['force'] ), $langs );
		wp_send_json_success( [ 'queued' => $n, 'url' => AICT_Woo_Bulk::review_url() ] );
	}

	/** The meta description goes to Yoast SEO / Rank Math, if one is active. */
	public static function write_seo_meta( int $post_id, string $meta ): void {
		if ( '' === $meta ) {
			return;
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta );
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			update_post_meta( $post_id, 'rank_math_description', $meta );
		}
	}

	/** On Update: the meta description goes to Yoast SEO / Rank Math, if one is active. */
	public static function save_meta( int $post_id, $post ): void {
		if ( ! isset( $_POST['aict_woo_save_nonce'], $_POST['aict_woo_meta'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aict_woo_save_nonce'] ) ), 'aict_woo_save_' . $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		self::write_seo_meta( $post_id, sanitize_text_field( wp_unslash( $_POST['aict_woo_meta'] ) ) );
	}
}

AICT_Woo_Descriptions::init();
AICT_Woo_Bulk::init();
AICT_Woo_Review::init();
