<?php
/**
 * Plugin Name:       Pieces Auto Maroc – Catalogue MCP
 * Plugin URI:        https://github.com/
 * Description:       Public, read-only MCP server (Model Context Protocol, Streamable HTTP) that lets AI assistants search a WooCommerce car-parts catalogue by part, car brand, model, year or OEM reference.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            HELPIECES SARL – pieces-auto-maroc.com
 * Author URI:        https://pieces-auto-maroc.com/
 * License:           MIT
 * Text Domain:       pam-catalog-mcp
 *
 * Endpoint: https://your-site.com/mcp
 * Discovery: https://your-site.com/.well-known/mcp.json
 *
 * Expected catalogue structure (WooCommerce product categories):
 *   Brand (e.g. Dacia) > Model (e.g. Logan) > Year range (e.g. 2008 - 2012)
 * Brand terms default to the top-level product categories; override with the
 * `pammcp_brand_term_ids` filter.
 */

defined( 'ABSPATH' ) || exit;

define( 'PAMMCP_VERSION', '1.0.0' );

/* ---------------------------------------------------------------------------
 * Settings (all overridable with filters)
 * ------------------------------------------------------------------------- */

/** Term IDs of the car brand categories. Default: top-level product categories. */
function pammcp_brand_ids() {
	static $ids = null;
	if ( null === $ids ) {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'parent' => 0, 'hide_empty' => false, 'fields' => 'ids' ) );
		$ids   = array_map( 'intval', (array) apply_filters( 'pammcp_brand_term_ids', is_wp_error( $terms ) ? array() : $terms ) );
	}
	return $ids;
}

/** Shop facts returned by the shop_info tool. */
function pammcp_shop_info() {
	return apply_filters(
		'pammcp_shop_info',
		array(
			'name'     => get_bloginfo( 'name' ),
			'website'  => home_url( '/' ),
			'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'ordering' => pammcp_ordering_note(),
		)
	);
}

/** One line about how to order (or why ordering is paused). */
function pammcp_ordering_note() {
	return (string) apply_filters( 'pammcp_ordering_note', 'Order on the product page.' );
}

/** Requests allowed per IP per minute. */
function pammcp_rate_limit() {
	return (int) apply_filters( 'pammcp_rate_limit', 60 );
}

/* ---------------------------------------------------------------------------
 * Catalogue helpers
 * ------------------------------------------------------------------------- */

function pammcp_is_vehicle_term( $term_id ) {
	$brands = pammcp_brand_ids();
	if ( in_array( (int) $term_id, $brands, true ) ) {
		return true;
	}
	foreach ( get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) as $a ) {
		if ( in_array( (int) $a, $brands, true ) ) {
			return true;
		}
	}
	return false;
}

/** Deepest brand/model/years category of a product. */
function pammcp_vehicle_term( $product ) {
	$best  = 0;
	$depth = -1;
	foreach ( $product->get_category_ids() as $tid ) {
		if ( ! pammcp_is_vehicle_term( $tid ) ) {
			continue;
		}
		$d = count( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) );
		if ( $d > $depth ) {
			$depth = $d;
			$best  = (int) $tid;
		}
	}
	return $best;
}

function pammcp_clean_name( $name ) {
	$name = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
	$name = trim( preg_replace( '/^(pi[eè]ces?\s+auto\s+)/iu', '', $name ) );
	return preg_replace( '/\s*-\s*/', '-', $name );
}

/** "Dacia Logan 2008-2012" from a vehicle category. */
function pammcp_vehicle_label( $term_id ) {
	$brands = pammcp_brand_ids();
	$chain  = array_reverse( array_map( 'intval', get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) ) );
	$chain[] = (int) $term_id;
	$names  = array();
	$on     = false;
	foreach ( $chain as $id ) {
		if ( in_array( $id, $brands, true ) ) {
			$on = true;
		}
		if ( ! $on ) {
			continue;
		}
		$t = get_term( $id, 'product_cat' );
		if ( $t && ! is_wp_error( $t ) ) {
			$names[] = pammcp_clean_name( $t->name );
		}
	}
	if ( count( $names ) > 1 && 0 === stripos( $names[1], $names[0] ) ) {
		array_shift( $names );
	}
	return trim( preg_replace( '/\s+/', ' ', implode( ' ', $names ) ) );
}

