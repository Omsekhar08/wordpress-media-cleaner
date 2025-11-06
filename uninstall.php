<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

delete_option( 'mcleaner_results' );
delete_option( 'mcleaner_progress' );
// Keep settings, logs, and ignore list by design; comment next line to preserve.
delete_option( 'mcleaner_settings' );

