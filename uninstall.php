<?php
/**
 * Removes everything the plugin stored.
 *
 * @package Asizor_Sales_Tax
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off cleanup of this plugin's own options.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", 'asizor\_%' ) );

require_once __DIR__ . '/includes/class-rate-rows.php';
Asizor_Rate_Rows::delete_all();

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'asizor' );
}
