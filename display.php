<?php
/**
 * ToToSync — shop display (2.6.0)
 *
 * 1. Colour swatches use the photo of that colour from the product itself.
 * 2. Sizes are shown in age / number order.
 * 3. Products with many options still know which combinations are sold out.
 */

defined( 'ABSPATH' ) || exit;

// ── Size names ────────────────────────────────────────────────────────────────

/** One spelling per size: "1 YEARS" = "1 YEAR", "0 MONTHS PLUS" = "0 MONTHS +", "Nb-9 MONTHS" = "Newborn-9 MONTHS". */
function totosync_normalise_size( $size ) {
    $size = preg_replace( '/\s+/', ' ', trim( (string) $size ) );
    $size = preg_replace( '/ PLUS$/i', ' +', $size );
    $size = preg_replace( '/^Nb-/i', 'Newborn-', $size );
    if ( preg_match( '/^(\d+) YEARS?$/i', $size, $m ) ) {
        $size = $m[1] . ( '1' === $m[1] ? ' YEAR' : ' YEARS' );
    }
    return $size;
}

/** Apply the spelling to one product's items; where it would make two codes identical, the POS spelling stays. */
function totosync_normalise_group( array $items ) {
    $count = [];
    foreach ( $items as $i ) {
        $k           = sanitize_title( trim( $i['colour'] ?? '' ) ) . '|' . sanitize_title( totosync_normalise_size( $i['measurement'] ?? '' ) );
        $count[ $k ] = ( $count[ $k ] ?? 0 ) + 1;
    }
    foreach ( $items as $n => $i ) {
        $size = totosync_normalise_size( $i['measurement'] ?? '' );
        $k    = sanitize_title( trim( $i['colour'] ?? '' ) ) . '|' . sanitize_title( $size );
        if ( 1 === $count[ $k ] ) {
            $items[ $n ]['measurement'] = $size;
        }
    }
    return $items;
}

/** Sort key for a size name. */
function totosync_size_rank( $name ) {
    $n = strtoupper( preg_replace( '/\s+/', ' ', trim( $name ) ) );
    $words = [ 'SMALL' => 1, 'S ' => 1, 'MEDIUM' => 2, 'M ' => 2, 'LARGE' => 3, 'L ' => 3, 'XL ' => 4, 'XXL ' => 5 ];
    foreach ( $words as $w => $r ) {
        if ( 0 === strpos( $n . ' ', $w ) ) {
            return [ 2, $r, 0, $n ];
        }
    }
    preg_match_all( '/\d+(?:\.\d+)?/', $n, $m );
    $a = isset( $m[0][0] ) ? (float) $m[0][0] : 0;
    $b = isset( $m[0][1] ) ? (float) $m[0][1] : $a;
    if ( preg_match( '/MONTH|YEAR|^NB|^NEWBORN/', $n ) ) {
        if ( preg_match( '/^(NB|NEWBORN)/', $n ) ) {
            $b = $a;
            $a = 0;
        }
        $f = false !== strpos( $n, 'YEAR' ) ? 12 : 1;
        return [ 1, $a * $f, $b * $f + ( '+' === substr( $n, -1 ) ? 0.5 : 0 ), $n ];
    }
    $unit = preg_match( '/ML$/', $n ) ? 3 : ( preg_match( '/KG$/', $n ) ? 4 : ( preg_match( '/GRAMS?$/', $n ) ? 5 : ( preg_match( '/CM$/', $n ) ? 6 : 7 ) ) );
    return [ $unit, $a, $b, $n ];
}

/** Store the order of sizes; runs after a sync and only when the list of sizes changed. */
function totosync_order_sizes() {
    $terms = get_terms( [ 'taxonomy' => 'pa_measurement', 'hide_empty' => false ] );
    if ( is_wp_error( $terms ) || ! $terms ) {
        return;
    }
    $ids = wp_list_pluck( $terms, 'name', 'term_id' );
    ksort( $ids );
    $hash = md5( '1' . wp_json_encode( $ids ) );
    if ( get_option( 'totosync_size_order' ) === $hash ) {
        return;
    }
    usort( $terms, fn( $x, $y ) => totosync_size_rank( $x->name ) <=> totosync_size_rank( $y->name ) );
    foreach ( $terms as $i => $t ) {
        update_term_meta( $t->term_id, 'order', $i );
    }
    update_option( 'totosync_size_order', $hash, false );
    clean_taxonomy_cache( 'pa_measurement' );
}

