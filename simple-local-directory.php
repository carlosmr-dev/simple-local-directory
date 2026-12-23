<?php
/**
 * Plugin Name: Simple Local Directory
 * Description: Search a public directory by category and town.
 * Version: 1.0.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Carlos Martínez Romero
 * Author URI: https://carlosmr.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: simple-local-directory
 * Domain Path: /languages
 */

namespace CarlosMR\cmr_listing;

defined( 'ABSPATH' ) || exit;

add_action( 'init', static function () {
    // WordPress 6.8+ discovers Domain Path. Older standalone ZIPs need an es_ES fallback.
    if ( version_compare( get_bloginfo( 'version' ), '6.8', '>=' ) || 'es_ES' !== determine_locale() ) return;
    if ( is_textdomain_loaded( 'simple-local-directory' ) || is_readable( WP_LANG_DIR . '/plugins/simple-local-directory-es_ES.mo' ) ) return;
    load_textdomain( 'simple-local-directory', __DIR__ . '/languages/simple-local-directory-es_ES.mo' );
}, 0 );

const TYPE = 'cmr_listing';
const TOPIC = 'cmr_listing_topic';

function schema() {
    return array(
        'town' => array( __('Town', 'simple-local-directory'), 'text' ),
        'contact' => array( __('Contact', 'simple-local-directory'), 'text' ),
        'url' => array( __('Website', 'simple-local-directory'), 'url' ),
    );
}

function register_content() {
    register_post_type( TYPE, array(
        'labels' => array( 'name' => __('Directory', 'simple-local-directory'), 'singular_name' => __('Listing', 'simple-local-directory'), 'add_new_item' => __('Listing', 'simple-local-directory') ),
        'public' => true, 'show_ui' => true, 'show_in_rest' => true,
        'has_archive' => false, 'rewrite' => false,
        'menu_icon' => 'dashicons-location',
        'supports' => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'page-attributes' ),
    ) );
    register_taxonomy( TOPIC, TYPE, array(
        'label' => __('Categories', 'simple-local-directory'), 'hierarchical' => true, 'show_admin_column' => true,
        'public' => false, 'show_ui' => true, 'show_in_rest' => true, 'rewrite' => false,
    ) );
}
add_action( 'init', __NAMESPACE__ . '\\register_content' );

add_action( 'add_meta_boxes_cmr_listing', static function () {
    add_meta_box( 'cmr-listing', __('Details', 'simple-local-directory'), static function ( $post ) {
        wp_nonce_field( 'cmr_listing', 'cmr_listing_nonce' );
        foreach ( schema() as $key => list( $label, $kind ) ) {
            $value = get_post_meta( $post->ID, '_cmr_listing_' . $key, true );
            echo '<p><label>' . esc_html( $label ) . '<input class="widefat" type="' . esc_attr( $kind ) . '" name="cmr_listing[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"></label></p>';
        }
    }, TYPE );
} );

function clean( $value, $kind ) {
    if ( ! is_string( $value ) ) return '';
    if ( 'datetime-local' === $kind ) {
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
        return $date && $date->format( 'Y-m-d\TH:i' ) === $value ? $value : '';
    }
    return sanitize_text_field( $value );
}

add_action( 'save_post_cmr_listing', static function ( $id ) {
    if ( wp_is_post_autosave( $id ) || wp_is_post_revision( $id ) || ! current_user_can( 'edit_post', $id ) ) return;
    if ( empty( $_POST['cmr_listing_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cmr_listing_nonce'] ) ), 'cmr_listing' ) ) return;
    foreach ( schema() as $key => list( $label, $kind ) ) {
        if ( ! isset( $_POST['cmr_listing'][$key] ) ) continue;
        if ( ! is_string( $_POST['cmr_listing'][$key] ) ) continue;
        $value = 'url' === $kind
            ? esc_url_raw( wp_unslash( $_POST['cmr_listing'][$key] ), array( 'https', 'http' ) )
            : clean( sanitize_text_field( wp_unslash( $_POST['cmr_listing'][$key] ) ), $kind );
        update_post_meta( $id, '_cmr_listing_' . $key, wp_slash( $value ) );
    }
} );

function values( $id ) {
    $data = array();
    foreach ( schema() as $key => $field ) $data[$key] = get_post_meta( $id, '_cmr_listing_' . $key, true );
    return $data;
}

function details( $id ) {
    $m = values( $id );
    $html = '';
    foreach ( schema() as $key => list( $label, $kind ) ) {
        if ( '' === $m[$key] ) continue;
        if ( 'url' === $kind ) {
            $html .= '<p><a class="wp-element-button" href="' . esc_url( $m[$key] ) . '">' . esc_html( $label ) . '</a></p>';
        } else {
            $html .= '<p><strong>' . esc_html( $label ) . '</strong> ' . esc_html( $m[$key] ) . '</p>';
        }
    }
    return $html;
}

