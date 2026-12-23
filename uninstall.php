<?php
/**
 * Deleting the plugin cancels its access to Planning Center and removes its keys and
 * everything it saved from there. Its color and cache settings stay, for reinstalling.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

require_once __DIR__ . '/includes/class-ccgrp-oauth.php';
CCGRP_OAuth::uninstall();

delete_option( 'ccgrp_app_id' );
delete_option( 'ccgrp_secret' );

global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options}
     WHERE option_name LIKE '\_transient\_ccgrp%'
        OR option_name LIKE '\_transient\_timeout\_ccgrp%'"
);
