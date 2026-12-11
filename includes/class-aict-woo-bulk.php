<?php
/**
 * [1.1.0] Bulk generation from the Products list.
 *
 * Products → select → Bulk actions → "Generate descriptions (AI Central Tools)". The ids go
 * into a queue (option) that Action Scheduler (shipped with WooCommerce) or WP-Cron works
 * through a few products per run. Each result is stored as a DRAFT in post meta; the live
 * product description is never touched until a shop user applies the draft on the review
 * screen (WooCommerce → AI description drafts). A draft that still carries a fact-check
 * marker ("[verify: …]") cannot be applied. A product whose inputs (name, categories,
 * attributes, short description, language, meta setting) are unchanged since its last
 * applied or pending draft is skipped without a paid call, unless "Regenerate" is chosen.
 *
 * [2.0.0] Progress (OPT_RUN: total / done / drafts / applied / skipped / failed of the current
 * run, polled by the drafts screen), "Apply automatically" (AICT_Woo_Descriptions::OPT_AUTO: a
 * draft without a [verify] mark is applied at once), Undo (every applied text keeps the one it
 * replaced, AICT_Woo_History), translation jobs (queue entries [id, force, "t:<lang>:<api>"],
 * AICT_Woo_Translate) and a "Generate description" row action for one product (also the way in
 * for shops on WooCommerce's new block-based product editor).
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AICT_Woo_Bulk {

	const ACTION       = 'aict_woo_bulk_generate';
	const ACTION_FORCE = 'aict_woo_bulk_regenerate';
	const ACTION_TRANS = 'aict_woo_bulk_translate'; // [2.0.0]
	const HOOK         = 'aict_woo_bulk_batch';
	const GROUP        = 'aict-woo-descriptions';
	const BATCH        = 3;

	const OPT_QUEUE = 'aict_woo_bulk_queue';   // list of [product id, force]
	const OPT_LOCK  = 'aict_woo_bulk_lock';    // unix time the running batch may hold the queue until
	const OPT_STOP  = 'aict_woo_bulk_stopped'; // [error, t] when the queue stopped on a fatal error (1.1.1: the code, translated when shown)
	const OPT_RUN   = 'aict_woo_bulk_run';     // [2.0.0] the current run: total, done, drafts, applied, skipped, failed, created, ids (applied), t0, t1
	const RUN_IDS   = 200;                     // [2.0.0] applied product ids kept per run for the Undo list

	const META_DRAFT = '_aict_woo_draft';      // html, meta, missing, verify, fp, t
	const META_STATE = '_aict_woo_bulk_state'; // s (queued|skipped|failed|stopped), e (error code, 1.1.1), m, t
	const META_FP    = '_aict_woo_fp';         // fingerprint of the inputs of the last applied draft
	const META_AT    = '_aict_woo_applied_at';

	const PAGE = 'aict-woo-drafts';

	public static function init(): void {
		add_filter( 'bulk_actions-edit-product', [ __CLASS__, 'bulk_actions' ] );
		add_filter( 'handle_bulk_actions-edit-product', [ __CLASS__, 'handle_bulk' ], 10, 3 );
		add_action( self::HOOK, [ __CLASS__, 'process_batch' ] );
		add_action( 'admin_menu', [ __CLASS__, 'menu' ], 61 );
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
		add_action( 'admin_post_aict_woo_drafts', [ __CLASS__, 'handle_review' ] );
		add_action( 'admin_post_aict_woo_queue_one', [ __CLASS__, 'handle_queue_one' ] );
		add_action( 'wp_ajax_aict_woo_bulk_status', [ __CLASS__, 'ajax_status' ] );
		add_filter( 'post_row_actions', [ __CLASS__, 'row_actions' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
	}

	public static function has_key(): bool {
		return '' !== (string) get_option( AICT_Woo_Descriptions::OPT_KEY, '' );
	}

	/* ---------------------------------------------------------------- */
	/* Queue                                                             */
	/* ---------------------------------------------------------------- */

	public static function bulk_actions( array $actions ): array {
		if ( self::has_key() && current_user_can( 'edit_products' ) ) {
			$actions[ self::ACTION ]       = __( 'Generate descriptions (AI Central Tools)', 'aict-woo-descriptions' );
			$actions[ self::ACTION_FORCE ] = __( 'Regenerate descriptions, also unchanged products (AI Central Tools)', 'aict-woo-descriptions' );
			if ( '' !== AICT_Woo_Translate::provider() ) {
				$actions[ self::ACTION_TRANS ] = __( 'Translate descriptions to the other languages (AI Central Tools)', 'aict-woo-descriptions' );
			}
		}
		return $actions;
	}

	/** [2.0.0] "Generate description" under a product's name in the Products list. */
	public static function row_actions( array $actions, $post ): array {
		if ( is_object( $post ) && 'product' === $post->post_type && self::has_key() && current_user_can( 'edit_post', $post->ID ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=aict_woo_queue_one&id=' . (int) $post->ID ), 'aict_woo_queue_one_' . (int) $post->ID );
			$actions['aict_woo'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Generate description (AI)', 'aict-woo-descriptions' ) . '</a>';
		}
		return $actions;
	}

	public static function handle_queue_one(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'aict_woo_queue_one_' . $id );
		if ( ! $id || 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You cannot edit this product.', 'aict-woo-descriptions' ), 403 );
		}
		$n = self::queue( [ $id ], false, '' );
		wp_safe_redirect( add_query_arg( 'aict_woo_queued', $n, self::review_url() ) );
		exit;
	}

	/**
	 * [2.0.0] Put ids (already checked: products the user may edit) into the queue as one task.
	 * A new run starts when the queue was empty. @return int entries added
	 */
	public static function queue( array $ids, bool $force, string $task ): int {
		if ( ! $ids ) {
			return 0;
		}
		$queue = (array) get_option( self::OPT_QUEUE, [] );
		$run   = $queue ? (array) get_option( self::OPT_RUN, [] ) : [];
		$new   = AICT_Woo_Core::queue_add( $queue, $ids, $force, $task );
		$added = count( $new ) - count( $queue );
		foreach ( $ids as $id ) {
			update_post_meta( (int) $id, self::META_STATE, [ 's' => 'queued', 'm' => '', 't' => time() ] );
		}
		update_option( self::OPT_QUEUE, $new, false );
		$run          = self::run_defaults( $run );
		$run['total'] += max( 0, $added );
		update_option( self::OPT_RUN, $run, false );
		delete_option( self::OPT_STOP );
		self::schedule();
		return max( 0, $added );
	}

	public static function run_defaults( array $run ): array {
		return array_merge( [ 'total' => 0, 'done' => 0, 'drafts' => 0, 'applied' => 0, 'skipped' => 0, 'failed' => 0, 'created' => 0, 'ids' => [], 't0' => time(), 't1' => 0 ], $run );
	}

	/** [2.0.0] Count one finished entry in the run record. */
	private static function count_run( string $what, int $id = 0 ): void {
		$run = self::run_defaults( (array) get_option( self::OPT_RUN, [] ) );
		$run['done']++;
		if ( isset( $run[ $what ] ) && 'ids' !== $what ) {
			$run[ $what ]++;
		}
		if ( 'applied' === $what && $id && count( $run['ids'] ) < self::RUN_IDS ) {
			$run['ids'][] = $id;
		}
		if ( $run['done'] >= $run['total'] ) {
			$run['t1'] = time();
		}
		update_option( self::OPT_RUN, $run, false );
	}

	/** Queue the selected products the user may edit; nothing is called here. */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, [ self::ACTION, self::ACTION_FORCE, self::ACTION_TRANS ], true ) || ! self::has_key() ) {
			return $redirect;
		}
		$ok = [];
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && 'product' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
				$ok[] = $id;
			}
		}
		$n = 0;
		if ( self::ACTION_TRANS === $action ) {
			$n = self::queue_translations( $ok, false );
		} elseif ( $ok ) {
			$n = self::queue( $ok, self::ACTION_FORCE === $action, '' );
		}
		return add_query_arg( 'aict_woo_queued', $n, $redirect );
	}

	/**
	 * [2.0.0] One translation task per original product and per other language the API writes;
	 * $only limits the languages (the product screen's checkboxes). @return int tasks added
	 */
	public static function queue_translations( array $ids, bool $force, array $only = [] ): int {
		$n = 0;
		foreach ( $ids as $id ) {
			foreach ( AICT_Woo_Translate::targets( (int) $id ) as $lang => $t ) {
				if ( '' === $t['api'] || ( $only && ! in_array( (string) $lang, $only, true ) ) || ( ! $t['target'] && ! $t['creatable'] ) ) {
					continue;
				}
				$n += self::queue( [ (int) $id ], $force, AICT_Woo_Core::task_translate( (string) $lang, $t['api'] ) );
			}
		}
		return $n;
	}

	/**
	 * Run the next batch soon: Action Scheduler when WooCommerce has it, else WP-Cron.
	 * $follow_up: called from inside a running batch, where as_has_scheduled_action() also
	 * counts the running action itself, so the check would stall the queue.
	 */
	public static function schedule( bool $follow_up = false ): string {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( $follow_up || ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, [], self::GROUP );
			}
			return 'action-scheduler';
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		return 'wp-cron';
	}

	/** Take the lock for one batch (a crashed run frees it after 5 minutes). */
	private static function lock(): bool {
		$until = time() + 300;
		if ( add_option( self::OPT_LOCK, $until, '', false ) ) {
			return true;
		}
		if ( (int) get_option( self::OPT_LOCK, 0 ) > time() ) {
			return false;
		}
		update_option( self::OPT_LOCK, $until, false );
		return true;
	}

	/**
	 * One batch: up to BATCH products. The queue is shortened before the calls, so a crash
	 * never bills the same product twice. A fatal API error (no credits, wrong key, plan)
	 * stops the queue: every product still waiting is marked "stopped" and nothing more is called.
	 *
	 * @return array counts: drafts, skipped, failed, stopped
	 */
	public static function process_batch(): array {
		$n = [ 'drafts' => 0, 'skipped' => 0, 'failed' => 0, 'stopped' => 0 ];
		if ( ! self::lock() ) {
			return $n;
		}
		try {
			list( $take, $rest ) = AICT_Woo_Core::queue_take( (array) get_option( self::OPT_QUEUE, [] ), self::BATCH );
			update_option( self::OPT_QUEUE, $rest, false );
			foreach ( $take as $i => $e ) {
				$r = self::process_entry( $e );
				if ( ! empty( $r['skipped'] ) ) {
					$n['skipped']++;
					self::count_run( 'skipped' );
				} elseif ( $r['ok'] ) {
					$n['drafts']++;
					self::count_run( ! empty( $r['applied'] ) ? 'applied' : ( ! empty( $r['created'] ) ? 'created' : 'drafts' ), (int) ( $r['applied_id'] ?? 0 ) );
				} else {
					$n['failed']++;
					self::count_run( 'failed' );
					if ( AICT_Woo_Core::is_fatal( (string) $r['error'] ) ) {
						$left = array_merge( array_slice( $take, $i + 1 ), (array) get_option( self::OPT_QUEUE, [] ) );
						foreach ( $left as $l ) {
							update_post_meta( (int) $l[0], self::META_STATE, [ 's' => 'stopped', 'e' => (string) $r['error'], 'm' => '', 't' => time() ] );
							$n['stopped']++;
						}
						update_option( self::OPT_QUEUE, [], false );
						$run       = self::run_defaults( (array) get_option( self::OPT_RUN, [] ) );
						$run['t1'] = time();
						update_option( self::OPT_RUN, $run, false );
						// [1.1.1] The code, not the text: the text is translated when shown, in the
						// reader's language (the batch runs in the site's locale).
						update_option( self::OPT_STOP, [ 'error' => (string) $r['error'], 't' => time() ], false );
						break;
					}
				}
			}
		} finally {
			delete_option( self::OPT_LOCK );
		}
		if ( (array) get_option( self::OPT_QUEUE, [] ) ) {
			self::schedule( true );
		}
		return $n;
	}

	/** [2.0.0] One queue entry: a description ([id, force]) or a translation ([id, force, task]). */
	public static function process_entry( array $e ): array {
		$id   = (int) ( $e[0] ?? 0 );
		$task = AICT_Woo_Core::parse_task( (string) ( $e[2] ?? '' ) );
		if ( null === $task ) {
			return self::process_one( $id, ! empty( $e[1] ) );
		}
		$r = AICT_Woo_Translate::run( $id, $task[0], $task[1], ! empty( $e[1] ), AICT_Woo_Descriptions::auto_apply() );
		if ( ! $r['ok'] ) {
			update_post_meta( $id, self::META_STATE, [ 's' => 'failed', 'e' => (string) $r['error'], 'm' => (string) $r['message'], 'l' => $task[0], 't' => time() ] );
		} else {
			delete_post_meta( $id, self::META_STATE );
		}
		if ( ! empty( $r['applied'] ) ) {
			$r['applied_id'] = (int) $r['target'];
		}
		return $r;
	}

	/**
	 * Generate one product into a draft. Writes post_content only with "Apply automatically" on,
	 * for a draft without a [verify] mark, keeping the replaced text for Undo (2.0.0).
	 */
	public static function process_one( int $id, bool $force = false ): array {
		if ( 'product' !== get_post_type( $id ) ) {
			return [ 'ok' => false, 'error' => 'not_product', 'message' => '' ];
		}
		$facts = AICT_Woo_Descriptions::product_facts( $id );
		$fp    = AICT_Woo_Descriptions::fingerprint_for( $facts );
		$draft = get_post_meta( $id, self::META_DRAFT, true );
		if ( ! $force && ( (string) get_post_meta( $id, self::META_FP, true ) === $fp || ( is_array( $draft ) && ( $draft['fp'] ?? '' ) === $fp ) ) ) {
			update_post_meta( $id, self::META_STATE, [ 's' => 'skipped', 'm' => '', 't' => time() ] );
			return [ 'ok' => true, 'skipped' => true, 'error' => '', 'message' => '' ];
		}
		$r = AICT_Woo_Descriptions::generate( $facts );
		if ( ! $r['ok'] ) {
			update_post_meta( $id, self::META_STATE, [ 's' => 'failed', 'e' => (string) $r['error'], 'm' => (string) ( $r['api_message'] ?? '' ), 't' => time() ] );
			return [ 'ok' => false, 'error' => $r['error'], 'message' => $r['message'] ];
		}
		update_post_meta( $id, self::META_DRAFT, [
			'html'    => $r['html'],
			'meta'    => $r['meta'],
			'missing' => $r['missing'],
			'verify'  => $r['verify'],
			'fp'      => $r['fp'],
			't'       => time(),
		] );
		delete_post_meta( $id, self::META_STATE );
		if ( AICT_Woo_Descriptions::auto_apply() && empty( $r['verify'] ) && 'applied' === self::apply_draft( $id, $r['html'], $r['meta'], false ) ) {
			return [ 'ok' => true, 'error' => '', 'message' => '', 'credits' => $r['credits'], 'applied' => true, 'applied_id' => $id ];
		}
		return [ 'ok' => true, 'error' => '', 'message' => '', 'credits' => $r['credits'] ];
	}

	/* ---------------------------------------------------------------- */
	/* Apply a draft                                                     */
	/* ---------------------------------------------------------------- */

	/**
	 * Apply a draft to the product (the shop user clicked Apply). $html is the edited text
	 * from the review screen. Refused while it still has a fact-check marker.
	 *
	 * [2.0.0] $check_cap false: the background run with "Apply automatically" (the capability was
	 * checked when the product was queued). The replaced text is kept for Undo.
	 *
	 * @return string 'applied' | 'verify' | 'empty' | 'none' | 'denied'
	 */
	public static function apply_draft( int $id, string $html, string $meta, bool $check_cap = true ): string {
		if ( 'product' !== get_post_type( $id ) || ( $check_cap && ! current_user_can( 'edit_post', $id ) ) ) {
			return 'denied';
		}
		$draft = get_post_meta( $id, self::META_DRAFT, true );
		if ( ! is_array( $draft ) ) {
			return 'none';
		}
		$html = wp_kses_post( $html );
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return 'empty';
		}
		if ( AICT_Woo_Core::has_verify_marker( wp_strip_all_tags( $html ) ) ) {
			return 'verify';
		}
		$translation = 'translation' === ( $draft['kind'] ?? '' );
		if ( ! AICT_Woo_History::apply_content( $id, $html, $translation ? 'translation' : 'bulk' ) ) {
			return 'denied';
		}
		if ( ! $translation && AICT_Woo_Descriptions::writes_meta() ) {
			AICT_Woo_Descriptions::write_seo_meta( $id, sanitize_text_field( $meta ) );
		}
		if ( $translation ) {
			update_post_meta( $id, AICT_Woo_Translate::META_TFP, (string) ( $draft['tfp'] ?? '' ) );
		} else {
			update_post_meta( $id, self::META_FP, (string) ( $draft['fp'] ?? '' ) );
		}
		update_post_meta( $id, self::META_AT, time() );
		delete_post_meta( $id, self::META_DRAFT );
		delete_post_meta( $id, self::META_STATE );
		return 'applied';
	}

	public static function discard_draft( int $id ): void {
		if ( current_user_can( 'edit_post', $id ) ) {
			delete_post_meta( $id, self::META_DRAFT );
			delete_post_meta( $id, self::META_STATE );
		}
	}

	/* ---------------------------------------------------------------- */
	/* Admin: notice + review screen                                     */
	/* ---------------------------------------------------------------- */

	/** @return int[] product ids with a waiting draft */
	public static function draft_ids( int $limit = 200 ): array {
		return array_map( 'intval', (array) get_posts( [
			'post_type'      => 'product',
			'post_status'    => 'any',
			'meta_key'       => self::META_DRAFT, // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'         => 'ids',
			'posts_per_page' => $limit,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		] ) );
	}

	/** @return int[] product ids whose last bulk run failed or was stopped */
	public static function failed_ids( int $limit = 100 ): array {
		$out = [];
		foreach ( (array) get_posts( [
			'post_type'      => 'product',
			'post_status'    => 'any',
			'meta_key'       => self::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'         => 'ids',
			'posts_per_page' => $limit,
		] ) as $id ) {
			$s = get_post_meta( (int) $id, self::META_STATE, true );
			if ( is_array( $s ) && in_array( $s['s'] ?? '', [ 'failed', 'stopped' ], true ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	public static function counts(): array {
		$drafts = self::draft_ids();
		$check  = 0;
		foreach ( $drafts as $id ) {
			$d = get_post_meta( $id, self::META_DRAFT, true );
			if ( is_array( $d ) && ! empty( $d['verify'] ) ) {
				$check++;
			}
		}
		$run = self::run_defaults( (array) get_option( self::OPT_RUN, [] ) );
		return [
			'queued'  => count( (array) get_option( self::OPT_QUEUE, [] ) ),
			'drafts'  => count( $drafts ),
			'check'   => $check,
			'failed'  => count( self::failed_ids() ),
			'total'   => (int) $run['total'],
			'done'    => (int) $run['done'],
			'applied' => (int) $run['applied'],
			'created' => (int) $run['created'],
			'skipped' => (int) $run['skipped'],
			'percent' => AICT_Woo_Core::percent( $run ),
		];
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'AI description drafts', 'aict-woo-descriptions' ), __( 'AI description drafts', 'aict-woo-descriptions' ), 'edit_products', self::PAGE, [ __CLASS__, 'review_page' ] );
	}

	/**
	 * [1.1.1] The reason a run stopped or failed, in the reader's language: from the stored
	 * error code; a stored message (the API's own words, or a record from 1.1.0) only when the
	 * code has no text of its own.
	 */
	public static function state_text( array $s ): string {
		$code = (string) ( $s['error'] ?? $s['e'] ?? '' );
		$msg  = (string) ( $s['message'] ?? $s['m'] ?? '' );
		return '' === $code ? $msg : AICT_Woo_Descriptions::error_text( [ 'error' => $code, 'message' => $msg ] );
	}

	public static function review_url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/** On the Products list and the drafts screen: what the queue is doing. */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( 'edit_products' ) || ! ( 'edit-product' === $screen->id || false !== strpos( (string) $screen->id, self::PAGE ) ) ) {
			return;
		}
		$lines = [];
		if ( isset( $_GET['aict_woo_queued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			/* translators: %d: number of products */
			$lines[] = sprintf( __( 'Products queued for descriptions: %d. They are written in the background, a few at a time, and wait as drafts for your review.', 'aict-woo-descriptions' ), absint( $_GET['aict_woo_queued'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$c = self::counts();
		if ( $c['queued'] ) {
			/* translators: %d: number of products */
			$lines[] = sprintf( __( 'Still in the queue: %d.', 'aict-woo-descriptions' ), $c['queued'] );
		}
		if ( $c['drafts'] ) {
			/* translators: %d: number of drafts */
			$lines[] = sprintf( __( 'Drafts ready for review: %d.', 'aict-woo-descriptions' ), $c['drafts'] );
		}
		if ( $c['check'] ) {
			/* translators: %d: number of drafts */
			$lines[] = sprintf( __( 'Drafts that need your check: %d.', 'aict-woo-descriptions' ), $c['check'] );
		}
		$stop = get_option( self::OPT_STOP, [] );
		if ( is_array( $stop ) && ( ! empty( $stop['error'] ) || ! empty( $stop['message'] ) ) ) {
			$lines[] = __( 'The queue stopped:', 'aict-woo-descriptions' ) . ' ' . self::state_text( $stop );
		}
		if ( ! $lines ) {
			return;
		}
		$link = false === strpos( (string) $screen->id, self::PAGE ) && ( $c['drafts'] || $c['failed'] )
			? ' <a href="' . esc_url( self::review_url() ) . '">' . esc_html__( 'Review drafts', 'aict-woo-descriptions' ) . '</a>'
			: '';
		echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'AI Central Tools', 'aict-woo-descriptions' ) . ':</strong> ' . esc_html( implode( ' ', $lines ) ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $link is escaped above
	}

	/** [2.0.0] Progress of the current run (filled and refreshed by assets/aict-woo-drafts.js). */
	public static function progress_box(): void {
		$c = self::counts();
		if ( ! $c['total'] ) {
			return;
		}
		echo '<div class="aict-woo-progress" id="aict-woo-progress"><p><strong>' . esc_html__( 'Current run', 'aict-woo-descriptions' ) . '</strong></p>'
			. '<progress id="aict-woo-bar" max="100" value="' . esc_attr( (string) $c['percent'] ) . '">' . esc_html( $c['percent'] . ' %' ) . '</progress> '
			. '<span id="aict-woo-progress-text" role="status" aria-live="polite">' . esc_html( self::progress_text( $c ) ) . '</span></div>';
	}

	public static function progress_text( array $c ): string {
		return sprintf(
			/* translators: 1: finished entries, 2: all entries, 3: drafts, 4: applied, 5: new translated products, 6: skipped, 7: not written */
			__( 'Done %1$d of %2$d. Drafts: %3$d. Applied: %4$d. New translations: %5$d. Unchanged, skipped: %6$d. Not written: %7$d.', 'aict-woo-descriptions' ),
			$c['done'], $c['total'], $c['drafts'], $c['applied'], $c['created'], $c['skipped'], $c['failed']
		);
	}

	/** [2.0.0] Products applied in the current run, each with Undo. */
	public static function applied_list(): void {
		$run = self::run_defaults( (array) get_option( self::OPT_RUN, [] ) );
		$ids = array_values( array_unique( array_map( 'intval', (array) $run['ids'] ) ) );
		$ids = array_filter( $ids, static function ( $id ) { return 'product' === get_post_type( $id ) && AICT_Woo_History::get( $id ); } );
		if ( ! $ids ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Applied in this run', 'aict-woo-descriptions' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'aict_woo_drafts', 'aict_woo_drafts_nonce' );
		echo '<input type="hidden" name="action" value="aict_woo_drafts"><ul>';
		foreach ( $ids as $id ) {
			echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a> '
				. '<button type="submit" class="button button-small" name="undo_one" value="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Undo', 'aict-woo-descriptions' ) . '</button></li>';
		}
		echo '</ul></form>';
	}

	/** [2.0.0] GET counts for the drafts screen's progress bar. */
	public static function ajax_status(): void {
		check_ajax_referer( 'aict_woo_status', 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( [], 403 );
		}
		$c         = self::counts();
		$c['text'] = self::progress_text( $c );
		wp_send_json_success( $c );
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'aict-woo', plugins_url( 'assets/aict-woo.css', AICT_WOO_FILE ), [], AICT_WOO_VERSION );
		wp_enqueue_script( 'aict-woo-drafts', plugins_url( 'assets/aict-woo-drafts.js', AICT_WOO_FILE ), [], AICT_WOO_VERSION, true );
		wp_localize_script( 'aict-woo-drafts', 'AICT_WOO_DRAFTS', [
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'aict_woo_status' ),
		] );
	}

	public static function review_page(): void {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'AI description drafts', 'aict-woo-descriptions' ) . '</h1>';
		if ( isset( $_GET['applied'] ) || isset( $_GET['kept'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			/* translators: 1: applied drafts, 2: drafts kept because they need a check */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Applied: %1$d. Kept for your check: %2$d.', 'aict-woo-descriptions' ), absint( $_GET['applied'] ?? 0 ), absint( $_GET['kept'] ?? 0 ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( isset( $_GET['undone'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The earlier description is back.', 'aict-woo-descriptions' ) . '</p></div>';
		}
		self::progress_box();
		echo '<p>' . ( AICT_Woo_Descriptions::auto_apply()
			? esc_html__( 'Apply automatically is on: drafts without a [verify: …] mark are applied as soon as they are written, and the earlier text is kept for Undo. Drafts with a mark wait here.', 'aict-woo-descriptions' )
			: esc_html__( 'Each draft waits here until you apply it; the live product description does not change before that. Edit the text if needed. A draft with a [verify: …] mark cannot be applied until you confirm or remove the claim.', 'aict-woo-descriptions' ) ) . '</p>';
		$ids = self::draft_ids();
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No drafts are waiting. Select products in Products and choose Generate descriptions (AI Central Tools) in Bulk actions.', 'aict-woo-descriptions' ) . '</p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'aict_woo_drafts', 'aict_woo_drafts_nonce' );
			echo '<input type="hidden" name="action" value="aict_woo_drafts">';
			echo '<p><button type="submit" class="button button-primary" name="apply_all" value="1">' . esc_html__( 'Apply all drafts without a [verify] mark', 'aict-woo-descriptions' ) . '</button></p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'aict-woo-descriptions' ) . '</th><th>' . esc_html__( 'Draft description', 'aict-woo-descriptions' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $ids as $id ) {
				$d = get_post_meta( $id, self::META_DRAFT, true );
				if ( ! is_array( $d ) ) {
					continue;
				}
				echo '<tr><td><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '"><strong>' . esc_html( get_the_title( $id ) ) . '</strong></a>';
				if ( 'translation' === ( $d['kind'] ?? '' ) ) {
					/* translators: %s: name of the original product */
					echo '<p class="description">' . esc_html( sprintf( __( 'Translation of %s', 'aict-woo-descriptions' ), get_the_title( (int) ( $d['from'] ?? 0 ) ) ) ) . '</p>';
				}
				if ( ! empty( $d['verify'] ) ) {
					echo '<p style="color:#8a4b00"><strong>' . esc_html__( 'Needs your check: confirm or remove the [verify: …] claims in the text.', 'aict-woo-descriptions' ) . '</strong></p>';
				}
				if ( '' !== (string) ( $d['missing'] ?? '' ) ) {
					echo '<p class="description">' . esc_html( (string) $d['missing'] ) . '</p>';
				}
				echo '</td><td><input type="hidden" name="ids[]" value="' . esc_attr( (string) $id ) . '">'
					. '<details><summary>' . esc_html__( 'Preview: now and after Apply', 'aict-woo-descriptions' ) . '</summary><div class="aict-woo-compare">'
					. '<div><strong>' . esc_html__( 'Now', 'aict-woo-descriptions' ) . '</strong><div class="aict-woo-pane">' . wp_kses_post( (string) get_post_field( 'post_content', $id, 'raw' ) ) . '</div></div>'
					. '<div><strong>' . esc_html__( 'After Apply', 'aict-woo-descriptions' ) . '</strong><div class="aict-woo-pane">' . wp_kses_post( (string) $d['html'] ) . '</div></div>'
					. '</div></details>'
					. '<label class="screen-reader-text" for="aict-html-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Draft description', 'aict-woo-descriptions' ) . '</label>'
					. '<textarea id="aict-html-' . esc_attr( (string) $id ) . '" name="html[' . esc_attr( (string) $id ) . ']" rows="8" style="width:100%">' . esc_textarea( (string) $d['html'] ) . '</textarea>'
					. '<label for="aict-meta-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Meta description', 'aict-woo-descriptions' ) . '</label>'
					. '<input type="text" id="aict-meta-' . esc_attr( (string) $id ) . '" name="meta[' . esc_attr( (string) $id ) . ']" value="' . esc_attr( (string) $d['meta'] ) . '" maxlength="320" style="width:100%"></td>'
					. '<td><button type="submit" class="button button-primary" name="apply_one" value="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Apply', 'aict-woo-descriptions' ) . '</button> '
					. '<button type="submit" class="button" name="discard_one" value="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Discard', 'aict-woo-descriptions' ) . '</button></td></tr>';
			}
			echo '</tbody></table></form>';
		}
		self::applied_list();
		$failed = self::failed_ids();
		if ( $failed ) {
			echo '<h2>' . esc_html__( 'Not written', 'aict-woo-descriptions' ) . '</h2><ul>';
			foreach ( $failed as $id ) {
				$s = get_post_meta( $id, self::META_STATE, true );
				$lang = is_array( $s ) && ! empty( $s['l'] ) ? ' (' . (string) $s['l'] . ')' : '';
				echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) . $lang ) . '</a>: ' . esc_html( self::state_text( is_array( $s ) ? $s : [] ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/** The review form: apply one, discard one, or apply all without a marker. */
	public static function handle_review(): void {
		check_admin_referer( 'aict_woo_drafts', 'aict_woo_drafts_nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'You cannot edit products.', 'aict-woo-descriptions' ), 403 );
		}
		$res = self::review_action( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field is sanitised in apply_draft()
		wp_safe_redirect( add_query_arg( isset( $res['undone'] ) ? [ 'undone' => $res['undone'] ] : [ 'applied' => $res['applied'], 'kept' => $res['kept'] ], self::review_url() ) );
		exit;
	}

	/** @return array applied, kept (drafts left because of a marker or an empty text) */
	public static function review_action( array $post ): array {
		$html = is_array( $post['html'] ?? null ) ? $post['html'] : [];
		$meta = is_array( $post['meta'] ?? null ) ? $post['meta'] : [];
		$res  = [ 'applied' => 0, 'kept' => 0 ];
		if ( ! empty( $post['discard_one'] ) ) {
			self::discard_draft( absint( $post['discard_one'] ) );
			return $res;
		}
		if ( ! empty( $post['undo_one'] ) ) { // [2.0.0] the text before the last change comes back
			$res['undone'] = null !== AICT_Woo_History::restore( absint( $post['undo_one'] ), 0 ) ? 1 : 0;
			return $res;
		}
		$ids = ! empty( $post['apply_one'] ) ? [ absint( $post['apply_one'] ) ] : ( ! empty( $post['apply_all'] ) ? array_map( 'absint', (array) ( $post['ids'] ?? [] ) ) : [] );
		foreach ( $ids as $id ) {
			if ( ! isset( $html[ $id ] ) ) {
				continue;
			}
			$r = self::apply_draft( $id, (string) $html[ $id ], (string) ( $meta[ $id ] ?? '' ) );
			if ( 'applied' === $r ) {
				$res['applied']++;
			} elseif ( 'verify' === $r || 'empty' === $r ) {
				$res['kept']++;
			}
		}
		return $res;
	}
}
