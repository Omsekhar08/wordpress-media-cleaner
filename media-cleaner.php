<?php
/**
 * Plugin Name: Media Cleaner for Wordpress
 * Description: Scan the entire site for media usage and safely delete unused files.
 * Version: 1.0.1
 * Author: Om Sekhar Sura
 * License: GPLv2 or later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'MCLEANER_PATH', plugin_dir_path( __FILE__ ) );
define( 'MCLEANER_URL', plugin_dir_url( __FILE__ ) );
define( 'MCLEANER_VER', '1.0.0' );

require_once MCLEANER_PATH . 'includes/class-media-cleaner-scanner.php';
require_once MCLEANER_PATH . 'includes/class-media-cleaner-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
  require_once MCLEANER_PATH . 'includes/class-media-cleaner-cli.php';
}


add_action( 'plugins_loaded', function() {
  // Nothing special here yet; classes are autoloaded above.
} );

register_activation_hook( __FILE__, function() {
  // Create options for results and settings.
  add_option( 'mcleaner_results', [] );
  add_option( 'mcleaner_progress', [] );
  add_option( 'mcleaner_settings', [
    'low_resource_mode' => false,
    'ignore_ids' => [],
    'last_scanned' => '',
  ] );
} );

register_deactivation_hook( __FILE__, function() {
  // Keep results by default so users can review after deactivation.
} );