/** OEM reference written in the product title ("OEM: 620226857R", "=> 8200744760"). */
function pammcp_reference( $title ) {
	if ( preg_match( '/OEM\s*:?\s*([A-Z0-9][A-Z0-9\-]{5,})/i', $title, $m ) ) {
		return strtoupper( $m[1] );
	}
	if ( preg_match( '/=>\s*([A-Z0-9]{6,})/i', $title, $m ) ) {
		return strtoupper( $m[1] );
	}
	if ( preg_match( '/\b([0-9]{6,}[A-Z0-9]*|[0-9]+[A-Z][A-Z0-9]{4,})\b/', $title, $m ) && strlen( $m[1] ) >= 7 ) {
		return $m[1];
	}
	return '';
}

function pammcp_part( $p, $full = false ) {
	$title = html_entity_decode( $p->get_name(), ENT_QUOTES, 'UTF-8' );
	$term  = pammcp_vehicle_term( $p );
	$img   = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_single' ) : '';
	$price = (float) $p->get_price();
	$out   = array(
		'id'            => $p->get_id(),
		'name'          => $title,
		'price'         => $price > 0 ? $price : null,
		'currency'      => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
		'in_stock'      => $p->is_in_stock(),
		'vehicle'       => $term ? pammcp_vehicle_label( $term ) : null,
		'oem_reference' => pammcp_reference( $title ) ?: null,
		'sku'           => $p->get_sku() ?: null,
		'url'           => get_permalink( $p->get_id() ),
		'image'         => $img ?: null,
	);
	if ( $full ) {
		$desc               = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $p->get_short_description() . ' ' . $p->get_description() ) ) );
		$out['description'] = function_exists( 'mb_substr' ) ? mb_substr( $desc, 0, 900 ) : substr( $desc, 0, 900 );
		if ( $term ) {
			$l = get_term_link( $term, 'product_cat' );
			if ( ! is_wp_error( $l ) ) {
				$out['all_parts_for_vehicle_url'] = $l;
			}
		}
		$out['ordering'] = pammcp_ordering_note();
	}
	return $out;
}

/** True if the product's year range (e.g. "2008 - 2012", "à partir de 2017") includes $year. */
function pammcp_year_ok( $p, $year ) {
	if ( ! $year ) {
		return true;
	}
	$term = pammcp_vehicle_term( $p );
	$t    = $term ? get_term( $term, 'product_cat' ) : null;
	if ( ! $t || is_wp_error( $t ) ) {
		return true;
	}
	$n = strtolower( remove_accents( html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) ) );
	if ( ! preg_match_all( '/(?:19|20)\d{2}/', $n, $m ) ) {
		return true;
	}
	$ys = array_map( 'intval', $m[0] );
	if ( count( $ys ) >= 2 ) {
		return $year >= min( $ys ) && $year <= max( $ys );
	}
	if ( preg_match( '/partir|apres|depuis|since|from|\+/', $n ) ) {
		return $year >= $ys[0];
	}
	if ( preg_match( '/avant|jusqu|until|before/', $n ) ) {
		return $year <= $ys[0];
	}
	return true;
}

/* ---------------------------------------------------------------------------
 * Tools
 * ------------------------------------------------------------------------- */

