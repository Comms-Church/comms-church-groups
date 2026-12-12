<?php
/**
 * Deleting the plugin removes its connection to Planning Center.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

delete_option( 'ccgrp_oauth' );
