<?php
/**
 * [2.0.0] Earlier product descriptions, for Undo.
 *
 * WooCommerce products have no post revisions by default, so every time the add-on changes a
 * product description (an applied draft, an applied translation, a restore, or a generated text
 * saved with Update on the product screen) the text it replaces is kept in post meta
 * `_aict_woo_history` (newest first, at most AICT_Woo_Core::HISTORY_MAX). The product screen
 * lists them with Restore; the drafts screen offers Undo for products applied in the last run.
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AICT_Woo_History {

	const META = '_aict_woo_history';

	/** @return array list of [ html, t, src ], newest first */
	public static function get( int $id ): array {
		$h = get_post_meta( $id, self::META, true );
		return is_array( $h ) ? array_values( $h ) : [];
	}

	/** Keep $old_html as the newest earlier description of $id. */
	public static function record( int $id, string $old_html, string $src ): void {
		update_post_meta( $id, self::META, AICT_Woo_Core::history_push( self::get( $id ), $old_html, time(), sanitize_key( $src ) ) );
	}

	/**
	 * Write $html as the description of product $id, keeping the text it replaces. The caller
	 * has checked the capability (a screen action) or did so when the job was queued (cron).
	 */
	public static function apply_content( int $id, string $html, string $src ): bool {
		$old = (string) get_post_field( 'post_content', $id, 'raw' );
		if ( $old === $html ) {
			return true;
		}
		self::record( $id, $old, $src );
		$r = wp_update_post( [ 'ID' => $id, 'post_content' => $html ], true );
		return ! is_wp_error( $r ) && $r;
	}

	/**
	 * Put back history entry $idx (0 = the text before the last change). The current text goes
	 * into the history, so a restore can itself be undone.
	 *
	 * @return string|null the restored HTML, null when there is no such entry or no permission
	 */
	public static function restore( int $id, int $idx ): ?string {
		if ( 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$h = self::get( $id );
		if ( ! isset( $h[ $idx ]['html'] ) ) {
			return null;
		}
		$html = wp_kses_post( (string) $h[ $idx ]['html'] );
		unset( $h[ $idx ] );
		update_post_meta( $id, self::META, array_values( $h ) );
		return self::apply_content( $id, $html, 'restore' ) ? $html : null;
	}

	/**
	 * pre_post_update: a generated text was put into the editor (hidden field aict_woo_applied,
	 * with the box's nonce) and the product is now saved with another description: keep the old one.
	 */
	public static function before_update( $post_id, $data ): void {
		$post_id = (int) $post_id;
		if ( empty( $_POST['aict_woo_applied'] ) || ! isset( $_POST['aict_woo_save_nonce'] ) // phpcs:ignore WordPress.Security.NonceVerification -- verified on the next line
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aict_woo_save_nonce'] ) ), 'aict_woo_save_' . $post_id )
			|| 'product' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$old = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$new = is_array( $data ) && isset( $data['post_content'] ) ? (string) wp_unslash( $data['post_content'] ) : '';
		if ( '' !== trim( $old ) && $old !== $new ) {
			self::record( $post_id, $old, 'editor' );
		}
	}

	/** The source of an entry, for people. */
	public static function src_label( string $src ): string {
		switch ( $src ) {
			case 'bulk':
				return __( 'before a bulk draft was applied', 'aict-woo-descriptions' );
			case 'translation':
				return __( 'before a translation was applied', 'aict-woo-descriptions' );
			case 'restore':
				return __( 'before a restore', 'aict-woo-descriptions' );
		}
		return __( 'before a generated text was saved', 'aict-woo-descriptions' );
	}
}