function pammcp_tools() {
	$ro = array( 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false );
	return array(
		array(
			'name'        => 'search_parts',
			'title'       => 'Search parts',
			'description' => 'Search the car-parts catalogue. Write the part and the car, e.g. "pare-choc avant Dacia Logan" or "phare gauche Clio 4". Optional filters: brand, model, year. Returns products with price, stock, compatible vehicle, OEM reference and product URL.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'query'         => array( 'type' => 'string', 'description' => 'Part and/or car.' ),
					'brand'         => array( 'type' => 'string', 'description' => 'Car brand, e.g. Dacia.' ),
					'model'         => array( 'type' => 'string', 'description' => 'Car model, e.g. Logan.' ),
					'year'          => array( 'type' => 'integer', 'description' => 'Year of the car, e.g. 2014.' ),
					'in_stock_only' => array( 'type' => 'boolean', 'description' => 'Only parts in stock (default true).' ),
					'limit'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Max results (default 10).' ),
				),
				'required'   => array( 'query' ),
			),
			'annotations' => $ro + array( 'title' => 'Search parts' ),
		),
		array(
			'name'        => 'find_by_reference',
			'title'       => 'Find by OEM reference',
			'description' => 'Find parts by manufacturer (OEM) or supplier reference, e.g. "620226857R". Spaces and dashes are ignored.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'reference' => array( 'type' => 'string', 'description' => 'OEM or supplier reference.' ) ),
				'required'   => array( 'reference' ),
			),
			'annotations' => $ro + array( 'title' => 'Find by OEM reference' ),
		),
		array(
			'name'        => 'list_vehicles',
			'title'       => 'Brands, models and years',
			'description' => 'List the car brands covered (no argument), or the models and year ranges of one brand with product counts and catalogue URLs.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'brand' => array( 'type' => 'string', 'description' => 'Optional brand name.' ) ),
			),
			'annotations' => $ro + array( 'title' => 'Brands, models and years' ),
		),
		array(
			'name'        => 'get_part',
			'title'       => 'Part details',
			'description' => 'Details of one part from its product id or product URL: price, stock, compatible vehicle, reference, description and URL.',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'id'  => array( 'type' => 'integer', 'description' => 'Product id from search results.' ),
					'url' => array( 'type' => 'string', 'description' => 'Product URL on this site.' ),
				),
			),
			'annotations' => $ro + array( 'title' => 'Part details' ),
		),
		array(
			'name'        => 'shop_info',
			'title'       => 'Shop information',
			'description' => 'Delivery, payment, store, warranty, contact and ordering status of the shop.',
			'inputSchema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			'annotations' => $ro + array( 'title' => 'Shop information' ),
		),
	);
}

function pammcp_query_ids( $s, $stock ) {
	$args = array(
		'post_type'        => 'product',
		'post_status'      => 'publish',
		's'                => $s,
		'search_columns'   => array( 'post_title' ),
		'posts_per_page'   => 60,
		'fields'           => 'ids',
		'no_found_rows'    => true,
		'suppress_filters' => true,
	);
	if ( $stock ) {
		$args['meta_query'] = array( array( 'key' => '_stock_status', 'value' => 'instock' ) );
	}
	return get_posts( $args );
}

