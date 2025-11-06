<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( defined( 'WP_CLI' ) && WP_CLI ) {
  class Media_Cleaner_CLI_Command {
    /**
     * Scan media usage.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Do not delete anything; only report.
     *
     * [--batch=<n>]
     * : Batch size (default 500).
     *
     * [--only=<phase>]
     * : Restrict to a single phase (posts|featured|meta|theme|widgets|woocommerce|shortcodes).
     *
     * ## EXAMPLES
     *
     *   wp media-cleaner scan --dry-run
     */
    public function scan( $args, $assoc_args ) {
      $dry = isset( $assoc_args['dry-run'] );
      $batch = isset( $assoc_args['batch'] ) ? intval( $assoc_args['batch'] ) : 500;
      $only = isset( $assoc_args['only'] ) ? (array) $assoc_args['only'] : [];

      $scanner = new Media_Cleaner_Scanner( null, $batch );
      $rows = $scanner->scan_all( [
        'phases' => $only ?: [ 'posts', 'featured', 'meta', 'theme', 'widgets', 'woocommerce', 'shortcodes' ],
      ] );
      

      update_option( 'mcleaner_results', $rows, false );
      if ( $dry ) {
        \WP_CLI\Utils\format_items( 'table', array_map( function( $r ){
          return [
            'ID' => $r['ID'],
            'file' => $r['file'],
            'type' => $r['type'],
            'usage' => $r['usage_count'],
          ];
        }, $rows ), [ 'ID', 'file', 'type', 'usage' ] );
      } else {
        \WP_CLI::success( 'Scan complete and cached.' );
      }
    }
  }

  WP_CLI::add_command( 'media-cleaner', 'Media_Cleaner_CLI_Command' );
}