add_filter( 'the_content', static function ( $content ) {
    if ( ! is_singular( TYPE ) || ! in_the_loop() || ! is_main_query() || post_password_required() ) return $content;
    return $content . '<div class="cmr-listing">' . details( get_the_ID() ) . '</div>';
} );

// Public, read-only filters must also work in bookmarks and cached pages.
add_filter( 'query_vars', static function ( $vars ) {
    $vars[] = 'cmr_listing_page';
    $vars[] = 'cmr_town';
    $vars[] = 'cmr_category';
    return $vars;
} );

function param( $key ) {
    $value = get_query_var( $key, '' );
    return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
}

add_shortcode( 'cmr_listings', static function ( $atts ) {
    static $busy = false;
    if ( $busy ) return '';
    $busy = true;
    $limit = min( 50, max( 1, absint( $atts['limit'] ?? 12 ) ) );
    $page = max( 1, absint( param( 'cmr_listing_page' ) ) );
    $topic = sanitize_title( $atts['topic'] ?? '' );
    $args = array(
        'post_type' => TYPE, 'post_status' => 'publish', 'has_password' => false,
        'no_found_rows' => true,
        'orderby' => array( 'menu_order' => 'ASC', 'title' => 'ASC', 'ID' => 'ASC' ),
    );
    $html = '<section class="cmr-listing">';

    $town = param( 'cmr_town' );
    $base = get_permalink( get_queried_object_id() );
    $html .= '<form method="get" action="' . esc_url( $base ) . '">';
    wp_parse_str( (string) wp_parse_url( $base, PHP_URL_QUERY ), $params );
    foreach ( $params as $key => $value ) {
        if ( is_scalar( $value ) ) $html .= '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
    }
    if ( ! $topic ) {
        $topic = sanitize_title( param( 'cmr_category' ) );
        $html .= '<label>' . esc_html( __('Category', 'simple-local-directory') ) . ' <select name="cmr_category"><option value="">' . esc_html( __('All', 'simple-local-directory') ) . '</option>';
        foreach ( get_terms( array( 'taxonomy' => TOPIC ) ) as $term ) {
            $html .= '<option value="' . esc_attr( $term->slug ) . '"' . selected( $term->slug, $topic, false ) . '>' . esc_html( $term->name ) . '</option>';
        }
        $html .= '</select></label> ';
    }
    $html .= '<label>' . esc_html( __('Town', 'simple-local-directory') ) . ' <input name="cmr_town" value="' . esc_attr( $town ) . '"></label> <button>' . esc_html( __('Filter', 'simple-local-directory') ) . '</button></form>';
    if ( '' !== $town ) $args['meta_query'] = array( array( 'key' => '_cmr_listing_town', 'value' => $town ) );
    if ( $topic ) $args['tax_query'] = array( array( 'taxonomy' => TOPIC, 'field' => 'slug', 'terms' => $topic ) );

    // One extra result tells us whether to offer Next without counting every match.
    $args['posts_per_page'] = $limit + 1;
    $args['offset'] = ( $page - 1 ) * $limit;
    $list = new \WP_Query( $args );
    $has_more = count( $list->posts ) > $limit;
    $items = array_slice( $list->posts, 0, $limit );

    if ( ! $items ) $html .= '<p>' . esc_html( __('No results.', 'simple-local-directory') ) . '</p>';
    foreach ( $items as $item ) {
        $id = $item->ID;
        $title = esc_html( get_the_title( $id ) );
        $html .= '<article style="margin-block:1.5em;padding-block:1em;border-bottom:1px solid currentColor">' . get_the_post_thumbnail( $id, 'medium' )
            . '<h3><a href="' . esc_url( get_permalink( $id ) ) . '">' . $title . '</a></h3>'
            . wpautop( esc_html( get_the_excerpt( $item ) ) ) . details( $id ) . '</article>';
    }
    if ( $page > 1 ) $html .= '<a href="' . esc_url( add_query_arg( 'cmr_listing_page', $page - 1 ) ) . '">' . esc_html( __('Previous', 'simple-local-directory') ) . '</a> ';
    if ( $has_more ) $html .= '<a href="' . esc_url( add_query_arg( 'cmr_listing_page', $page + 1 ) ) . '">' . esc_html( __('Next', 'simple-local-directory') ) . '</a>';
    $busy = false;
    return $html . '</section>';
} );
