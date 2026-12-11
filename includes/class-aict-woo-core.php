<?php
/**
 * Pure logic of the add-on, so tests/php/ext_woo_shoptet.php can run it offline. The only
 * WordPress functions it calls are wp_strip_all_tags() and wp_json_encode() (1.1.1, Plugin
 * Check; the test and the Shoptet add-on define them outside WordPress).
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AICT_Woo_Core {

	const API_BASE  = 'https://aicentraltools.com/wp-json/aict/v1';
	const TOOL_DESC = 'product-description-generator';
	const TOOL_META = 'seo-meta-description-generator';
	const MAX_INPUT = 4000;
	const NOTES_MAX = 1200; // [1.1.2] the short description sent as Notes

	const LANGS = [ 'en', 'ar', 'cs', 'de', 'es', 'fr', 'hi', 'it', 'ja', 'ko', 'nl', 'pl', 'pt', 'pt_eu', 'ru', 'sv', 'tr', 'uk', 'zh', 'sk', 'hu' ];

	const LANG_NAMES = [
		'en' => 'English', 'ar' => 'Arabic', 'cs' => 'Czech', 'de' => 'German', 'es' => 'Spanish', 'fr' => 'French',
		'hi' => 'Hindi', 'it' => 'Italian', 'ja' => 'Japanese', 'ko' => 'Korean', 'nl' => 'Dutch', 'pl' => 'Polish',
		'pt' => 'Brazilian Portuguese', 'pt_eu' => 'European Portuguese', 'ru' => 'Russian', 'sv' => 'Swedish',
		'tr' => 'Turkish', 'uk' => 'Ukrainian', 'zh' => 'Simplified Chinese', 'sk' => 'Slovak', 'hu' => 'Hungarian',
	];

	/** [2.0.0] Brand tones offered in the settings (sent in English; '' = none). */
	const TONES = [ 'friendly', 'professional', 'premium', 'playful', 'technical', 'plain' ];
	const VOICE_MAX   = 300;  // [2.0.0] characters of the free-text brand voice
	const HISTORY_MAX = 5;    // [2.0.0] earlier descriptions kept per product for Undo

	public static function lang_name( string $code ): string {
		return self::LANG_NAMES[ $code ] ?? 'English';
	}

	/** A key the API accepts: aict_ + 8..80 alphanumerics. */
	public static function valid_key( string $k ): bool {
		return 1 === preg_match( '/^aict_[A-Za-z0-9]{8,80}$/D', trim( $k ) );
	}

	/** "aict_1234…cdef" for showing a stored key. */
	public static function mask_key( string $k ): string {
		$k = trim( $k );
		return strlen( $k ) > 13 ? substr( $k, 0, 9 ) . '…' . substr( $k, -4 ) : ( '' === $k ? '' : '…' );
	}

	public static function run_url( string $slug, string $base = self::API_BASE ): string {
		return rtrim( $base, '/' ) . '/api/tools/' . rawurlencode( $slug ) . '/run';
	}

	/** [1.2.0] GET /api/me: what the key may do now (read-only, nothing is charged). */
	public static function me_url( string $base = self::API_BASE ): string {
		return rtrim( $base, '/' ) . '/api/me';
	}

	/**
	 * [1.2.0] Interpret a GET /api/me reply.
	 *
	 * @return array ok, error, plan, api_plan (bool: the plan includes the API), desc_rows (descriptions
	 *               left in description packs), credits, can_describe (product descriptions run now)
	 */
	public static function parse_me( int $status, string $body ): array {
		$d = json_decode( $body, true );
		if ( 200 === $status && is_array( $d ) && ! empty( $d['success'] ) ) {
			$api_plan = ! empty( $d['api_plan'] ) || ( ! array_key_exists( 'api_plan', $d ) && ! array_key_exists( 'desc_rows', $d ) ); // an API before 1.2.0 answered /me for the API plan only
			$rows     = max( 0, (int) ( $d['desc_rows'] ?? 0 ) );
			return [
				'ok'           => true,
				'error'        => '',
				'plan'         => is_string( $d['plan'] ?? null ) ? preg_replace( '/[^a-z_]/', '', strtolower( $d['plan'] ) ) : '',
				'api_plan'     => $api_plan,
				'desc_rows'    => $rows,
				'credits'      => max( 0, (int) ( $d['credits_available'] ?? 0 ) ),
				'can_describe' => $api_plan || $rows > 0,
			];
		}
		$code = is_array( $d ) && is_string( $d['error'] ?? null ) ? $d['error'] : ( 0 === $status ? 'network_error' : 'http_' . $status );
		return [ 'ok' => false, 'error' => $code, 'plan' => '', 'api_plan' => false, 'desc_rows' => 0, 'credits' => 0, 'can_describe' => false ];
	}

	/**
	 * The tool input built from what the product already has.
	 *
	 * @param array $p name, short (short description), attributes (["Color" => "red, blue"]), categories ([..]), sku
	 */
	public static function build_input( array $p, string $lang_name = '', string $voice = '' ): string {
		$lines = [ 'Product: ' . self::clean( (string) ( $p['name'] ?? '' ) ) ];
		if ( ! empty( $p['categories'] ) ) {
			$lines[] = 'Category: ' . self::clean( implode( ', ', (array) $p['categories'] ) );
		}
		foreach ( (array) ( $p['attributes'] ?? [] ) as $k => $v ) {
			$lines[] = self::clean( (string) $k ) . ': ' . self::clean( is_array( $v ) ? implode( ', ', $v ) : (string) $v );
		}
		if ( ! empty( $p['short'] ) ) {
			// [1.1.2] Capped at NOTES_MAX at the last full sentence, never inside a word: a word cut in
			// half ("nemají ozdoné") made the model finish it with an invented fact.
			$lines[] = 'Notes: ' . self::cut_at_sentence( self::clean( (string) $p['short'] ), self::NOTES_MAX );
		}
		// [2.0.0] The brand voice rides on the instruction line, which the site's fact check skips
		// (AICT_Fact_Guard::facts_from_input), so it can never count as a product fact.
		$lines[] = 'Write the product description for an e-shop product page' . ( '' !== $lang_name ? ', in ' . $lang_name : '' )
			. '. Output only the description itself: no product title line and no heading such as "Product Description".'
			. ( '' !== $voice ? ' ' . $voice : '' );
		$in = implode( "\n", array_filter( $lines, static function ( $l ) { return '' !== trim( $l ); } ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $in, 0, self::MAX_INPUT ) : substr( $in, 0, self::MAX_INPUT );
	}

	/**
	 * [1.1.2] $s cut to at most $max characters at the last full sentence (else the last space)
	 * with "…" appended; never inside a word. The same rule as AICT_Desc_Quality::cut_at_sentence()
	 * on aicentraltools.com (this add-on runs on the shop's own WordPress, so it carries its copy).
	 */
	public static function cut_at_sentence( string $s, int $max = self::NOTES_MAX ): string {
		$s = trim( $s );
		if ( $max < 4 || mb_strlen( $s ) <= $max ) {
			return $s;
		}
		$budget = $max - 2;
		$c      = mb_substr( $s, 0, $budget );
		$whole  = '' === trim( mb_substr( $s, $budget, 1 ) );
		if ( preg_match_all( '/[.!?…](?=\s)/u', $c . ( $whole ? ' ' : '' ), $mm, PREG_OFFSET_CAPTURE ) ) {
			$last = end( $mm[0] );
			$pos  = mb_strlen( substr( $c, 0, (int) $last[1] ) );
			if ( $pos + 1 >= (int) ( $budget * 0.5 ) ) {
				return mb_substr( $c, 0, $pos + 1 ) . ' …';
			}
		}
		if ( ! $whole ) {
			$sp = mb_strrpos( $c, ' ' );
			$c  = false !== $sp && $sp > 0 ? mb_substr( $c, 0, $sp ) : $c;
		}
		return rtrim( $c, " ,;:-–" ) . '…';
	}

	/**
	 * The facts as plain lines for the meta call, plus a facts-only instruction (1.0.1).
	 * Before, the meta call got only the product name and a "persuasive" tone and could
	 * add qualities the product does not have.
	 */
	public static function meta_input( array $p, string $lang_name = '' ): string {
		$in = self::build_input( $p, $lang_name );
		$in = (string) preg_replace( '/\nWrite the product description.*$/s', '', $in );
		return $in . ( '' !== $lang_name ? "\nLanguage: " . $lang_name : '' )
			. "\nUse only the facts above. Do not add any quality, material, origin, durability, comfort, care or safety claim that is not written there.";
	}

	/**
	 * The description ends with a "[Add if true: ...]" line naming facts the seller did not
	 * give (facts-only prompt, 2026-11-16). It must not land in the published description,
	 * so it is split off and shown next to the button instead (1.0.1).
	 *
	 * @return array [ description markdown without it, the bracket contents ]
	 */
	/**
	 * [1.0.2, 2026-11-22] Only the description section of the tool's output. The site's
	 * product description tool can append working sections (SEO keywords, sensory triggers,
	 * cross-sell ideas, platform tips) and a product-title section, in the output language.
	 * Those must never reach a shop's product page. If a "description" heading exists, the
	 * text after it is kept (its own sub-headings included) up to the first working
	 * section; otherwise the title section is skipped and the text up to the first working
	 * section is kept. Text without any recognised heading is returned unchanged.
	 */
	const SECTION_DESC  = '/(?:popis|description|beschreibung|opis|descripci[oó]n|le[ií]r[aá]s|descriere)/iu';
	const SECTION_TITLE = '/^(?:n[aá]zov|n[aá]zev|title|titel|produkttitel|produkt-titel|tytu[lł]|t[ií]tulo|titre|c[ií]m|titlu|product\s+name|n[aá]zev\s+produktu)\b/iu';
	const SECTION_META  = '/(?:seo|meta|declan|sfatur|kereszt|keyword|kl[ií][cč]ov|k[lľ][uú][cč]ov|kulcssz|s[lł]owa\s+kluczowe|palabras\s+clave|schl[uü]sselw|sensor|smysl|zmysl|[eé]rz[eé]k|emoc|emotion|trigger|spou[sš]t[eě][cč]|sp[uú][sš][tť]a[cč]|wyzwalacz|desencaden|activador|cross.?sell|up.?sell|venta\s+cruzada|(?:^|\W)tip(?:s|y|ps|pek)?(?:\W|$)|wskaz[oó]wk|consejo|platform|plattform)/iu';

	public static function description_only( string $md ): string {
		$lines = preg_split( '/\R/u', trim( $md ) );
		$heads = [];
		foreach ( $lines as $i => $l ) {
			// A markdown heading, or a line that is only a bold label ("**SEO keywords**").
			if ( preg_match( '/^\s{0,3}#{1,6}\s*(.+?)\s*#*\s*$/u', $l, $m ) || preg_match( '/^\s*\*\*([^*]{2,80})\*\*:?\s*$/u', $l, $m ) ) {
				$heads[ $i ] = trim( preg_replace( '/[*_`:]/', '', $m[1] ) );
			}
		}
		if ( ! $heads ) {
			return trim( $md );
		}
		$start = null;
		foreach ( $heads as $i => $h ) {
			if ( preg_match( self::SECTION_DESC, $h ) && ! preg_match( self::SECTION_META, $h ) ) {
				$start = $i + 1;
				break;
			}
		}
		$out  = [];
		$skip = false;
		foreach ( $lines as $i => $l ) {
			if ( null !== $start && $i < $start ) {
				continue;
			}
			if ( isset( $heads[ $i ] ) ) {
				if ( preg_match( self::SECTION_META, $heads[ $i ] ) ) {
					break;
				}
				if ( null === $start && preg_match( self::SECTION_TITLE, $heads[ $i ] ) ) {
					$skip = true;
					continue;
				}
				$skip = false;
			}
			if ( ! $skip ) {
				$out[] = $l;
			}
		}
		$t = trim( implode( "\n", $out ) );
		return '' !== $t ? $t : trim( $md );
	}

	/**
	 * True when the text still carries a fact-check marker ("[ověřte: …]", "[verify: …]").
	 * The labels follow AICT_Commercial_Guardrail::verify_label() on the site, one per
	 * output language (fr "à vérifier", it "da verificare", nl "controleren", sv
	 * "kontrollera", tr "doğrulayın", ru "проверьте"; English elsewhere).
	 * [1.1.1] Also a placeholder that asks for a missing fact inside the text, which must never
	 * be published either: cs/sk "[Doplňte prosím …]", "[Doplňte, prosím, …]", "[Uveďte …]",
	 * hu "[Adja meg …]", en "[Please add …]", "[Insert …]", de "[Bitte ergänzen …]", pl
	 * "[Uzupełnij …]", ro "[Completați …]". "[Add if true: …]" on a line of its own is the
	 * notes line (split_missing()), not a marker.
	 */
	public static function has_verify_marker( string $text ): bool {
		return (bool) preg_match( '/\[\s*(?:(?:ov[eě][rř]te|overte|verify|check|pr[uü]fen|sprawd[zź]|verificar|(?:[aà]\s+)?v[eé]rifier|(?:da\s+)?verificare|controleren|kontrollera|do[gğ]rulay[iı]n|проверьте|ellen[oő]rizze|verifica[tț]i)\s*:|(?:dopl[nň]te|dopl[nň]it|uve[dď]te|adja\s+meg|please\s+(?:add|fill\s+in|insert|specify)|insert|bitte\s+erg[aä]nzen|erg[aä]nzen\s+sie|uzupe[lł]nij|completa[tț]i)(?=[\s,.:;\]]))/iu', $text );
	}

	/* ---------------------------------------------------------------- */
	/* [1.1.0] Bulk generation                                           */
	/* ---------------------------------------------------------------- */

	/** API errors that would fail every next product too: the bulk queue stops on them. */
	const FATAL_ERRORS = [ 'insufficient_credits', 'plan_required', 'pack_required', 'invalid_api_key', 'missing_api_key', 'rest_no_route', 'http_404' ];

	public static function is_fatal( string $code ): bool {
		return in_array( $code, self::FATAL_ERRORS, true );
	}

	/**
	 * What a description is written from: the exact tool input (name, categories, attributes,
	 * short description), the language and whether a meta description is written. Equal
	 * fingerprints mean "same inputs", so the bulk queue skips the product without a call.
	 */
	public static function fingerprint( string $input, string $lang, bool $with_meta ): string {
		return hash( 'sha256', "v1\n" . $lang . "\n" . ( $with_meta ? 'meta' : 'nometa' ) . "\n" . $input );
	}

	/**
	 * Add product ids to the queue (a list of [id, force] pairs), keeping the order and
	 * each id once. A later "force" request upgrades an entry that is still waiting.
	 */
	public static function queue_add( array $queue, array $ids, bool $force = false, string $task = '' ): array {
		$at = [];
		foreach ( $queue as $i => $e ) {
			$at[ (int) $e[0] . '|' . (string) ( $e[2] ?? '' ) ] = $i;
		}
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			$k = $id . '|' . $task;
			if ( isset( $at[ $k ] ) ) {
				$queue[ $at[ $k ] ][1] = $queue[ $at[ $k ] ][1] || $force;
				continue;
			}
			$at[ $k ] = count( $queue );
			$queue[]  = '' === $task ? [ $id, $force ] : [ $id, $force, $task ];
		}
		return array_values( $queue );
	}

	/** @return array [ the first $n entries, the rest ] */
	public static function queue_take( array $queue, int $n ): array {
		$queue = array_values( $queue );
		return [ array_slice( $queue, 0, max( 0, $n ) ), array_slice( $queue, max( 0, $n ) ) ];
	}

	public static function split_missing( string $md ): array {
		$keep    = [];
		$missing = [];
		foreach ( preg_split( '/\R/u', $md ) as $l ) {
			if ( preg_match( '/^\s*\[([^\[\]]{3,600})\]\s*$/u', $l, $m ) ) {
				$missing[] = trim( $m[1] );
				continue;
			}
			$keep[] = $l;
		}
		return [ trim( implode( "\n", $keep ) ), implode( ' | ', $missing ) ];
	}

	/** [1.1.1] wp_strip_all_tags() (Plugin Check); the Shoptet add-on defines it outside WordPress. */
	public static function clean( string $s ): string {
		$s = wp_strip_all_tags( html_entity_decode( $s, ENT_QUOTES, 'UTF-8' ) );
		$s = preg_replace( '/\s+/u', ' ', $s );
		return trim( (string) $s );
	}

	/** Request body for the paid API. */
	public static function body( string $input, string $lang, array $extra = [] ): string {
		return (string) wp_json_encode( array_merge( [ 'input' => $input, 'language' => $lang ], $extra ) );
	}

	/**
	 * Interpret an API reply.
	 *
	 * [1.1.1] Newer API replies also carry `description` (the publishable text alone, notes
	 * and unsupported claims removed) and `missing_facts` (the facts the model missed). They
	 * are returned when present, so callers prefer them and fall back to `output`.
	 *
	 * @return array ['ok' => bool, 'output' => string, 'error' => code, 'message' => string, 'credits_remaining' => ?int]
	 *               + 'description', 'missing_facts' (strings) when the reply has them
	 */
	public static function parse_reply( int $status, string $body ): array {
		$d = json_decode( $body, true );
		if ( 200 === $status && is_array( $d ) && ! empty( $d['success'] ) && is_string( $d['output'] ?? null ) && '' !== trim( $d['output'] ) ) {
			$out = [ 'ok' => true, 'output' => trim( $d['output'] ), 'error' => '', 'message' => '', 'credits_remaining' => isset( $d['credits_remaining'] ) ? (int) $d['credits_remaining'] : null ];
			if ( is_string( $d['description'] ?? null ) && '' !== trim( $d['description'] ) ) {
				$out['description']   = trim( $d['description'] );
				$out['missing_facts'] = is_string( $d['missing_facts'] ?? null ) ? trim( $d['missing_facts'] ) : '';
			}
			if ( 'desc_rows' === ( $d['billing'] ?? '' ) ) {
				// [1.2.0] Paid with a description pack: the descriptions left, and the meta description of the same row.
				$out['rows_remaining'] = max( 0, (int) ( $d['rows_remaining'] ?? 0 ) );
				$out['meta_output']    = is_string( $d['meta_output'] ?? null ) ? trim( $d['meta_output'] ) : '';
			}
			return $out;
		}
		$code = is_array( $d ) && is_string( $d['error'] ?? null ) ? $d['error'] : ( 0 === $status ? 'network_error' : 'http_' . $status );
		$msg  = is_array( $d ) && is_string( $d['message'] ?? null ) ? $d['message'] : '';
		return [ 'ok' => false, 'output' => '', 'error' => $code, 'message' => $msg, 'credits_remaining' => null ];
	}

	/** One meta description (<= 160 chars) from the meta tool's markdown. */
	public static function meta_from_output( string $md ): string {
		$md = trim( $md );
		if ( '' === $md ) {
			return '';
		}
		if ( preg_match( '/["\x{201C}\x{201E}]([^"\x{201C}\x{201D}\x{201E}\n]{30,320})["\x{201D}\x{201C}]/u', $md, $m ) ) {
			$t = $m[1];
		} else {
			$t = '';
			foreach ( preg_split( '/\R/u', $md ) as $l ) {
				$l = trim( $l );
				if ( '' !== $l && ! preg_match( '/^(#|>|\||---)/', $l ) ) {
					$t = $l;
					break;
				}
			}
		}
		$t = preg_replace( '/^\s*(?:[-*]|\d+[.)])\s+/u', '', (string) $t );
		$t = preg_replace( '/\*\*|__|`/', '', (string) $t );
		$t = preg_replace( '/\s*\(\d+\s*(?:characters|chars|znaků|Zeichen|caracteres|caractères)\)\s*$/iu', '', (string) $t );
		$t = trim( (string) $t, " \t\"'\u{201C}\u{201D}\u{201E}" );
		if ( mb_strlen( $t ) > 160 ) {
			$cut = mb_substr( $t, 0, 157 );
			$sp  = mb_strrpos( $cut, ' ' );
			$t   = rtrim( false !== $sp && $sp > 100 ? mb_substr( $cut, 0, $sp ) : $cut, ' ,.;:-' ) . '…';
		}
		return $t;
	}

	/** Small, safe markdown -> HTML: h2-h4, p, ul/ol, strong, em. Input is escaped first. */
	public static function md_to_html( string $md ): string {
		$lines  = explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", trim( $md ) ) );
		$html   = '';
		$list   = '';
		$para   = [];
		$inline = static function ( string $s ): string {
			$s = htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
			$s = preg_replace( '/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s );
			return (string) preg_replace( '/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/u', '<em>$1</em>', (string) $s );
		};
		$flush_para = static function () use ( &$para, &$html, $inline ) {
			if ( $para ) {
				$html .= '<p>' . $inline( implode( ' ', $para ) ) . '</p>';
				$para  = [];
			}
		};
		$flush_list = static function () use ( &$list, &$html ) {
			if ( '' !== $list ) {
				$html .= '</' . $list . '>';
				$list  = '';
			}
		};
		foreach ( $lines as $l ) {
			$t = trim( $l );
			if ( '' === $t || preg_match( '/^(-{3,}|\*{3,})$/', $t ) ) {
				$flush_para();
				$flush_list();
				continue;
			}
			if ( preg_match( '/^(#{1,6})\s+(.+)$/u', $t, $m ) ) {
				$flush_para();
				$flush_list();
				$lvl   = min( 4, max( 2, strlen( $m[1] ) ) );
				$html .= '<h' . $lvl . '>' . $inline( trim( $m[2], ' #' ) ) . '</h' . $lvl . '>';
				continue;
			}
			if ( preg_match( '/^(?:[-*+]|(\d+)[.)])\s+(.+)$/u', $t, $m ) ) {
				$flush_para();
				$want = '' !== $m[1] ? 'ol' : 'ul';
				if ( $list !== $want ) {
					$flush_list();
					$html .= '<' . $want . '>';
					$list  = $want;
				}
				$html .= '<li>' . $inline( $m[2] ) . '</li>';
				continue;
			}
			$flush_list();
			$para[] = $t;
		}
		$flush_para();
		$flush_list();
		return $html;
	}

	/* ---------------------------------------------------------------- */
	/* [2.0.0] Brand voice, history, progress, translation               */
	/* ---------------------------------------------------------------- */

	/** One clean line of brand voice for the prompt ('' when neither is set). */
	public static function voice_line( string $tone, string $voice ): string {
		$tone  = in_array( $tone, self::TONES, true ) ? $tone : '';
		$voice = self::clean( $voice );
		if ( function_exists( 'mb_substr' ) && mb_strlen( $voice ) > self::VOICE_MAX ) {
			$voice = rtrim( mb_substr( $voice, 0, self::VOICE_MAX ) );
		}
		if ( '' === $tone && '' === $voice ) {
			return '';
		}
		return 'Brand voice: ' . trim( ( '' !== $tone ? $tone . ' tone' : '' ) . ( '' !== $tone && '' !== $voice ? '; ' : '' ) . $voice, ' ;' )
			. '. The voice changes the wording only, never the facts.';
	}

	/**
	 * Earlier descriptions of a product, newest first: [ html, t (unix), src ]. A text equal to
	 * the newest entry is not stored twice; at most $max are kept.
	 */
	public static function history_push( array $hist, string $html, int $t, string $src, int $max = self::HISTORY_MAX ): array {
		$hist = array_values( array_filter( $hist, static function ( $e ) { return is_array( $e ) && isset( $e['html'] ); } ) );
		if ( isset( $hist[0] ) && (string) $hist[0]['html'] === $html ) {
			return $hist;
		}
		array_unshift( $hist, [ 'html' => $html, 't' => $t, 'src' => $src ] );
		return array_slice( $hist, 0, max( 1, $max ) );
	}

	/** A short plain-text excerpt for the history list. */
	public static function excerpt( string $html, int $len = 90 ): string {
		$t = self::clean( $html );
		return mb_strlen( $t ) > $len ? rtrim( mb_substr( $t, 0, $len - 1 ) ) . '…' : $t;
	}

	/** Percent done of a bulk run [ total, done ]; 100 when there is nothing to do. */
	public static function percent( array $run ): int {
		$total = max( 0, (int) ( $run['total'] ?? 0 ) );
		$done  = max( 0, (int) ( $run['done'] ?? 0 ) );
		return 0 === $total ? 100 : (int) min( 100, floor( $done * 100 / $total ) );
	}

	public static function translate_url( string $base = self::API_BASE ): string {
		return rtrim( $base, '/' ) . '/api/translate';
	}

	/** Request body for POST /api/translate. */
	public static function translate_body( string $html, string $title, string $short, string $target, string $source = '' ): string {
		return (string) wp_json_encode( array_filter( [
			'html'            => $html,
			'title'           => $title,
			'short'           => $short,
			'target_language' => $target,
			'source_language' => $source,
		], static function ( $v ) { return '' !== $v; } ) );
	}

	/**
	 * Interpret a POST /api/translate reply.
	 *
	 * @return array ok, error, message, html, title, short, credits_remaining, rows_remaining
	 */
	public static function parse_translate( int $status, string $body ): array {
		$d = json_decode( $body, true );
		if ( 200 === $status && is_array( $d ) && ! empty( $d['success'] ) && is_string( $d['html'] ?? null ) && '' !== trim( $d['html'] ) ) {
			return [
				'ok'                => true,
				'error'             => '',
				'message'           => '',
				'html'              => trim( $d['html'] ),
				'title'             => is_string( $d['title'] ?? null ) ? trim( $d['title'] ) : '',
				'short'             => is_string( $d['short'] ?? null ) ? trim( $d['short'] ) : '',
				'credits_remaining' => isset( $d['credits_remaining'] ) ? (int) $d['credits_remaining'] : null,
				'rows_remaining'    => isset( $d['rows_remaining'] ) ? (int) $d['rows_remaining'] : null,
			];
		}
		$code = is_array( $d ) && is_string( $d['error'] ?? null ) ? $d['error'] : ( 0 === $status ? 'network_error' : 'http_' . $status );
		return [ 'ok' => false, 'error' => $code, 'message' => is_array( $d ) && is_string( $d['message'] ?? null ) ? $d['message'] : '', 'html' => '', 'title' => '', 'short' => '', 'credits_remaining' => null, 'rows_remaining' => null ];
	}

	/** What a translation is made from: equal fingerprints = nothing new to translate. */
	public static function translation_fp( string $html, string $title, string $short, string $target ): string {
		return hash( 'sha256', "t1\n" . $target . "\n" . $title . "\n" . $short . "\n" . $html );
	}

	/** Queue task of a translation into $lang (the multilingual plugin's code) with API code $api. */
	public static function task_translate( string $lang, string $api ): string {
		return 't:' . preg_replace( '/[^a-z0-9_-]/i', '', $lang ) . ':' . preg_replace( '/[^a-z_]/', '', $api );
	}

	/** [ lang, api ] of a translation task, null for anything else. */
	public static function parse_task( string $task ): ?array {
		return preg_match( '/^t:([a-z0-9_-]+):([a-z_]+)$/i', $task, $m ) ? [ $m[1], $m[2] ] : null;
	}

	/** Site language (de_DE, pt_PT, …) -> an API language code. */
	public static function lang_from_locale( string $locale ): string {
		$l = strtolower( str_replace( '-', '_', $locale ) );
		if ( 'pt_pt' === $l || 'pt_ao' === $l ) {
			return 'pt_eu';
		}
		if ( 'ua' === substr( $l, 0, 2 ) ) {
			return 'uk';
		}
		$short = substr( $l, 0, 2 );
		return in_array( $short, self::LANGS, true ) ? $short : 'en';
	}
}
