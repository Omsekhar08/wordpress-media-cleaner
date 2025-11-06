<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
  require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Media_Cleaner_List_Table extends WP_List_Table {
  protected $rows;

  public function __construct( $rows ) {
    parent::__construct( [
      'singular' => 'media_file',
      'plural'   => 'media_files',
      'ajax'     => true,
    ] );
    $this->rows = is_array( $rows ) ? $rows : [];
  }

  
  public function get_columns() {
    return [
      'cb' => '<input type="checkbox" />',
      'file' => 'File Name',
      'type' => 'File Type',
      'date' => 'Upload Date',
      'size' => 'File Size',
      'usage' => 'Usage Status',
      'locations' => 'Usage Locations',
    ];
  }

  protected function get_sortable_columns() {
    return [
      'file' => [ 'file', false ],
      'type' => [ 'type', false ],
      'date' => [ 'date', false ],
      'size' => [ 'size', false ],
      'usage' => [ 'usage_count', false ],
    ];
  }

  protected function column_cb( $item ) {
    $disabled = $item['usage_count'] > 0 ? 'disabled' : '';
    return '<input type="checkbox" name="mcleaner_ids[]" value="' . esc_attr( $item['ID'] ) . '" ' . $disabled . ' />';
  }

  public function column_default( $item, $column_name ) {
    switch ( $column_name ) {
      case 'file':
        return esc_html( $item['file'] );
      case 'type':
        return esc_html( $item['type'] );
      case 'date':
        return esc_html( mysql2date( 'Y-m-d H:i', $item['date'] ) );
      case 'size':
        return size_format( $item['size'] );
      case 'usage':
        return $item['usage_count'] > 0 ? '<span class="status used">Used</span>' : '<span class="status unused">Unused</span>';
      case 'locations':
        $btn = sprintf(
          '<button class="button mcleaner-locations" data-id="%d">View</button>',
          $item['ID']
        );
        $hidden = '<textarea class="mcleaner-locations-data" style="display:none;">' . esc_textarea( implode( "\n", $item['locations'] ) ) . '</textarea>';
        return $btn . $hidden;
    }
    return '';
  }

  public function prepare_items() {
    $data = array_values( $this->rows );

    // Filters
    $status = isset( $_GET['usage'] ) ? sanitize_text_field( $_GET['usage'] ) : '';
    $type = isset( $_GET['type'] ) ? sanitize_text_field( $_GET['type'] ) : '';
    $date_from = isset( $_GET['from'] ) ? sanitize_text_field( $_GET['from'] ) : '';
    $date_to = isset( $_GET['to'] ) ? sanitize_text_field( $_GET['to'] ) : '';

    $data = array_filter( $data, function( $row ) use ( $status, $type, $date_from, $date_to ) {
      if ( $status === 'used' && $row['usage_count'] <= 0 ) return false;
      if ( $status === 'unused' && $row['usage_count'] > 0 ) return false;
      if ( $type && stripos( $row['type'], $type ) === false ) return false;
      if ( $date_from && $row['date'] < $date_from ) return false;
      if ( $date_to && $row['date'] > $date_to ) return false;
      return true;
    } );

    $orderby = $_GET['orderby'] ?? 'date';
    $order = $_GET['order'] ?? 'desc';
    usort( $data, function( $a, $b ) use ( $orderby, $order ) {
      $va = $a[ $orderby ] ?? '';
      $vb = $b[ $orderby ] ?? '';
      if ( $va == $vb ) return 0;
      $res = ( $va < $vb ) ? -1 : 1;
      return $order === 'asc' ? $res : -$res;
    } );

    $per_page = 20;
    $current_page = $this->get_pagenum();
    $total_items = count( $data );
    $data = array_slice( $data, ( $current_page - 1 ) * $per_page, $per_page );

    $this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
    $this->items = $data;

    $this->set_pagination_args( [
      'total_items' => $total_items,
      'per_page' => $per_page,
    ] );
  }

  protected function extra_tablenav( $which ) {
    if ( $which !== 'top' ) return;
    ?>
    <div class="alignleft actions">
      <select name="usage">
        <option value="">All Status</option>
        <option value="used" <?php selected( $_GET['usage'] ?? '', 'used' ); ?>>Used</option>
        <option value="unused" <?php selected( $_GET['usage'] ?? '', 'unused' ); ?>>Unused</option>
      </select>
      <input type="text" name="type" placeholder="Type e.g. image/" value="<?php echo esc_attr( $_GET['type'] ?? '' ); ?>" />
      <input type="date" name="from" value="<?php echo esc_attr( $_GET['from'] ?? '' ); ?>" />
      <input type="date" name="to" value="<?php echo esc_attr( $_GET['to'] ?? '' ); ?>" />
      <button class="button">Filter</button>
      <button id="mcleaner-delete" class="button button-secondary">Delete Selected</button>
    </div>
    <?php
  }
}