function pammcp_tool_search( $a ) {
	$cut   = function ( $v, $n ) { $v = trim( (string) $v ); return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $n ) : substr( $v, 0, $n ); };
	$q     = $cut( isset( $a['query'] ) ? $a['query'] : '', 120 );
	$brand = $cut( isset( $a['brand'] ) ? $a['brand'] : '', 40 );
	$model = $cut( isset( $a['model'] ) ? $a['model'] : '', 40 );
	$year  = isset( $a['year'] ) ? (int) $a['year'] : 0;
	$limit = max( 1, min( 20, isset( $a['limit'] ) ? (int) $a['limit'] : 10 ) );
	$stock = ! isset( $a['in_stock_only'] ) || (bool) $a['in_stock_only'];

	$s = $q;
	if ( $model && false === stripos( $s, $model ) ) {
		$s .= ' ' . $model;
	}
	if ( $brand && false === stripos( $s, $brand ) ) {
		$s .= ' ' . $brand;
	}
	$s = trim( preg_replace( '/\b(19|20)\d{2}\b/', '', $s ) );
	if ( '' === $s ) {
		throw new Exception( 'query is required' );
	}
	$s = (string) apply_filters( 'pammcp_search_query', $s ); // e.g. plug a typo corrector here.

	$key = 'pammcp_s_' . md5( strtolower( $s ) . '|' . (int) $stock );
	$ids = get_transient( $key );
	if ( ! is_array( $ids ) ) {
		$ids = pammcp_query_ids( $s, $stock );
		if ( ! $ids && $brand ) {
			$ids = pammcp_query_ids( trim( str_ireplace( $brand, '', $s ) ), $stock );
		}
		if ( ! $ids ) {
			$w = array_slice( preg_split( '/\s+/', $s ), 0, 3 );
			if ( count( $w ) > 1 ) {
				$ids = pammcp_query_ids( implode( ' ', $w ), $stock );
			}
		}
		set_transient( $key, $ids, 10 * MINUTE_IN_SECONDS );
	}

	// Rank: words matched, title starting with the part asked, accessories pushed down.
	$norm   = function ( $t ) {
		return ' ' . trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( html_entity_decode( (string) $t, ENT_QUOTES, 'UTF-8' ) ) ) ) ) . ' ';
	};
	$qn     = $norm( $s );
	$qw     = array_values( array_filter( explode( ' ', trim( $qn ) ), function ( $w ) { return strlen( $w ) > 1; } ) );
	$acc    = apply_filters( 'pammcp_accessory_words', array( 'support', 'supports', 'grille', 'renfort', 'fixation', 'glissiere', 'enjoliveur', 'cache', 'agrafe', 'absorbeur', 'moulure', 'baguette', 'bandeau', 'joint', 'capuchon', 'bracket', 'clip' ) );
	$scored = array();
	foreach ( $ids as $i => $id ) {
		$tn = $norm( get_the_title( $id ) );
		$sc = 0;
		foreach ( $qw as $w ) {
			if ( false !== strpos( $tn, ' ' . $w . ' ' ) ) {
				$sc += 3;
			}
		}
		if ( $qw && 0 === strpos( ltrim( $tn ), $qw[0] ) ) {
			$sc += 4;
		}
		foreach ( $acc as $x ) {
			if ( false !== strpos( $tn, ' ' . $x . ' ' ) && false === strpos( $qn, ' ' . $x ) ) {
				$sc -= 5;
				break;
			}
		}
		$scored[ $id ] = $sc * 1000 - $i;
	}
	arsort( $scored );

	$out = array();
	foreach ( array_keys( $scored ) as $id ) {
		$p = wc_get_product( $id );
		if ( ! $p || (float) $p->get_price() <= 0 ) {
			continue;
		}
		if ( $year && ! pammcp_year_ok( $p, $year ) ) {
			continue;
		}
		$out[] = pammcp_part( $p );
		if ( count( $out ) >= $limit ) {
			break;
		}
	}
	return array(
		'query_used' => $s,
		'count'      => count( $out ),
		'results'    => $out,
		'tip'        => $out ? 'Confirm the part with its OEM reference or a photo before buying.' : 'No match. Try fewer words (part + model) or use list_vehicles.',
		'ordering'   => pammcp_ordering_note(),
	);
}

function pammcp_tool_reference( $a ) {
	global $wpdb;
	$r = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( isset( $a['reference'] ) ? $a['reference'] : '' ) ) );
	if ( strlen( $r ) < 4 || strlen( $r ) > 30 ) {
		throw new Exception( 'reference must be 4 to 30 letters or digits' );
	}
	$key = 'pammcp_r_' . $r;
	$ids = get_transient( $key );
	if ( ! is_array( $ids ) ) {
		$like = '%' . $wpdb->esc_like( $r ) . '%';
		// Fast path: reference written as-is in the title or the SKU.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND post_title LIKE %s LIMIT 20", $like ) ) );
		$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s LIMIT 20", $like ) ) ) );
		// Slow path only if nothing found: ignore spaces and dashes in titles.
		if ( ! $ids ) {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND REPLACE( REPLACE( UPPER( post_title ), ' ', '' ), '-', '' ) LIKE %s LIMIT 20", $like ) ) );
		}
		$ids = array_slice( array_values( array_unique( $ids ) ), 0, 20 );
		set_transient( $key, $ids, 30 * MINUTE_IN_SECONDS );
	}
	$out = array();
	foreach ( $ids as $id ) {
		$p = wc_get_product( $id );
		if ( $p && 'publish' === get_post_status( $id ) ) {
			$out[] = pammcp_part( $p );
		}
	}
	return array( 'reference' => $r, 'count' => count( $out ), 'results' => $out, 'ordering' => pammcp_ordering_note() );
}

