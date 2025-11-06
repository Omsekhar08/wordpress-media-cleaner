<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class Media_Cleaner_Scanner {
  protected $wpdb;
  protected $usage_by_id = [];
  protected $usage_locations = []; 
  protected $batch_size;

  public function __construct( $wpdb_in = null, $batch_size = 500 ) {
    global $wpdb;
    $this->wpdb = $wpdb_in ?: $wpdb;
    $this->batch_size = max( 50, intval( $batch_size ) );
  }

  public function scan_all( $args = [] ) {
    $defaults = [
      'low_resource_mode' => false,
      'phases' => [ 'posts', 'featured', 'meta', 'theme', 'widgets', 'woocommerce', 'shortcodes' ],
    ];
    $args = wp_parse_args( $args, $defaults );

    $this->reset_maps();
    $this->index_all_attachments();

    if ( in_array( 'posts', $args['phases'], true ) ) $this->scan_posts_content();
    if ( in_array( 'featured', $args['phases'], true ) ) $this->scan_featured_images();
    if ( in_array( 'meta', $args['phases'], true ) ) $this->scan_post_meta();
    if ( in_array( 'theme', $args['phases'], true ) ) $this->scan_theme_files();
    if ( in_array( 'widgets', $args['phases'], true ) ) $this->scan_widgets();
    if ( in_array( 'woocommerce', $args['phases'], true ) ) $this->scan_woocommerce();
    if ( in_array( 'shortcodes', $args['phases'], true ) ) $this->scan_shortcodes_in_posts();
    if ( in_array( 'background images', $args['phases'], true ) ) $this->scan_background_images();

    return $this->build_results();
  }

  protected function reset_maps() {
    $this->usage_by_id = [];
    $this->usage_locations = [];
  }

  protected function index_all_attachments() {
    $att_ids = $this->wpdb->get_col(
      "SELECT ID FROM {$this->wpdb->posts} WHERE post_type='attachment' AND post_status='inherit'"
    );
    foreach ( $att_ids as $att_id ) {
      $this->usage_by_id[ (int)$att_id ] = 0;
      $this->usage_locations[ (int)$att_id ] = [];
    }
  }

  protected function add_usage( $att_id, $location ) {
    $att_id = intval( $att_id );
    if ( $att_id <= 0 ) return;
    if ( ! isset( $this->usage_by_id[ $att_id ] ) ) {
      $this->usage_by_id[ $att_id ] = 0;
      $this->usage_locations[ $att_id ] = [];
    }
    $this->usage_by_id[ $att_id ]++;
    $this->usage_locations[ $att_id ][] = $location;
  }

  public function scan_posts_content() {
    $like = $this->wpdb->esc_like( '/uploads/' );
    $ids = $this->wpdb->get_col( $this->wpdb->prepare(
      "SELECT ID FROM {$this->wpdb->posts} WHERE post_status='publish' AND post_content LIKE %s",
      '%' . $like . '%'
    ) );
    $pattern = '#https?://[^"\')\s]+/uploads/[^"\')\s]+#i';
    foreach ( array_chunk( $ids, $this->batch_size ) as $chunk ) {
      $in = implode( ',', array_map( 'intval', $chunk ) );
      if ( empty( $in ) ) continue;
      $rows = $this->wpdb->get_results( "SELECT ID, post_title, post_content FROM {$this->wpdb->posts} WHERE ID IN ($in)", ARRAY_A );
      foreach ( $rows as $row ) {
        if ( preg_match_all( $pattern, $row['post_content'], $m ) ) {
          foreach ( array_unique( $m[0] ) as $url ) {
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) {
              $this->add_usage( $att_id, "Post: {$row['post_title']} (ID {$row['ID']})" );
            }
          }
        }
      }
    }
  }

  public function scan_featured_images() {
    $rows = $this->wpdb->get_results(
      "SELECT post_id, meta_value FROM {$this->wpdb->postmeta} WHERE meta_key = '_thumbnail_id'",
      ARRAY_A
    );
    foreach ( $rows as $r ) {
      $att_id = intval( $r['meta_value'] );
      if ( $att_id ) {
        $this->add_usage( $att_id, "Featured Image: Post ID {$r['post_id']}" );
      }
    }
  }

  public function scan_post_meta() {
    // Candidate rows: values containing uploads or image IDs in common keys.
    $like = $this->wpdb->esc_like( '/uploads/' );
    $rows = $this->wpdb->get_results( $this->wpdb->prepare(
      "SELECT post_id, meta_key, meta_value FROM {$this->wpdb->postmeta}
       WHERE meta_value LIKE %s OR meta_key IN ('_thumbnail_id','_product_image_gallery')",
      '%' . $like . '%'
    ), ARRAY_A );

    foreach ( $rows as $row ) {
      $key = $row['meta_key'];
      $val = $row['meta_value'];

      // Try IDs
      if ( in_array( $key, ['_thumbnail_id'], true ) ) {
        $att_id = intval( $val );
        if ( $att_id ) $this->add_usage( $att_id, "Meta: {$key} on Post {$row['post_id']}" );
      }

      if ( $key === '_product_image_gallery' ) {
        $ids = array_filter( array_map( 'intval', explode( ',', (string)$val ) ) );
        foreach ( $ids as $id ) $this->add_usage( $id, "Meta Gallery on Product {$row['post_id']}" );
      }

      // URLs
      if ( is_string( $val ) && strpos( $val, '/uploads/' ) !== false ) {
        $pattern = '#https?://[^"\')\s]+/uploads/[^"\')\s]+#i';
        if ( preg_match_all( $pattern, $val, $m ) ) {
          foreach ( array_unique( $m[0] ) as $url ) {
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) {
              $this->add_usage( $att_id, "Meta {$key}: Post {$row['post_id']}" );
            }
          }
        }
      }

      // Serialized/JSON
      $maybe = maybe_unserialize( $val );
      if ( $maybe && $maybe !== $val ) {
        $this->scan_deep_structure_for_media( $maybe, "Meta {$key}: Post {$row['post_id']}" );
      } else {
        $json = json_decode( $val, true );
        if ( is_array( $json ) ) {
          $this->scan_deep_structure_for_media( $json, "Meta {$key}: Post {$row['post_id']}" );
        }
      }
    }
  }

  protected function scan_deep_structure_for_media( $data, $location ) {
    if ( is_array( $data ) || is_object( $data ) ) {
      foreach ( (array)$data as $k => $v ) {
        if ( is_scalar( $v ) ) {
          $this->maybe_capture_scalar_media( $v, $location );
        } else {
          $this->scan_deep_structure_for_media( $v, $location );
        }
      }
    } elseif ( is_scalar( $data ) ) {
      $this->maybe_capture_scalar_media( $data, $location );
    }
  }

  protected function maybe_capture_scalar_media( $val, $location ) {
    if ( is_numeric( $val ) ) {
      $att_id = intval( $val );
      if ( get_post_type( $att_id ) === 'attachment' ) {
        $this->add_usage( $att_id, $location );
      }
    } elseif ( is_string( $val ) && strpos( $val, '/uploads/' ) !== false ) {
      // Match absolute, protocol-relative and root-relative paths that include /uploads/
      $pattern = '#(?:https?://|//|/)[^"\')\s]*/uploads/[^"\')\s]+#i';
      if ( preg_match_all( $pattern, $val, $m ) ) {
        foreach ( array_unique( $m[0] ) as $raw ) {
          $url = $this->normalize_url_for_attachment( $raw );
          $att_id = attachment_url_to_postid( $url );
          if ( $att_id ) $this->add_usage( $att_id, $location );
        }
      }
      // Also catch CSS url(...) usages like url('/wp-content/uploads/...') or url(/uploads/...)
      if ( preg_match_all( '/url\(([^)]+)\)/i', $val, $um ) ) {
        foreach ( array_unique( $um[1] ) as $inside ) {
          $inside = trim( $inside, "'\" \t\n\r" );
          if ( strpos( $inside, '/uploads/' ) === false ) continue;
          $url = $this->normalize_url_for_attachment( $inside );
          $att_id = attachment_url_to_postid( $url );
          if ( $att_id ) $this->add_usage( $att_id, $location );
        }
      }
    }
  }

  /**
   * Normalize a possibly relative or protocol-relative URL to an absolute URL
   * so attachment_url_to_postid() can resolve it.
   */
  protected function normalize_url_for_attachment( $raw ) {
    $raw = trim( (string) $raw );
    // Remove surrounding quotes if any
    $raw = trim( $raw, "'\"" );
    // Protocol-relative
    if ( strpos( $raw, '//' ) === 0 ) {
      $scheme = is_ssl() ? 'https:' : 'http:';
      return $scheme . $raw;
    }
    // Root-relative
    if ( strpos( $raw, '/' ) === 0 ) {
      return untrailingslashit( site_url() ) . $raw;
    }
    // Already absolute
    if ( preg_match( '#^https?://#i', $raw ) ) {
      return $raw;
    }
    // Fallback: try to prefix site_url
    return untrailingslashit( site_url() ) . '/' . ltrim( $raw, '/' );
  }

  /**
   * Scan for background images referenced via CSS url(...) or root-relative paths
   * across posts content, postmeta, theme files and widgets.
   */
  public function scan_background_images() {
    $pattern_any_upload = '#/uploads/#';

    // Posts: look for url(...) or any uploads reference in post_content
    $ids = $this->wpdb->get_col( $this->wpdb->prepare(
      "SELECT ID FROM {$this->wpdb->posts} WHERE post_status='publish' AND post_content LIKE %s",
      '%' . $this->wpdb->esc_like( '/uploads/' ) . '%'
    ) );
    foreach ( array_chunk( $ids, $this->batch_size ) as $chunk ) {
      $in = implode( ',', array_map( 'intval', $chunk ) );
      if ( empty( $in ) ) continue;
      $rows = $this->wpdb->get_results( "SELECT ID, post_title, post_content FROM {$this->wpdb->posts} WHERE ID IN ($in)", ARRAY_A );
      foreach ( $rows as $row ) {
        // Look for url(...) usages
        if ( preg_match_all( '/url\(([^)]+)\)/i', $row['post_content'], $m ) ) {
          foreach ( array_unique( $m[1] ) as $inside ) {
            $inside = trim( $inside, "'\" \t\n\r" );
            if ( strpos( $inside, '/uploads/' ) === false ) continue;
            $url = $this->normalize_url_for_attachment( $inside );
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) $this->add_usage( $att_id, "Post Background: {$row['post_title']} (ID {$row['ID']})" );
          }
        }
        // Also direct references (absolute or root-relative)
        $pattern = '#(?:https?://|//|/)[^"\')\s]*/uploads/[^"\')\s]+#i';
        if ( preg_match_all( $pattern, $row['post_content'], $m2 ) ) {
          foreach ( array_unique( $m2[0] ) as $raw ) {
            $url = $this->normalize_url_for_attachment( $raw );
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) $this->add_usage( $att_id, "Post Background: {$row['post_title']} (ID {$row['ID']})" );
          }
        }
      }
    }

    // Postmeta
    $rows = $this->wpdb->get_results( $this->wpdb->prepare(
      "SELECT post_id, meta_key, meta_value FROM {$this->wpdb->postmeta} WHERE meta_value LIKE %s",
      '%' . $this->wpdb->esc_like( '/uploads/' ) . '%'
    ), ARRAY_A );
    foreach ( $rows as $row ) {
      $val = $row['meta_value'];
      if ( is_string( $val ) ) {
        if ( preg_match_all( '/url\(([^)]+)\)/i', $val, $m ) ) {
          foreach ( array_unique( $m[1] ) as $inside ) {
            $inside = trim( $inside, "'\" \t\n\r" );
            if ( strpos( $inside, '/uploads/' ) === false ) continue;
            $url = $this->normalize_url_for_attachment( $inside );
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) $this->add_usage( $att_id, "Meta Background: {$row['meta_key']} on Post {$row['post_id']}" );
          }
        }
      }
      // Deep scan serialized/json
      $maybe = maybe_unserialize( $val );
      if ( $maybe && $maybe !== $val ) {
        $this->scan_deep_structure_for_media( $maybe, "Meta Background: {$row['meta_key']}: Post {$row['post_id']}" );
      }
    }

    // Theme files and CSS (search url(...) and uploads paths)
    $dirs = array_unique( array_filter( [ get_stylesheet_directory(), get_template_directory() ] ) );
    foreach ( $dirs as $dir ) {
      $files = glob( $dir . '/**/*.{php,js,css,html}', GLOB_BRACE );
      if ( ! $files ) continue;
      foreach ( $files as $file ) {
        $lines = @file( $file );
        if ( ! $lines ) continue;
        foreach ( $lines as $i => $line ) {
          if ( strpos( $line, '/uploads/' ) === false ) continue;
          if ( preg_match_all( '/url\(([^)]+)\)/i', $line, $m ) ) {
            foreach ( array_unique( $m[1] ) as $inside ) {
              $inside = trim( $inside, "'\" \t\n\r" );
              if ( strpos( $inside, '/uploads/' ) === false ) continue;
              $url = $this->normalize_url_for_attachment( $inside );
              $att_id = attachment_url_to_postid( $url );
              if ( $att_id ) $this->add_usage( $att_id, "Theme Background: " . basename( $file ) . ":" . ( $i + 1 ) );
            }
          }
          $pattern = '#(?:https?://|//|/)[^"\')\s]*/uploads/[^"\')\s]+#i';
          if ( preg_match_all( $pattern, $line, $m2 ) ) {
            foreach ( array_unique( $m2[0] ) as $raw ) {
              $url = $this->normalize_url_for_attachment( $raw );
              $att_id = attachment_url_to_postid( $url );
              if ( $att_id ) $this->add_usage( $att_id, "Theme Background: " . basename( $file ) . ":" . ( $i + 1 ) );
            }
          }
        }
      }
    }

    // Widgets (text/custom html)
    $all = get_option( 'widget_text', [] );
    $all2 = get_option( 'widget_custom_html', [] );
    foreach ( [ $all, $all2 ] as $widgets ) {
      if ( ! is_array( $widgets ) ) continue;
      foreach ( $widgets as $instance ) {
        if ( ! is_array( $instance ) ) continue;
        $content = '';
        if ( isset( $instance['text'] ) ) $content .= (string)$instance['text'];
        if ( isset( $instance['content'] ) ) $content .= (string)$instance['content'];
        if ( ! $content ) continue;
        if ( preg_match_all( '/url\(([^)]+)\)/i', $content, $m ) ) {
          foreach ( array_unique( $m[1] ) as $inside ) {
            $inside = trim( $inside, "'\" \t\n\r" );
            if ( strpos( $inside, '/uploads/' ) === false ) continue;
            $url = $this->normalize_url_for_attachment( $inside );
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) $this->add_usage( $att_id, "Widget Background" );
          }
        }
      }
    }
  }

  public function scan_theme_files() {
    $dirs = array_unique( array_filter( [
      get_stylesheet_directory(),
      get_template_directory(),
    ] ) );
    $pattern = '#https?://[^"\')\s]+/uploads/[^"\')\s]+#i';

    foreach ( $dirs as $dir ) {
      $files = glob( $dir . '/**/*.{php,js,css,html}', GLOB_BRACE );
      if ( ! $files ) continue;
      foreach ( $files as $file ) {
        $lines = @file( $file );
        if ( ! $lines ) continue;
        foreach ( $lines as $i => $line ) {
          if ( preg_match_all( $pattern, $line, $m ) ) {
            foreach ( array_unique( $m[0] ) as $url ) {
              $att_id = attachment_url_to_postid( $url );
              if ( $att_id ) {
                $this->add_usage( $att_id, "Theme: " . basename( $file ) . ":" . ( $i + 1 ) );
              }
            }
          }
        }
      }
    }
  }

  public function scan_widgets() {
    $all = get_option( 'widget_text', [] );
    $all2 = get_option( 'widget_custom_html', [] );
    $pattern = '#https?://[^"\')\s]+/uploads/[^"\')\s]+#i';

    foreach ( [ $all, $all2 ] as $widgets ) {
      if ( ! is_array( $widgets ) ) continue;
      foreach ( $widgets as $instance ) {
        if ( ! is_array( $instance ) ) continue;
        $content = '';
        if ( isset( $instance['text'] ) ) $content .= (string)$instance['text'];
        if ( isset( $instance['content'] ) ) $content .= (string)$instance['content'];
        if ( $content && preg_match_all( $pattern, $content, $m ) ) {
          foreach ( array_unique( $m[0] ) as $url ) {
            $att_id = attachment_url_to_postid( $url );
            if ( $att_id ) $this->add_usage( $att_id, "Widget Content" );
          }
        }
      }
    }
  }

  public function scan_woocommerce() {
    if ( ! class_exists( 'WooCommerce' ) ) return;
    // Product featured handled in scan_featured_images.
    // Product gallery:
    $rows = $this->wpdb->get_results(
      "SELECT post_id, meta_value FROM {$this->wpdb->postmeta} WHERE meta_key = '_product_image_gallery'",
      ARRAY_A
    );
    foreach ( $rows as $r ) {
      $ids = array_filter( array_map( 'intval', explode( ',', (string)$r['meta_value'] ) ) );
      foreach ( $ids as $att_id ) {
        $this->add_usage( $att_id, "WC Gallery: Product {$r['post_id']}" );
      }
    }
  }

  public function scan_shortcodes_in_posts() {
    // Handles core [gallery ids="..."] and generic ids attributes.
    $ids = $this->wpdb->get_col(
      "SELECT ID FROM {$this->wpdb->posts} WHERE post_status='publish' AND post_content LIKE '%]%'"
    );
    foreach ( array_chunk( $ids, $this->batch_size ) as $chunk ) {
      $in = implode( ',', array_map( 'intval', $chunk ) );
      $rows = $this->wpdb->get_results( "SELECT ID, post_title, post_content FROM {$this->wpdb->posts} WHERE ID IN ($in)", ARRAY_A );
      foreach ( $rows as $row ) {
        // Gallery ids
        if ( preg_match_all( '/\[gallery[^\]]*ids="([^"]+)"[^\]]*\]/i', $row['post_content'], $m ) ) {
          foreach ( $m[1] as $list ) {
            $ids = array_filter( array_map( 'intval', explode( ',', $list ) ) );
            foreach ( $ids as $att_id ) {
              $this->add_usage( $att_id, "Shortcode [gallery]: Post {$row['ID']}" );
            }
          }
        }
        // Generic ids="1,2" on any shortcode
        if ( preg_match_all( '/\[[a-z0-9_\-]+[^\]]*ids="([^"]+)"[^\]]*\]/i', $row['post_content'], $m2 ) ) {
          foreach ( $m2[1] as $list ) {
            $ids = array_filter( array_map( 'intval', explode( ',', $list ) ) );
            foreach ( $ids as $att_id ) {
              $this->add_usage( $att_id, "Shortcode ids: Post {$row['ID']}" );
            }
          }
        }
      }
    }
  }

  protected function build_results() {
    // Assemble per-attachment rows
    $rows = [];
    $attachments = get_posts([
      'post_type' => 'attachment',
      'numberposts' => -1,
      'post_status' => 'inherit',
      'fields' => 'ids',
    ]);
    foreach ( $attachments as $att_id ) {
      $file = get_attached_file( $att_id );
      $mime = get_post_mime_type( $att_id );
      $date = get_post_field( 'post_date', $att_id );
      $size = file_exists( $file ) ? filesize( $file ) : 0;
      $count = isset( $this->usage_by_id[ $att_id ] ) ? $this->usage_by_id[ $att_id ] : 0;
      $rows[ $att_id ] = [
        'ID' => $att_id,
        'file' => wp_basename( (string)$file ),
        'type' => (string)$mime,
        'date' => (string)$date,
        'size' => (int)$size,
        'usage_count' => (int)$count,
        'locations' => $this->usage_locations[ $att_id ] ?? [],
      ];
    }
    return $rows;
  }
}