/** Drop size / colour choices that no live variation of this product uses any more. */
function totosync_prune_terms( $parent_id ) {
    global $wpdb;
    foreach ( [ 'pa_colour', 'pa_measurement' ] as $tax ) {
        $used = $wpdb->get_col( $wpdb->prepare(
            "SELECT COALESCE(m.meta_value,'') FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status IN ('publish','private')",
            'attribute_' . $tax, $parent_id
        ) );
        if ( ! $used || in_array( '', $used, true ) ) {
            continue; // an "any" variation needs every choice
        }
        $have = wp_get_object_terms( $parent_id, $tax, [ 'fields' => 'id=>slug' ] );
        if ( is_wp_error( $have ) ) {
            continue;
        }
        $drop = array_keys( array_diff( $have, $used ) );
        if ( $drop && count( $drop ) < count( $have ) ) {
            wp_remove_object_terms( $parent_id, array_map( 'intval', $drop ), $tax );
        }
    }
}

// ── Photos ────────────────────────────────────────────────────────────────────

/** Sizes of the same colour share its photo; the product takes the first photo if it has none. */
function totosync_share_photos( $parent_id ) {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT p.ID id, COALESCE(c.meta_value,'') colour, COALESCE(t.meta_value,0) thumb FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = 'attribute_pa_colour'
         LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_thumbnail_id'
         WHERE p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status = 'publish' ORDER BY p.ID", $parent_id
    ) );
    $photo = [];
    foreach ( $rows as $r ) {
        if ( (int) $r->thumb > 0 && ! isset( $photo[ $r->colour ] ) ) {
            $photo[ $r->colour ] = (int) $r->thumb;
        }
    }
    $done = 0;
    foreach ( $rows as $r ) {
        if ( (int) $r->thumb <= 0 && '' !== $r->colour && isset( $photo[ $r->colour ] ) ) {
            set_post_thumbnail( (int) $r->id, $photo[ $r->colour ] );
            $done++;
        }
    }
    if ( $photo && ! has_post_thumbnail( $parent_id ) ) {
        set_post_thumbnail( $parent_id, reset( $photo ) );
        $done++;
    }
    if ( $done ) {
        $GLOBALS['totosync_touched'][ $parent_id ] = true;
    }
    return $done;
}

/** Colour swatch = photo of that colour in this product, when the colour has no picture of its own. */
add_filter( 'woo_variation_swatches_global_product_attribute_image_id', function ( $id, $data ) {
    static $cache = [];
    $product = $data['product'] ?? null;
    if ( $id || empty( $data['item']->slug ) || ! $product instanceof WC_Product || 'pa_colour' !== ( $data['attribute'] ?? '' ) ) {
        return $id;
    }
    $pid = $product->get_id();
    if ( ! isset( $cache[ $pid ] ) ) {
        $cache[ $pid ] = [];
        foreach ( $product->get_children() as $vid ) {
            $c = (string) get_post_meta( $vid, 'attribute_pa_colour', true );
            $t = (int) get_post_meta( $vid, '_thumbnail_id', true );
            if ( '' !== $c && $t && ! isset( $cache[ $pid ][ $c ] ) ) {
                $cache[ $pid ][ $c ] = $t;
            }
        }
    }
    return $cache[ $pid ][ $data['item']->slug ] ?? $id;
}, 10, 2 );

// Let the page know every combination up to 100 options, so sold-out ones are not offered.
add_filter( 'woocommerce_ajax_variation_threshold', fn( $n ) => max( 100, (int) $n ), 999 );

// Text choices (sizes, and colours with no photo) fit their words instead of spilling out of a fixed square.
add_action( 'wp_head', function () {
    if ( ! function_exists( 'is_product' ) || ! is_product() ) {
        return;
    }
    echo '<style id="totosync-swatches">ul.variable-items-wrapper .variable-item.button-variable-item{width:auto!important;height:auto!important;min-width:48px!important;min-height:44px!important;padding:8px 14px!important}'
       . 'ul.variable-items-wrapper .variable-item.button-variable-item .variable-item-contents,ul.variable-items-wrapper .variable-item.button-variable-item .variable-item-span{font-size:14px;line-height:1.25;width:auto;height:auto;white-space:nowrap}'
       . '@media(max-width:480px){ul.variable-items-wrapper .variable-item.button-variable-item{padding:8px 12px!important}ul.variable-items-wrapper .variable-item.button-variable-item .variable-item-span{font-size:13px}}</style>';
}, 99 );
