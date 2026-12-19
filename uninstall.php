<?php
/**
 * GV Forms uninstall: removes the plugin's settings. Messages and bookings
 * are business records and stay, unless wp-config.php defines
 * GV_FORMS_DELETE_DATA_ON_UNINSTALL as true.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

remove_role( 'gv_booking_manager' );
wp_clear_scheduled_hook( 'gv_forms_mail_check' );

global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_gv\\_graph\\_token\\_%' OR option_name LIKE '\\_transient\\_timeout\\_gv\\_graph\\_token\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'gv\\_forms\\_%' OR option_name LIKE '\\_transient\\_gv\\_rate\\_%' OR option_name LIKE '\\_transient\\_timeout\\_gv\\_rate\\_%'" );

if ( defined( 'GV_FORMS_DELETE_DATA_ON_UNINSTALL' ) && GV_FORMS_DELETE_DATA_ON_UNINSTALL ) {
    $ids = get_posts( array( 'post_type' => 'gv_message', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
    foreach ( $ids as $id ) {
        wp_delete_post( $id, true );
    }
}