function pammcp_tool_vehicles( $a ) {
	$want  = strtolower( remove_accents( trim( (string) ( isset( $a['brand'] ) ? $a['brand'] : '' ) ) ) );
	$cache = get_transient( 'pammcp_v_' . md5( $want ) );
	if ( is_array( $cache ) ) {
		return $cache;
	}
	$brands = array();
	foreach ( pammcp_brand_ids() as $bid ) {
		$t = get_term( (int) $bid, 'product_cat' );
		if ( $t && ! is_wp_error( $t ) && $t->count ) {
			$brands[] = $t;
		}
	}
	if ( '' === $want ) {
		$list = array();
		foreach ( $brands as $t ) {
			$list[] = array( 'brand' => pammcp_clean_name( $t->name ), 'products' => (int) $t->count, 'url' => get_term_link( $t ) );
		}
		usort( $list, function ( $x, $y ) { return $y['products'] - $x['products']; } );
		$res = array( 'count' => count( $list ), 'brands' => $list );
	} else {
		$brand = null;
		foreach ( $brands as $t ) {
			if ( strtolower( remove_accents( pammcp_clean_name( $t->name ) ) ) === $want ) {
				$brand = $t;
				break;
			}
		}
		if ( ! $brand ) {
			throw new Exception( 'Unknown brand. Call list_vehicles without a brand to see the list.' );
		}
		$models = array();
		foreach ( (array) get_terms( array( 'taxonomy' => 'product_cat', 'parent' => $brand->term_id, 'hide_empty' => true ) ) as $m ) {
			$years = array();
			foreach ( (array) get_terms( array( 'taxonomy' => 'product_cat', 'parent' => $m->term_id, 'hide_empty' => true ) ) as $y ) {
				$years[] = array( 'years' => pammcp_clean_name( $y->name ), 'products' => (int) $y->count, 'url' => get_term_link( $y ) );
			}
			$models[] = array( 'model' => pammcp_clean_name( $m->name ), 'products' => (int) $m->count, 'url' => get_term_link( $m ), 'year_ranges' => $years );
		}
		$res = array( 'brand' => pammcp_clean_name( $brand->name ), 'url' => get_term_link( $brand ), 'models' => $models );
	}
	set_transient( 'pammcp_v_' . md5( $want ), $res, 6 * HOUR_IN_SECONDS );
	return $res;
}

function pammcp_tool_part( $a ) {
	$id = isset( $a['id'] ) ? (int) $a['id'] : 0;
	if ( ! $id && ! empty( $a['url'] ) ) {
		$id = url_to_postid( esc_url_raw( (string) $a['url'] ) );
	}
	$p = $id ? wc_get_product( $id ) : null;
	if ( ! $p || 'publish' !== get_post_status( $id ) ) {
		throw new Exception( 'Part not found. Use search_parts first.' );
	}
	return pammcp_part( $p, true );
}

function pammcp_tool_shop() {
	return pammcp_shop_info();
}

/* ---------------------------------------------------------------------------
 * MCP transport (Streamable HTTP, JSON responses, stateless)
 * ------------------------------------------------------------------------- */

function pammcp_rate_ok() {
	$ip  = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? $_SERVER['HTTP_CF_CONNECTING_IP'] : ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '' );
	$key = 'pammcp_rl_' . md5( $ip . '|' . floor( time() / 60 ) );
	$n   = (int) get_transient( $key );
	if ( $n >= pammcp_rate_limit() ) {
		return false;
	}
	set_transient( $key, $n + 1, 70 );
	return true;
}

