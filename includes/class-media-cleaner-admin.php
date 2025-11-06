<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once MCLEANER_PATH . 'includes/class-media-cleaner-list-table.php';

class Media_Cleaner_Admin {
  public function __construct() {
    add_action( 'admin_menu', [ $this, 'menu' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
    add_action( 'wp_ajax_mcleaner_scan', [ $this, 'ajax_scan' ] );
    add_action( 'wp_ajax_mcleaner_clear_cache', [ $this, 'ajax_clear' ] );
    add_action( 'wp_ajax_mcleaner_delete', [ $this, 'ajax_delete' ] );
  }
  

  public function menu() {
    add_menu_page(
      'Media Cleaner',
      'Media Cleaner',
      'manage_options',
      'media-cleaner',
      [ $this, 'page' ],
      'dashicons-trash',
      65
    );
  }

  public function assets( $hook ) {
    if ( $hook !== 'toplevel_page_media-cleaner' ) return;
    wp_enqueue_style( 'mcleaner-admin', MCLEANER_URL . 'assets/css/admin.css', [], MCLEANER_VER );
    wp_enqueue_script( 'mcleaner-admin', MCLEANER_URL . 'assets/js/admin.js', [ 'jquery' ], MCLEANER_VER, true );
    wp_localize_script( 'mcleaner-admin', 'MCLEANER', [
      'ajaxurl' => admin_url( 'admin-ajax.php' ),
      'nonce'   => wp_create_nonce( 'mcleaner' ),
    ] );
  }

  public function page() {
    $settings = get_option( 'mcleaner_settings', [] );
    $results = get_option( 'mcleaner_results', [] );
    $table = new Media_Cleaner_List_Table( $results );
    $table->prepare_items();
    ?>
    <div class="wrap">
      <h1>Media Cleaner</h1>
      <div class="mcleaner-actions">
        <button id="mcleaner-scan" class="button button-primary">Scan Site</button>
        <button id="mcleaner-clear" class="button">Clear Cache & Rescan</button>
        <label><input type="checkbox" id="mcleaner-dry-run" /> Dry Run</label>
        <label><input type="checkbox" id="mcleaner-low-resource" <?php checked( ! empty( $settings['low_resource_mode'] ) ); ?> /> Low Resource Mode</label>
      </div>
      <div id="mcleaner-progress" class="mcleaner-progress"><span class="bar"></span><span class="text">Idle</span></div>
      <form id="mcleaner-form" method="post">
        <?php $table->display(); ?>
      </form>
      <div id="mcleaner-modal" style="display:none;">
        <div class="mcleaner-modal-content">
          <button class="mcleaner-close button">Close</button>
          <pre id="mcleaner-modal-body"></pre>
        </div>
      </div>
    </div>
    <?php
  }

  public function ajax_scan() {
    check_ajax_referer( 'mcleaner', 'nonce' );

    $dry = ! empty( $_POST['dry'] );
    $low = ! empty( $_POST['low'] );

    $scanner = new Media_Cleaner_Scanner( null, $low ? 200 : 500 );
    $rows = $scanner->scan_all( [
      'low_resource_mode' => $low,
    ] );

    // Save and stamp.
    update_option( 'mcleaner_results', $rows, false );
    $settings = get_option( 'mcleaner_settings', [] );
    $settings['last_scanned'] = current_time( 'mysql' );
    $settings['low_resource_mode'] = $low;
    update_option( 'mcleaner_settings', $settings, false );

    wp_send_json_success( [
      'count' => count( $rows ),
      'ts' => $settings['last_scanned'],
    ] );
  }

  public function ajax_clear() {
    check_ajax_referer( 'mcleaner', 'nonce' );
    delete_option( 'mcleaner_results' );
    delete_option( 'mcleaner_progress' );
    wp_send_json_success( [ 'ok' => true ] );
  }

  public function ajax_delete() {
    check_ajax_referer( 'mcleaner', 'nonce' );
    $ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) $_POST['ids'] ) : [];
    $dry = ! empty( $_POST['dry'] );

    $results = get_option( 'mcleaner_results', [] );
    $settings = get_option( 'mcleaner_settings', [] );
    $ignore = isset( $settings['ignore_ids'] ) ? array_map( 'intval', (array) $settings['ignore_ids'] ) : [];

    $deleted = [];
    foreach ( $ids as $id ) {
      if ( in_array( $id, $ignore, true ) ) continue;
      $row = $results[ $id ] ?? null;
      if ( ! $row ) continue;
      if ( $row['usage_count'] > 0 ) continue; // safety
      if ( $dry ) {
        $deleted[] = $id;
      } else {
        wp_delete_attachment( $id, true );
        $deleted[] = $id;
      }
    }
    wp_send_json_success( [ 'deleted' => $deleted, 'dry' => $dry ] );
  }
}

new Media_Cleaner_Admin();
