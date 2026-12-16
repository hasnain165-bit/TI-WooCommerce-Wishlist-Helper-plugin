<?php
/**
 * Plugin Name: Wishlist Leads
 * Description: Saves every TI Wishlist "Ask for an Estimate" request, with a submission view and CSV export.
 * Version: 1.1.0
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
    register_post_type( 'wl_lead', array(
        'label'        => 'Wishlist Leads',
        'labels'       => array( 'edit_item' => 'Submission' ),
        'public'       => false,
        'show_ui'      => true,
        'show_in_menu' => true,
        'menu_icon'    => 'dashicons-heart',
        'supports'     => false, // no title or content editor
        'capabilities' => array( 'create_posts' => 'do_not_allow' ),
        'map_meta_cap' => true,
    ) );
} );

// Products currently in a wishlist.
function wll_get_products( $wishlist_id ) {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT product_id, variation_id, quantity FROM {$wpdb->prefix}tinvwl_items WHERE wishlist_id = %d",
        $wishlist_id
    ) );
    $list = array();
    foreach ( (array) $rows as $row ) {
        $id     = $row->variation_id ? $row->variation_id : $row->product_id;
        $list[] = wp_specialchars_decode( get_the_title( $id ), ENT_QUOTES ) . ' x ' . (int) $row->quantity;
    }
    return $list;
}

// Save every estimate request.
add_filter( 'tinvwl_send_ask_for_estimate_args', function ( $args ) {
    $form = wp_unslash( $_POST );
    $data = array(
        'form'     => $form,
        'email'    => $args,
        'products' => wll_get_products( absint( $form['tinvwl_estimate'] ?? 0 ) ),
    );
    $json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR );

    wp_insert_post( array(
        'post_type'    => 'wl_lead',
        'post_status'  => 'private',
        'post_title'   => sanitize_text_field( $form['estimate_full_name'] ?? 'Estimate request' ),
        'post_content' => wp_slash( esc_html( $json ) ),
    ) );

    return $args;
} );

// One place that turns a saved entry into readable fields.
function wll_lead( $post ) {
    $post = get_post( $post );
    $data = json_decode( wp_specialchars_decode( $post->post_content, ENT_QUOTES ), true );
    $form = $data['form'] ?? array();
    $user = $post->post_author ? get_userdata( $post->post_author ) : false;
    $ref  = $form['_wp_http_referer'] ?? '';
    $url  = '';

    if ( $ref && '/' === $ref[0] ) {
        $home = wp_parse_url( home_url() );
        $port = isset( $home['port'] ) ? ':' . $home['port'] : '';
        $url  = $home['scheme'] . '://' . $home['host'] . $port . $ref;
    }

    return array(
        'name'     => sanitize_text_field( $form['estimate_full_name'] ?? '' ),
        'email'    => sanitize_email( $form['estimate_email'] ?? '' ),
        'user_id'  => $user ? $user->ID : 0,
        'username' => $user ? $user->user_login : 'Guest',
        'message'  => sanitize_textarea_field( $form['estimate_note'] ?? '' ),
        'products' => $data['products'] ?? wll_get_products( absint( $form['tinvwl_estimate'] ?? 0 ) ),
        'url'      => $url,
        'date'     => get_the_date( 'Y-m-d H:i', $post ),
    );
}

// Returns safe HTML for one field.
function wll_html( $lead, $key, $full = false ) {
    switch ( $key ) {
        case 'email':
            return $lead['email'] ? '<a href="' . esc_url( 'mailto:' . $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>' : '';
        case 'username':
            return $lead['user_id']
                ? '<a href="' . esc_url( get_edit_user_link( $lead['user_id'] ) ) . '">' . esc_html( $lead['username'] ) . '</a>'
                : 'Guest';
        case 'message':
            return $full ? nl2br( esc_html( $lead['message'] ) ) : esc_html( wp_trim_words( $lead['message'], 15 ) );
        case 'products':
            return implode( '<br>', array_map( 'esc_html', $lead['products'] ) );
        case 'url':
            return $lead['url'] ? '<a href="' . esc_url( $lead['url'] ) . '" target="_blank" rel="noopener">View wishlist</a>' : '';
        default:
            return esc_html( $lead[ $key ] );
    }
}

/* ---------- Table ---------- */

add_filter( 'manage_wl_lead_posts_columns', function ( $columns ) {
    return array(
        'cb'          => $columns['cb'],
        'wl_name'     => 'Name',
        'wl_email'    => 'Email',
        'wl_username' => 'Username',
        'wl_message'  => 'Message',
        'wl_products' => 'Products',
        'wl_url'      => 'Wishlist Link',
        'date'        => 'Date',
    );
} );

add_filter( 'list_table_primary_column', function ( $column, $screen ) {
    return 'edit-wl_lead' === $screen ? 'wl_name' : $column;
}, 10, 2 );

add_action( 'manage_wl_lead_posts_custom_column', function ( $column, $post_id ) {
    $lead = wll_lead( $post_id );
    $key  = str_replace( 'wl_', '', $column );
    if ( 'name' === $key ) {
        $name = $lead['name'] ? $lead['name'] : '(no name)';
        echo '<strong><a class="row-title" href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . esc_html( $name ) . '</a></strong>';
        return;
    }
    echo wll_html( $lead, $key );
}, 10, 2 );