function pammcp_rpc( $m ) {
	if ( ! is_array( $m ) || ! isset( $m['method'] ) ) {
		return array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32600, 'message' => 'Invalid Request' ) );
	}
	if ( ! array_key_exists( 'id', $m ) ) {
		return null; // Notification: no response.
	}
	$id     = $m['id'];
	$params = isset( $m['params'] ) && is_array( $m['params'] ) ? $m['params'] : array();
	$ok     = function ( $r ) use ( $id ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $r );
	};
	switch ( $m['method'] ) {
		case 'initialize':
			$v = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '2025-06-18';
			if ( ! in_array( $v, array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' ), true ) ) {
				$v = '2025-06-18';
			}
			return $ok(
				array(
					'protocolVersion' => $v,
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array( 'name' => sanitize_title( get_bloginfo( 'name' ) ) ?: 'catalog-mcp', 'title' => get_bloginfo( 'name' ), 'version' => PAMMCP_VERSION ),
					'instructions'    => (string) apply_filters( 'pammcp_instructions', 'Car-parts catalogue. Use search_parts with the part and the car, or find_by_reference with an OEM number. ' . pammcp_ordering_note() ),
				)
			);
		case 'ping':
			return $ok( new stdClass() );
		case 'tools/list':
			return $ok( array( 'tools' => pammcp_tools() ) );
		case 'tools/call':
			$name = isset( $params['name'] ) ? (string) $params['name'] : '';
			$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			$map  = array(
				'search_parts'      => 'pammcp_tool_search',
				'find_by_reference' => 'pammcp_tool_reference',
				'list_vehicles'     => 'pammcp_tool_vehicles',
				'get_part'          => 'pammcp_tool_part',
				'shop_info'         => 'pammcp_tool_shop',
			);
			if ( ! isset( $map[ $name ] ) ) {
				return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32602, 'message' => 'Unknown tool: ' . $name ) );
			}
			try {
				$data = call_user_func( $map[ $name ], $args );
				return $ok(
					array(
						'content'           => array( array( 'type' => 'text', 'text' => wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ),
						'structuredContent' => $data,
						'isError'           => false,
					)
				);
			} catch ( Exception $e ) {
				return $ok( array( 'content' => array( array( 'type' => 'text', 'text' => $e->getMessage() ) ), 'isError' => true ) );
			}
		default:
			return array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => -32601, 'message' => 'Method not found' ) );
	}
}

function pammcp_serve() {
	header( 'Access-Control-Allow-Origin: *' );
	header( 'Access-Control-Allow-Methods: POST, GET, OPTIONS' );
	header( 'Access-Control-Allow-Headers: Content-Type, Accept, Mcp-Session-Id, Mcp-Protocol-Version, Authorization' );
	header( 'Access-Control-Expose-Headers: Mcp-Session-Id' );
	header( 'Cache-Control: no-store' );
	header( 'X-Robots-Tag: noindex' );
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'OPTIONS' === $method ) {
		status_header( 204 );
		exit;
	}
	header( 'Content-Type: application/json; charset=utf-8' );
	if ( 'POST' !== $method ) {
		status_header( 405 );
		header( 'Allow: POST, OPTIONS' );
		echo wp_json_encode( array( 'mcp' => 'POST JSON-RPC 2.0 to this URL (Streamable HTTP).', 'tools' => wp_list_pluck( pammcp_tools(), 'name' ) ) );
		exit;
	}
	if ( ! pammcp_rate_ok() ) {
		status_header( 429 );
		echo wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32000, 'message' => 'Too many requests, retry in a minute.' ) ) );
		exit;
	}
	$body = file_get_contents( 'php://input', false, null, 0, 20000 );
	$msg  = json_decode( (string) $body, true );
	if ( null === $msg ) {
		status_header( 400 );
		echo wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => null, 'error' => array( 'code' => -32700, 'message' => 'Parse error' ) ) );
		exit;
	}
	if ( isset( $msg[0] ) ) {
		$res = array_values( array_filter( array_map( 'pammcp_rpc', array_slice( $msg, 0, 10 ) ) ) );
	} else {
		$res = pammcp_rpc( $msg );
	}
	if ( null === $res || array() === $res ) {
		status_header( 202 );
		exit;
	}
	status_header( 200 );
	echo wp_json_encode( $res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	exit;
}

function pammcp_card() {
	return array(
		'name'           => sanitize_title( get_bloginfo( 'name' ) ),
		'title'          => get_bloginfo( 'name' ),
		'version'        => PAMMCP_VERSION,
		'url'            => home_url( '/mcp' ),
		'transport'      => 'streamable-http',
		'authentication' => 'none',
		'tools'          => wp_list_pluck( pammcp_tools(), 'name' ),
	);
}

add_action(
	'wp_loaded',
	function () {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return; // WooCommerce required.
		}
		$path = untrailingslashit( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH ) );
		if ( '/mcp' === $path ) {
			pammcp_serve();
		}
		if ( '/.well-known/mcp.json' === $path || '/.well-known/mcp/server-card.json' === $path ) {
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: public, max-age=3600' );
			echo wp_json_encode( pammcp_card(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
			exit;
		}
	},
	1
);
