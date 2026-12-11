<?php
/**
 * [2.0.0] Translate a product description into the shop's other languages, with WPML or Polylang.
 *
 * Only an ORIGINAL product is translated (WPML: no source language; Polylang: the default
 * language), from its SAVED description, name and short description, with POST /api/translate
 * on aicentraltools.com (one call per language).
 *
 *  - The translated product exists: the translation waits as a draft on it (WooCommerce → AI
 *    description drafts) with preview and Apply, like a bulk draft. With "Apply automatically" on,
 *    it is applied at once; the text it replaces is kept for Undo either way.
 *  - It does not exist and the original is a simple product: a new DRAFT product is created in
 *    that language (translated name, description and short description; price, images,
 *    dimensions and the translated categories copied) and linked to the original. Drafts are not
 *    visible in the shop; WooCommerce Multilingual or Polylang for WooCommerce, when active, keep
 *    syncing their fields as usual.
 *  - It does not exist and the original is not simple (variable, grouped …): nothing is created;
 *    the product is listed with "create the translation in WPML / Polylang first".
 *
 * APIs used (checked against the WPML hooks reference and Polylang's src/api.php, 2026-12-06):
 *  WPML: wpml_is_translated_post_type, wpml_active_languages, wpml_default_language,
 *        wpml_element_language_details, wpml_get_element_translations,
 *        wpml_set_element_language_details, wpml_object_id.
 *  Polylang: pll_is_translated_post_type, pll_languages_list, pll_default_language,
 *        pll_get_post_language, pll_get_post_translations, pll_set_post_language,
 *        pll_save_post_translations, pll_get_term.
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AICT_Woo_Translate {

	const META_TFP = '_aict_woo_tfp'; // on a translated product: fingerprint of what it was last translated from

	/** 'wpml', 'polylang' or '' (neither active, or products are not translatable). */
	public static function provider(): string {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_element_language_details' ) && apply_filters( 'wpml_is_translated_post_type', null, 'product' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
			return 'wpml';
		}
		if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_save_post_translations' ) && function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( 'product' ) ) {
			return 'polylang';
		}
		return '';
	}

	public static function provider_name(): string {
		return 'wpml' === self::provider() ? 'WPML' : ( 'polylang' === self::provider() ? 'Polylang' : '' );
	}

	/**
	 * The shop's languages: code (the multilingual plugin's) => [ name, locale, api (our API code,
	 * '' when the API does not write that language) ].
	 */
	public static function languages(): array {
		$out = [];
		if ( 'wpml' === self::provider() ) {
			foreach ( (array) apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] ) as $code => $l ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
				$locale       = (string) ( $l['default_locale'] ?? $code );
				$out[ (string) ( $l['language_code'] ?? $code ) ] = [
					'name'   => (string) ( $l['translated_name'] ?? $l['native_name'] ?? $code ),
					'locale' => $locale,
					'api'    => self::api_lang( $locale ),
				];
			}
		} elseif ( 'polylang' === self::provider() ) {
			$slugs   = (array) pll_languages_list( [ 'fields' => 'slug' ] );
			$locales = (array) pll_languages_list( [ 'fields' => 'locale' ] );
			$names   = (array) pll_languages_list( [ 'fields' => 'name' ] );
			foreach ( array_values( $slugs ) as $i => $slug ) {
				$locale            = (string) ( $locales[ $i ] ?? $slug );
				$out[ (string) $slug ] = [ 'name' => (string) ( $names[ $i ] ?? $slug ), 'locale' => $locale, 'api' => self::api_lang( $locale ) ];
			}
		}
		return $out;
	}

	/** A locale → our API language code, '' when the API has no such language. */
	public static function api_lang( string $locale ): string {
		$l = strtolower( str_replace( '-', '_', $locale ) );
		if ( in_array( $l, [ 'pt_pt', 'pt_ao' ], true ) ) {
			return 'pt_eu';
		}
		$two = substr( $l, 0, 2 );
		return in_array( $two, AICT_Woo_Core::LANGS, true ) ? $two : '';
	}

	public static function default_lang(): string {
		if ( 'wpml' === self::provider() ) {
			return (string) apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
		}
		return 'polylang' === self::provider() ? (string) pll_default_language( 'slug' ) : '';
	}

	private static function wpml_details( int $id ) {
		return apply_filters( 'wpml_element_language_details', null, [ 'element_id' => $id, 'element_type' => 'product' ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
	}

	/** The product's language code ('' = none). */
	public static function post_lang( int $id ): string {
		if ( 'wpml' === self::provider() ) {
			$d = self::wpml_details( $id );
			return is_object( $d ) && isset( $d->language_code ) ? (string) $d->language_code : '';
		}
		return 'polylang' === self::provider() ? (string) pll_get_post_language( $id, 'slug' ) : '';
	}

	/** True when $id is an original: the text translations are made from. */
	public static function is_source( int $id ): bool {
		if ( 'wpml' === self::provider() ) {
			$d = self::wpml_details( $id );
			return is_object( $d ) && ! empty( $d->language_code ) && empty( $d->source_language_code );
		}
		if ( 'polylang' === self::provider() ) {
			$l = self::post_lang( $id );
			return '' !== $l && $l === self::default_lang();
		}
		return false;
	}

	/** @return int[] language code => product id, the product itself included */
	public static function translations( int $id ): array {
		$out = [];
		if ( 'wpml' === self::provider() ) {
			$d = self::wpml_details( $id );
			if ( is_object( $d ) && ! empty( $d->trid ) ) {
				foreach ( (array) apply_filters( 'wpml_get_element_translations', null, (int) $d->trid, 'post_product' ) as $code => $t ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
					if ( is_object( $t ) && ! empty( $t->element_id ) ) {
						$out[ (string) $code ] = (int) $t->element_id;
					}
				}
			}
		} elseif ( 'polylang' === self::provider() ) {
			foreach ( (array) pll_get_post_translations( $id ) as $code => $tid ) {
				$out[ (string) $code ] = (int) $tid;
			}
		}
		return $out;
	}

	/** Link $new (in $lang) to the translation group of $src. */
	public static function link( int $src, int $new, string $lang ): void {
		if ( 'wpml' === self::provider() ) {
			$d = self::wpml_details( $src );
			do_action( 'wpml_set_element_language_details', [ // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
				'element_id'           => $new,
				'element_type'         => 'post_product',
				'trid'                 => is_object( $d ) ? (int) $d->trid : false,
				'language_code'        => $lang,
				'source_language_code' => is_object( $d ) ? (string) $d->language_code : null,
			] );
		} elseif ( 'polylang' === self::provider() ) {
			pll_set_post_language( $new, $lang );
			$t          = (array) pll_get_post_translations( $src );
			$t[ $lang ] = $new;
			pll_save_post_translations( $t );
		}
	}

	/** A product category in $lang (0 when it has no translation there). */
	public static function term_in( int $term_id, string $lang ): int {
		if ( 'wpml' === self::provider() ) {
			return (int) apply_filters( 'wpml_object_id', $term_id, 'product_cat', false, $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
		}
		return 'polylang' === self::provider() && function_exists( 'pll_get_term' ) ? (int) pll_get_term( $term_id, $lang ) : 0;
	}

	/**
	 * What the product screen and the bulk action offer for $id: lang => [ name, api, target id (0 =
	 * none yet), creatable (a draft can be created) ]. Empty when $id is not an original.
	 */
	public static function targets( int $id ): array {
		if ( '' === self::provider() || ! self::is_source( $id ) ) {
			return [];
		}
		$own  = self::post_lang( $id );
		$have = self::translations( $id );
		$p    = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		$out  = [];
		foreach ( self::languages() as $code => $l ) {
			if ( $code === $own ) {
				continue;
			}
			$out[ $code ] = [
				'name'      => $l['name'],
				'api'       => $l['api'],
				'target'    => (int) ( $have[ $code ] ?? 0 ),
				'creatable' => $p && $p->is_type( 'simple' ),
			];
		}
		return $out;
	}

	/**
	 * One translation job: product $id into $lang (API code $api). Never touches a live description
	 * unless $auto. Runs in the background; the capability was checked when it was queued.
	 *
	 * @return array ok, skipped, error, message, target, created
	 */
	public static function run( int $id, string $lang, string $api, bool $force, bool $auto ): array {
		$fail = static function ( string $code, string $msg = '' ): array {
			return [ 'ok' => false, 'skipped' => false, 'error' => $code, 'message' => $msg, 'target' => 0, 'created' => false ];
		};
		if ( 'product' !== get_post_type( $id ) ) {
			return $fail( 'not_product' );
		}
		if ( '' === self::provider() ) {
			return $fail( 'no_multilingual' );
		}
		if ( ! self::is_source( $id ) ) {
			return $fail( 'not_original' );
		}
		if ( '' === $api || ! in_array( $api, AICT_Woo_Core::LANGS, true ) ) {
			return $fail( 'unsupported_language' );
		}
		$p     = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		$html  = (string) get_post_field( 'post_content', $id, 'raw' );
		$title = $p ? $p->get_name() : get_the_title( $id );
		$short = $p ? (string) $p->get_short_description() : '';
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return $fail( 'no_description' );
		}
		$have   = self::translations( $id );
		$target = (int) ( $have[ $lang ] ?? 0 );
		$fp     = AICT_Woo_Core::translation_fp( $html, $title, $short, $api );
		if ( $target && ! $force ) {
			$draft = get_post_meta( $target, AICT_Woo_Bulk::META_DRAFT, true );
			if ( (string) get_post_meta( $target, self::META_TFP, true ) === $fp || ( is_array( $draft ) && ( $draft['tfp'] ?? '' ) === $fp ) ) {
				return [ 'ok' => true, 'skipped' => true, 'error' => '', 'message' => '', 'target' => $target, 'created' => false ];
			}
		}
		if ( ! $target && ! ( $p && $p->is_type( 'simple' ) ) ) {
			return $fail( 'create_translation_first' );
		}
		$src_api = self::api_lang( (string) ( self::languages()[ self::post_lang( $id ) ]['locale'] ?? '' ) );
		$r       = AICT_Woo_Descriptions::translate_call( $html, $target ? '' : $title, $target ? '' : $short, $api, $src_api );
		if ( ! $r['ok'] ) {
			return $fail( $r['error'], $r['message'] );
		}
		$new_html = wp_kses_post( $r['html'] );
		if ( $target ) {
			if ( $auto ) {
				AICT_Woo_History::apply_content( $target, $new_html, 'translation' );
				update_post_meta( $target, self::META_TFP, $fp );
				update_post_meta( $target, AICT_Woo_Bulk::META_AT, time() );
			} else {
				update_post_meta( $target, AICT_Woo_Bulk::META_DRAFT, [
					'html'    => $new_html,
					'meta'    => '',
					'missing' => '',
					'verify'  => false,
					'fp'      => '',
					'tfp'     => $fp,
					'kind'    => 'translation',
					'from'    => $id,
					't'       => time(),
				] );
			}
			delete_post_meta( $target, AICT_Woo_Bulk::META_STATE );
			return [ 'ok' => true, 'skipped' => false, 'error' => '', 'message' => '', 'target' => $target, 'created' => false, 'applied' => $auto ];
		}
		$new = self::create_draft( $p, $lang, '' !== $r['title'] ? $r['title'] : $title, $new_html, wp_kses_post( $r['short'] ) );
		if ( ! $new ) {
			return $fail( 'create_failed' );
		}
		update_post_meta( $new, self::META_TFP, $fp );
		return [ 'ok' => true, 'skipped' => false, 'error' => '', 'message' => '', 'target' => $new, 'created' => true ];
	}

	/** A new draft simple product in $lang, copied from $src's shop data, linked to it. 0 on failure. */
	public static function create_draft( $src, string $lang, string $title, string $html, string $short ): int {
		if ( ! class_exists( 'WC_Product_Simple' ) || ! $src ) {
			return 0;
		}
		$n = new WC_Product_Simple();
		$n->set_name( $title );
		$n->set_status( 'draft' );
		$n->set_description( $html );
		$n->set_short_description( $short );
		$n->set_regular_price( $src->get_regular_price() );
		$n->set_sale_price( $src->get_sale_price() );
		$n->set_image_id( $src->get_image_id() );
		$n->set_gallery_image_ids( $src->get_gallery_image_ids() );
		$n->set_weight( $src->get_weight() );
		$n->set_length( $src->get_length() );
		$n->set_width( $src->get_width() );
		$n->set_height( $src->get_height() );
		$n->set_tax_class( $src->get_tax_class() );
		$n->set_tax_status( $src->get_tax_status() );
		$n->set_virtual( $src->get_virtual() );
		$n->set_downloadable( $src->get_downloadable() );
		$cats = [];
		foreach ( (array) $src->get_category_ids() as $c ) {
			$t = self::term_in( (int) $c, $lang );
			if ( $t ) {
				$cats[] = $t;
			}
		}
		if ( $cats ) {
			$n->set_category_ids( $cats );
		}
		$id = (int) $n->save();
		if ( $id <= 0 ) {
			return 0;
		}
		self::link( (int) $src->get_id(), $id, $lang );
		return $id;
	}
}