add_filter( 'post_row_actions', function ( $actions, $post ) {
    if ( 'wl_lead' === $post->post_type ) {
        unset( $actions['inline hide-if-no-js'] );
        if ( isset( $actions['edit'] ) ) {
            $actions['edit'] = '<a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">View</a>';
        }
    }
    return $actions;
}, 10, 2 );

add_filter( 'bulk_actions-edit-wl_lead', function ( $actions ) {
    unset( $actions['edit'] );
    return $actions;
} );

/* ---------- Submission view ---------- */

add_action( 'add_meta_boxes_wl_lead', function () {
    remove_meta_box( 'submitdiv', 'wl_lead', 'side' );
    remove_meta_box( 'slugdiv', 'wl_lead', 'normal' );

    add_meta_box( 'wll_view', 'Submission Details', function ( $post ) {
        $lead   = wll_lead( $post );
        $fields = array(
            'name'     => 'Name',
            'email'    => 'Email',
            'username' => 'Username',
            'message'  => 'Message',
            'products' => 'Products',
            'url'      => 'Wishlist Link',
            'date'     => 'Submitted',
        );
        echo '<table class="widefat striped" style="border:0"><tbody>';
        foreach ( $fields as $key => $label ) {
            echo '<tr><th style="width:160px;font-weight:600">' . esc_html( $label ) . '</th><td>' . wll_html( $lead, $key, true ) . '</td></tr>';
        }
        echo '</tbody></table><p>';
        echo '<a class="button" href="' . esc_url( admin_url( 'edit.php?post_type=wl_lead' ) ) . '">Back to all leads</a> ';
        if ( current_user_can( 'delete_post', $post->ID ) ) {
            echo '<a class="submitdelete" style="color:#b32d2e;margin-left:12px" href="' . esc_url( get_delete_post_link( $post->ID ) ) . '">Move to Trash</a>';
        }
        echo '</p>';
    }, 'wl_lead', 'normal', 'high' );
} );

/* ---------- Date filter and CSV export ---------- */

function wll_date_query() {
    $range = array();
    foreach ( array( 'after' => 'wll_from', 'before' => 'wll_to' ) as $edge => $param ) {
        $value = isset( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : '';
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
            $range[ $edge ] = $value;
        }
    }
    return $range ? array( $range + array( 'inclusive' => true ) ) : array();
}

add_filter( 'disable_months_dropdown', function ( $disable, $post_type ) {
    return 'wl_lead' === $post_type ? true : $disable;
}, 10, 2 );

add_action( 'restrict_manage_posts', function ( $post_type ) {
    if ( 'wl_lead' !== $post_type ) {
        return;
    }
    foreach ( array( 'wll_from' => 'From', 'wll_to' => 'To' ) as $param => $label ) {
        $value = isset( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : '';
        echo '<label style="float:left;margin-right:6px">' . esc_html( $label ) . ' <input type="date" name="' . esc_attr( $param ) . '" value="' . esc_attr( $value ) . '"></label>';
    }
    if ( current_user_can( 'edit_others_posts' ) ) {
        wp_nonce_field( 'wll_export', 'wll_nonce', false );
        echo '<button type="submit" name="wll_export" value="1" class="button button-primary" style="float:left;margin-right:6px">Export CSV</button>';
    }
} );

add_action( 'pre_get_posts', function ( $query ) {
    if ( is_admin() && $query->is_main_query() && 'wl_lead' === $query->get( 'post_type' ) && wll_date_query() ) {
        $query->set( 'date_query', wll_date_query() );
    }
} );

// Stop spreadsheet apps running guest input as a formula.
function wll_csv_safe( $value ) {
    return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
}

add_action( 'load-edit.php', function () {
    if ( empty( $_GET['wll_export'] ) || ( $_GET['post_type'] ?? '' ) !== 'wl_lead' ) {
        return;
    }
    check_admin_referer( 'wll_export', 'wll_nonce' );
    if ( ! current_user_can( 'edit_others_posts' ) ) {
        wp_die( 'You are not allowed to export leads.' );
    }

    $posts = get_posts( array(
        'post_type'   => 'wl_lead',
        'post_status' => array( 'private', 'publish' ),
        'numberposts' => -1,
        'date_query'  => wll_date_query(),
    ) );

    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename=wishlist-leads-' . current_time( 'Y-m-d' ) . '.csv' );

    $out = fopen( 'php://output', 'w' );
    fwrite( $out, "\xEF\xBB\xBF" ); // so Excel reads UTF-8
    fputcsv( $out, array( 'Name', 'Email', 'Username', 'Message', 'Products', 'Wishlist Link', 'Date' ), ',', '"', '' );
    foreach ( $posts as $post ) {
        $lead = wll_lead( $post );
        fputcsv( $out, array_map( 'wll_csv_safe', array(
            $lead['name'], $lead['email'], $lead['username'], $lead['message'],
            implode( '; ', $lead['products'] ), $lead['url'], $lead['date'],
        ) ), ',', '"', '' );
    }
    fclose( $out );
    exit;
} );
