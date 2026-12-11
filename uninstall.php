<?php
/**
 * Removes the add-on's options, its bulk queue, its waiting drafts and the earlier texts kept
 * for Undo (2.0.0). Product texts it wrote (applied drafts, translated draft products) stay,
 * they belong to the shop.
 *
 * @package AICT_Woo_Descriptions
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( [ 'aict_woo_api_key', 'aict_woo_language', 'aict_woo_write_meta', 'aict_woo_api_base', 'aict_woo_bulk_queue', 'aict_woo_bulk_lock', 'aict_woo_bulk_stopped', 'aict_woo_bulk_run', 'aict_woo_tone', 'aict_woo_voice', 'aict_woo_auto_apply', 'aict_woo_review' ] as $aict_woo_opt ) {
	delete_option( $aict_woo_opt );
}
foreach ( [ '_aict_woo_draft', '_aict_woo_bulk_state', '_aict_woo_fp', '_aict_woo_applied_at', '_aict_woo_history', '_aict_woo_tfp' ] as $aict_woo_meta_key ) {
	delete_post_meta_by_key( $aict_woo_meta_key );
}
delete_transient( 'aict_woo_account' );
wp_clear_scheduled_hook( 'aict_woo_bulk_batch' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'aict_woo_bulk_batch', [], 'aict-woo-descriptions' );
}
