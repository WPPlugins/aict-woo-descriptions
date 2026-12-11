<?php
/**
 * AICT Desc Score — a deterministic 0-100 quality score for a product description, with up to
 * three concrete hints. No LLM call, no WordPress call, no I/O.   [2026-12-06 owner queue C-09]
 *
 * ONE SCORER, FOUR PLACES
 * -----------------------
 * This file is copied byte for byte to the WooCommerce add-on
 * (60_extensions/woocommerce/aict-woo-descriptions/includes/class-aict-desc-score.php), and
 * assets/js/aict-desc-score.js is its JavaScript mirror (copied byte for byte to
 * 60_extensions/chrome/desc-score.js). tests/php/desc_score.php checks the copies, that both
 * hold the same RULES JSON, and that PHP and JS give the same result on the shared fixtures
 * (tests/fixtures/desc_score/fixtures.json, also run by tests/js/desc_score_parity.js).
 * Change the rules in all four files at once.
 *
 *   homepage demo      assets/js/aict-home-demo.js (the JS mirror, in the browser)
 *   bulk CSV           AICT_Bulk_CSV::apply_quality() (per row, job average, result-CSV column
 *                      quality_score; never in a shop import file)
 *   WooCommerce add-on AICT_Woo_Descriptions::generate() (preview dialog)
 *   Chrome extension   popup-desc.js (the JS mirror)
 *
 * THE CHECKS (named, each with its points; a check that does not apply is left out and the
 * score is the share of the points that apply)
 * ----------
 *  length       20  characters of the visible text. Bands per language (RULES.len): below
 *                   the feed doctor's Zboží.cz minimum (zbozi.description.short, 250) 0, below
 *                   Google's recommended 500 (google.description.short) 10, up to Google's
 *                   5,000 maximum (google.description.max_len) 20, longer 5. ja / zh / ko count
 *                   characters too, with their own lower bands (100 / 200): one CJK character
 *                   carries about what 2-3 Latin ones do. tests/php/desc_score.php pins the
 *                   default band to data/feed-rules.json, so the two never disagree.
 *  name         10  at least half of the product name's words (3+ letters, compared by their
 *                   stem: the word without its last two letters) appear in the text.
 *  attributes   15  share of the input's facts ("Material: cotton", "size XL") whose value
 *                   appears in the text. Not applied when the input names no fact.
 *  placeholders 10  no "[…]" / "{{…}}" / "___" / TODO / TBD / XXX / FIXME / lorem ipsum.
 *  markdown      5  no leftover "#" heading, "**", "__", "`", "[text](url)" or "> " quote.
 *  meta         10  meta description length: 120-160 characters (ja / zh / ko 50-100); within
 *                   20 of the band 5. Not applied when there is no meta description.
 *  claims       15  claims the input does not license: the claim classes of
 *                   AICT_Commercial_Guardrail::claim_rules() (dishwasher, microwave, oven,
 *                   heat, certification, percent per number) and the waterproof overclaim of
 *                   AICT_A2_QA::OVERCLAIM_RES. 1 claim 7, 2 or more 0.
 *  structure    10  two paragraphs or two bullets; not applied below the length band minimum.
 *  duplication   5  the highest word-shingle Jaccard similarity to another row of the same
 *                   bulk job (AICT_Bulk_CSV::shingles()): >= 0.6 (AICT_Bulk_CSV::SIM_THRESHOLD)
 *                   0, >= 0.4 2. Only when the caller passes 'similarity'.
 *
 * Hints: the checks that lost points, the most points first, at most MAX_HINTS. A hint is a
 * code + arguments; each place words it in its own locale (data/aict-desc-score-i18n.json,
 * the add-on's .po files, the extension's _locales).
 *
 * Text: plain text or HTML. HTML is reduced to text first (<p> = paragraph, <li> = bullet).
 * Markdown is NOT rendered: callers pass the text as it will be published.
 *
 * @package AICT_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'AICT_Desc_Score', false ) ) :

final class AICT_Desc_Score {

	const VERSION   = 'ds-20261210';
	const MAX_HINTS = 3;

	/** The rules. The same JSON is in aict-desc-score.js (tests/php/desc_score.php compares them). */
	const RULES = <<<'JSON'
{
 "weights": { "length": 20, "name": 10, "attributes": 15, "placeholders": 10, "markdown": 5, "meta": 10, "claims": 15, "structure": 10, "duplication": 5 },
 "len": { "default": [250, 500, 5000], "ja": [100, 200, 5000], "zh": [100, 200, 5000], "ko": [100, 200, 5000] },
 "meta": { "default": [120, 160], "ja": [50, 100], "zh": [50, 100], "ko": [50, 100] },
 "meta_near": 20,
 "sim": [0.4, 0.6],
 "max_facts": 12,
 "fact_max_words": 12,
 "ignore_labels": ["name", "product", "produkt", "title", "titel", "název", "nazev", "názov", "nazov", "code", "kód", "kod", "sku", "ean", "gtin", "isbn", "url", "link", "price", "cena", "preis", "language", "jazyk", "id", "notes", "note", "poznámky", "poznamky", "description", "popis", "beschreibung", "short description", "krátký popis", "category", "categories", "kategorie", "kategória", "brand", "značka", "vendor", "http", "https"],
 "placeholders": [
  ["\\[[^\\]\\n]{1,80}\\](?!\\()", ""],
  ["\\{\\{[^}\\n]{0,80}\\}\\}", ""],
  ["_{3,}", ""],
  ["(?<![\\p{L}\\p{N}])(?:TODO|TBD|XXX|FIXME)(?![\\p{L}\\p{N}])", ""],
  ["lorem ipsum", "i"]
 ],
 "markdown": [
  ["(?:^|\\n)[ ]{0,3}#{1,6}[ ]", ""],
  ["\\*\\*|(?<!_)__(?!_)", ""],
  ["`", ""],
  ["\\[[^\\]\\n]*\\]\\([^)\\n]*\\)", ""],
  ["(?:^|\\n)[ ]*>[ ]", ""]
 ],
 "claims": [
  { "id": "dishwasher", "out": [["(dish[- ]?washer|(?<![\\p{L}\\p{N}])(?:myčk|myčc|umývačk|umývačc)|spülmaschine|geschirrspül|zmywar|lavavajillas|lave-vaisselle|lavastoviglie)", "i"]], "in": ["(dish[- ]?wash|(?<![\\p{L}\\p{N}])(?:myčk|myčc|umývačk|umývačc)|spülmasch|geschirrspül|zmywar|lavavajillas|lave-vaisselle|lavastoviglie)", "i"] },
  { "id": "microwave", "out": [["(micro-?wave|mikrovln|mikrowell|mikrofal|microondas|micro-?ondes|microonde)", "i"]], "in": ["(micro-?wave|mikrovln|mikrowell|mikrofal|microondas|micro-?ondes|microonde)", "i"] },
  { "id": "oven", "out": [["(oven[- ]?(?:safe|proof)|ovenproof|do trouby|v troubě|backofen|ofenfest|do rúry|v rúre|do piekarnika|w piekarniku|apto para (?:el )?horno|para horno|allant au four|passe au four|adatt\\w* al forno|in forno)", "i"]], "in": ["(oven|troub|backofen|ofen|rúr|piekarnik|horno|au four|forno)", "i"] },
  { "id": "heat", "out": [["(heat[- ]?(?:resistant|proof)|odoln\\w*\\s+(?:proti|vůči|voči)\\s+(?:vysok\\w*\\s+)?teplot|tepeln[ěe]\\s+odoln|žáruvzdor|žiaruvzdor|hitzebeständig|hitzefest|żaroodporn|odporn\\w*\\s+na\\s+(?:wysok\\w*\\s+)?temperatur|resistente al calor|résistant\\w* à la chaleur|resistente al calore)", "i"]], "in": ["(heat|teplot|žáruvzdor|žiaruvzdor|hitze|temperatur|calor|chaleur|calore|°\\s?[CF])", "i"] },
  { "id": "certification", "out": [["(\\bCE\\b|\\bISO\\s?\\d{3,5}|\\bBIO\\b|\\bTÜV\\b|\\bFDA\\b|\\bLFGB\\b|\\bBPA\\b)", ""], ["(certifi|zertifi|certyfik|certifik|homologad|food[- ]?(?:safe|grade|contact)|pro styk s potravinami|lebensmittelecht|bez bisfenolu|complies with|compliant with|conforms to)", "i"]], "in": ["(\\bCE\\b|ISO|\\bBIO\\b|TÜV|FDA|LFGB|BPA|bisfenol|certifi|zertifi|certyfik|certifik|homolog|norm|standard|food[- ]?(?:safe|grade|contact)|potravin|lebensmittel|konform|complian|conform)", "i"] },
  { "id": "waterproof", "out": [["((?:plně|úplně|zcela|celkom|absolútne|stoprocentně|fully|completely|vollständig|100\\s?%)\\s+(?:vodotěsn|vodotesn|nepromokav|vodeodoln|nepremokav|waterproof|wasserdicht)\\p{L}*)", "i"]], "in": ["(vodotěsn|vodotesn|nepromokav|vodeodoln|nepremokav|waterproof|wasserdicht|\\bIP[0-9]{2}\\b)", "i"] },
  { "id": "percent", "out": [["(?<![\\w.,])\\d+(?:[.,]\\d+)?\\s?%", ""]], "in": null }
 ]
}
JSON;

	/** @var array|null */
	private static $rules = null;

	public static function rules(): array {
		if ( null === self::$rules ) {
			$r           = json_decode( self::RULES, true );
			self::$rules = is_array( $r ) ? $r : [];
		}
		return self::$rules;
	}

	/** A JS-compatible pattern source + flags as a PCRE (always /u). */
	private static function re( string $src, string $flags ): string {
		return '/' . str_replace( '/', '\\/', $src ) . '/' . $flags . 'u';
	}

	public static function lang2( string $lang ): string {
		return strtolower( substr( str_replace( '-', '_', $lang ), 0, 2 ) );
	}

	public static function band( string $key, string $lang ): array {
		$r = self::rules()[ $key ];
		$l = self::lang2( $lang );
		return $r[ $l ] ?? $r['default'];
	}

	public static function clen( string $s ): int {
		return mb_strlen( $s, 'UTF-8' );
	}

	/** The few entities a description carries, the same set as the JS mirror decodes. */
	public static function decode( string $s ): string {
		$s = (string) preg_replace_callback( '/&#(\d{1,7});|&#x([0-9a-fA-F]{1,6});/', static function ( $m ) {
			$cp = '' !== $m[1] ? (int) $m[1] : (int) hexdec( $m[2] );
			return ( $cp > 0 && $cp < 0x110000 && ( $cp < 0xD800 || $cp > 0xDFFF ) ) ? html_entity_decode( '&#' . $cp . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
		}, $s );
		return strtr( $s, [ '&nbsp;' => ' ', '&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&#39;' => "'", '&apos;' => "'", '&amp;' => '&' ] );
	}

	/** Visible text: HTML reduced (<p> = paragraph, <li> = bullet "• "), spaces collapsed per line. */
	public static function plain( string $text ): string {
		$s = str_replace( [ "\r\n", "\r" ], "\n", $text );
		if ( preg_match( '/<\/?[a-z][a-z0-9]*\b[^>]*>/i', $s ) ) {
			$s = (string) preg_replace( '/<br\s*\/?>/i', "\n", $s );
			$s = (string) preg_replace( '/<li\b[^>]*>/i', "\n• ", $s );
			$s = (string) preg_replace( '/<\/li>/i', "\n", $s );
			$s = (string) preg_replace( '/<\/(?:p|div|h[1-6]|ul|ol|blockquote)>/i', "\n\n", $s );
			$s = (string) preg_replace( '/<[^>]*>/', '', $s );
		}
		$s     = str_replace( "\u{00a0}", ' ', self::decode( $s ) );
		$lines = explode( "\n", $s );
		foreach ( $lines as $i => $l ) {
			$lines[ $i ] = trim( (string) preg_replace( '/[ \t\f]+/', ' ', $l ) );
		}
		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", implode( "\n", $lines ) ) );
	}

	public static function lower( string $s ): string {
		return mb_strtolower( $s, 'UTF-8' );
	}

	/** Letter/digit runs, lower case. */
	public static function tokens( string $s ): array {
		preg_match_all( '/[\p{L}\p{N}]+/u', self::lower( $s ), $m );
		return $m[0];
	}

	/** A word without its last two letters (at least 3 kept): "ponožky" -> "ponož". */
	public static function stem( string $t ): string {
		$n = self::clen( $t );
		return $n > 4 ? mb_substr( $t, 0, max( 3, $n - 2 ), 'UTF-8' ) : $t;
	}

	/** Does one token appear in the text (numbers and short words whole, longer words by stem)? */
	private static function token_in( string $t, string $low, array $set ): bool {
		if ( preg_match( '/^\p{N}+$/u', $t ) ) { // a number, also inside a CJK run ("尺码为42")
			return 1 === preg_match( '/(?<!\p{N})' . preg_quote( $t, '/' ) . '(?!\p{N})/u', $low );
		}
		if ( self::clen( $t ) < 3 ) {
			return isset( $set[ $t ] );
		}
		return false !== mb_strpos( $low, self::stem( $t ), 0, 'UTF-8' );
	}

	/** The input's facts: [['label' => …, 'value' => …]], at most RULES.max_facts. */
	public static function facts( string $facts ): array {
		$r      = self::rules();
		$ignore = array_flip( $r['ignore_labels'] );
		$out    = [];
		foreach ( preg_split( '/\n+/', str_replace( [ "\r\n", "\r" ], "\n", $facts ) ) ?: [] as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			foreach ( preg_split( '/[;,][ ]+(?=[^,;:\n]{1,40}:)/u', $line ) ?: [] as $part ) {
				$part = trim( $part );
				if ( preg_match( '/^([^:]{1,40}):[ ]*(.+)$/u', $part, $m ) ) {
					$label = trim( $m[1] );
					$value = trim( $m[2] );
					if ( '' === $value || isset( $ignore[ self::lower( $label ) ] ) || count( self::tokens( $value ) ) > $r['fact_max_words'] ) {
						continue;
					}
					$out[] = [ 'label' => $label, 'value' => $value ];
					continue;
				}
				foreach ( preg_split( '/[;,][ ]+/u', $part ) ?: [] as $chunk ) {
					$chunk = trim( $chunk );
					$n     = count( self::tokens( $chunk ) );
					if ( $n > 0 && $n <= 6 && self::clen( $chunk ) <= 60 ) {
						$out[] = [ 'label' => $chunk, 'value' => $chunk ];
					}
				}
			}
		}
		return array_slice( $out, 0, (int) $r['max_facts'] );
	}

	/** First match of any pattern in the list, or ''. */
	private static function first_match( array $list, string $s ): string {
		foreach ( $list as $p ) {
			if ( preg_match( self::re( $p[0], $p[1] ), $s, $m ) ) {
				return $m[0];
			}
		}
		return '';
	}

	/** Claims in the text the input does not license: [['id' => …, 'text' => …]], one per class. */
	public static function claims( string $text, string $input ): array {
		$out = [];
		foreach ( self::rules()['claims'] as $c ) {
			foreach ( $c['out'] as $p ) {
				if ( ! preg_match_all( self::re( $p[0], $p[1] ), $text, $m ) ) {
					continue;
				}
				if ( null === $c['in'] ) { // percent: the same number must be in the input
					$in = (string) preg_replace( '/[ \t\n\f\r]+/', '', $input );
					foreach ( $m[0] as $hit ) {
						$h   = (string) preg_replace( '/[ \t\n\f\r]+/', '', $hit );
						$alt = false !== strpos( $h, ',' ) ? str_replace( ',', '.', $h ) : str_replace( '.', ',', $h );
						if ( false === strpos( $in, $h ) && false === strpos( $in, $alt ) ) {
							$out[] = [ 'id' => $c['id'], 'text' => $hit ];
							break;
						}
					}
				} elseif ( ! preg_match( self::re( $c['in'][0], $c['in'][1] ), $input ) ) {
					$out[] = [ 'id' => $c['id'], 'text' => $m[0][0] ];
				}
				break;
			}
		}
		return $out;
	}

	private static function cut( string $s, int $max = 40 ): string {
		$s = trim( (string) preg_replace( '/[ \t\n\f\r]+/', ' ', $s ) );
		return self::clen( $s ) > $max ? rtrim( mb_substr( $s, 0, $max - 1, 'UTF-8' ) ) . '…' : $s;
	}

	/**
	 * Score one description.
	 *
	 * @param array $in text (plain or HTML, as published), name, facts (the input: attributes /
	 *                  notes, free text or "Label: value" lines), lang (output language code),
	 *                  meta (string, or absent/null when there is none), similarity (float, the
	 *                  highest similarity to another row of the same job, or absent/null).
	 * @return array score (0-100), checks (id => [earned, max], applicable ones only),
	 *               hints ([['code' => …, 'args' => [string…]]], at most MAX_HINTS), chars, version
	 */
	public static function score( array $in ): array {
		$r      = self::rules();
		$w      = $r['weights'];
		$lang   = (string) ( $in['lang'] ?? 'en' );
		$name   = trim( str_replace( "\u{00a0}", ' ', (string) ( $in['name'] ?? '' ) ) );
		$facts  = str_replace( "\u{00a0}", ' ', (string) ( $in['facts'] ?? '' ) );
		$plain  = self::plain( (string) ( $in['text'] ?? '' ) );
		$flat   = trim( (string) preg_replace( '/[ \t\n\f\r]+/', ' ', $plain ) );
		$low    = self::lower( $flat );
		$set    = array_flip( self::tokens( $flat ) );
		$len    = self::clen( $flat );
		$checks = [];
		$hints  = [];
		$put    = static function ( string $id, int $earned, string $code = '', array $args = [] ) use ( &$checks, &$hints, $w ) {
			$checks[ $id ] = [ $earned, (int) $w[ $id ] ];
			if ( '' !== $code && $earned < (int) $w[ $id ] ) {
				$hints[] = [ 'id' => $id, 'lost' => (int) $w[ $id ] - $earned, 'code' => $code, 'args' => array_map( 'strval', $args ) ];
			}
		};

		// length
		[ $lo, $good, $hi ] = self::band( 'len', $lang );
		if ( $len < $lo ) {
			$put( 'length', 0, 'len_short', [ $len, $good ] );
		} elseif ( $len < $good ) {
			$put( 'length', 10, 'len_short', [ $len, $good ] );
		} elseif ( $len <= $hi ) {
			$put( 'length', 20 );
		} else {
			$put( 'length', 5, 'len_long', [ $len, $hi ] );
		}

		// name
		if ( '' !== $name ) {
			$nt = array_values( array_filter( self::tokens( $name ), static function ( $t ) { return self::clen( $t ) >= 3; } ) );
			if ( $nt ) {
				$hit = 0;
				foreach ( $nt as $t ) {
					if ( self::token_in( $t, $low, $set ) ) {
						$hit++;
					}
				}
				$ok = $hit / count( $nt ) >= 0.5;
			} else {
				$ok = false !== mb_strpos( $low, self::lower( $name ), 0, 'UTF-8' );
			}
			$put( 'name', $ok ? 10 : 0, 'name_missing' );
		}

		// attributes
		$fx = self::facts( $facts );
		if ( $fx ) {
			$miss = [];
			foreach ( $fx as $f ) {
				$found = false;
				foreach ( self::tokens( $f['value'] ) as $t ) {
					if ( self::token_in( $t, $low, $set ) ) {
						$found = true;
						break;
					}
				}
				if ( ! $found ) {
					$miss[] = self::cut( $f['label'], 30 );
				}
			}
			$n = count( $fx );
			$put( 'attributes', (int) round( 15 * ( $n - count( $miss ) ) / $n ), 'attrs_missing', [ implode( ', ', array_slice( $miss, 0, 2 ) ) ] );
		}

		// placeholders + markdown (on the text as published, before collapsing)
		$ph = self::first_match( $r['placeholders'], $plain );
		$put( 'placeholders', '' === $ph ? 10 : 0, 'placeholder', [ self::cut( $ph ) ] );
		$put( 'markdown', '' === self::first_match( $r['markdown'], $plain ) ? 5 : 0, 'markdown' );

		// meta
		if ( isset( $in['meta'] ) && null !== $in['meta'] ) {
			$ml           = self::clen( trim( (string) preg_replace( '/[ \t\n\f\r]+/', ' ', self::plain( (string) $in['meta'] ) ) ) );
			[ $mlo, $mhi ] = self::band( 'meta', $lang );
			$near         = (int) $r['meta_near'];
			$pts          = ( $ml >= $mlo && $ml <= $mhi ) ? 10 : ( ( $ml >= $mlo - $near && $ml <= $mhi + $near ) ? 5 : 0 );
			$put( 'meta', $pts, 'meta_len', [ $ml, $mlo, $mhi ] );
		}

		// claims
		$cl = self::claims( $flat, $name . "\n" . $facts );
		$put( 'claims', 0 === count( $cl ) ? 15 : ( 1 === count( $cl ) ? 7 : 0 ), 'claim', [ $cl ? self::cut( $cl[0]['text'] ) : '' ] );

		// structure
		if ( $len >= $lo ) {
			$blocks  = count( array_filter( preg_split( '/\n[ ]*\n/', $plain ) ?: [], static function ( $b ) { return '' !== trim( $b ); } ) );
			$bullets = preg_match_all( '/(?:^|\n)(?:•|-|\*|–|·|\d{1,2}[.)])[ ]/u', $plain );
			$put( 'structure', ( $blocks >= 2 || $bullets >= 2 ) ? 10 : 0, 'structure' );
		}

		// duplication
		if ( isset( $in['similarity'] ) && null !== $in['similarity'] ) {
			$sim = (float) $in['similarity'];
			$put( 'duplication', $sim >= $r['sim'][1] ? 0 : ( $sim >= $r['sim'][0] ? 2 : 5 ), 'duplicate' );
		}

		$got = 0;
		$max = 0;
		foreach ( $checks as $c ) {
			$got += $c[0];
			$max += $c[1];
		}
		$order = array_flip( array_keys( $w ) );
		usort( $hints, static function ( $a, $b ) use ( $order ) {
			return $b['lost'] <=> $a['lost'] ?: $order[ $a['id'] ] <=> $order[ $b['id'] ];
		} );
		$hints = array_map( static function ( $h ) { return [ 'code' => $h['code'], 'args' => $h['args'] ]; }, array_slice( $hints, 0, self::MAX_HINTS ) );
		return [
			'score'   => $max > 0 ? (int) round( 100 * $got / $max ) : 0,
			'checks'  => $checks,
			'hints'   => $hints,
			'chars'   => $len,
			'version' => self::VERSION,
		];
	}

	/** "{0}" placeholders of a hint template filled with the hint's arguments. */
	public static function fill( string $tpl, array $args ): string {
		return (string) preg_replace_callback( '/\{(\d)\}/', static function ( $m ) use ( $args ) {
			return (string) ( $args[ (int) $m[1] ] ?? '' );
		}, $tpl );
	}
}

endif;
