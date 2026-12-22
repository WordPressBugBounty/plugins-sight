<?php
/**
 * Portfolio Load More Posts via AJAX.
 *
 * @package sight
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! function_exists( 'sight_doing_ajax_load_more' ) ) {
	/**
	 * Whether the current request is the legacy admin-ajax "load more" action.
	 *
	 * The flag is set once the nonce has been verified in the admin-ajax handler,
	 * and read while rendering entries so the request-only CSS class can be added
	 * without inspecting request superglobals again downstream.
	 *
	 * @param bool|null $set Pass true to flag the context; null to read it.
	 * @return bool
	 */
	function sight_doing_ajax_load_more( $set = null ) {
		static $doing = false;

		if ( true === $set ) {
			$doing = true;
		}

		return $doing;
	}
}

if ( ! function_exists( 'sight_portfolio_load_more_clean_query_vars' ) ) {
	/**
	 * Rebuild the query vars of a load more request.
	 *
	 * A portfolio area prints its query, and the load more request sends it back,
	 * so pages served from a page cache keep working. The request comes from the
	 * browser, though: only the query vars a portfolio area sets are kept, each
	 * cast to its type or checked against the values it can take. Everything else,
	 * such as date or meta queries and post statuses, is dropped.
	 *
	 * @param array $vars The query vars sent with the request.
	 * @return array|false The query vars, or false if they ask for a post type that
	 *                     a portfolio can't show.
	 */
	function sight_portfolio_load_more_clean_query_vars( $vars ) {
		$vars  = is_array( $vars ) ? $vars : array();
		$clean = array();

		// Post type: one the site shows to visitors.
		if ( isset( $vars['post_type'] ) ) {
			if ( ! sight_is_portfolio_post_type( $vars['post_type'] ) ) {
				return false;
			}
			$clean['post_type'] = $vars['post_type'];
		}

		if ( isset( $vars['ignore_sticky_posts'] ) && is_scalar( $vars['ignore_sticky_posts'] ) ) {
			$clean['ignore_sticky_posts'] = (bool) $vars['ignore_sticky_posts'];
		}

		if ( isset( $vars['offset'] ) && is_scalar( $vars['offset'] ) ) {
			$clean['offset'] = absint( $vars['offset'] );
		}

		if ( isset( $vars['author'] ) && is_scalar( $vars['author'] ) && absint( $vars['author'] ) ) {
			$clean['author'] = absint( $vars['author'] );
		}

		// Order: the values the block and the widget offer, and the post views plugins.
		$orderby = array( 'date', 'modified', 'title', 'rand', 'views', 'comment_count', 'ID', 'post_views', 'pk_post_views', 'menu_order', 'name', 'none' );

		if ( isset( $vars['orderby'] ) && is_string( $vars['orderby'] ) && in_array( $vars['orderby'], $orderby, true ) ) {
			$clean['orderby'] = $vars['orderby'];
		}

		if ( isset( $vars['order'] ) && is_string( $vars['order'] ) && in_array( strtoupper( $vars['order'] ), array( 'ASC', 'DESC' ), true ) ) {
			$clean['order'] = strtoupper( $vars['order'] );
		}

		// The post views plugins: only whether to keep posts without views.
		if ( isset( $vars['views_query']['hide_empty'] ) && is_scalar( $vars['views_query']['hide_empty'] ) ) {
			$clean['views_query'] = array(
				'hide_empty' => (bool) $vars['views_query']['hide_empty'],
			);
		}

		// Categories: plain clauses on the post type's taxonomies.
		if ( isset( $vars['tax_query'] ) && is_array( $vars['tax_query'] ) ) {
			$tax_query = array();

			foreach ( $vars['tax_query'] as $key => $clause ) {
				if ( 'relation' === $key ) {
					if ( is_string( $clause ) && in_array( strtoupper( $clause ), array( 'AND', 'OR' ), true ) ) {
						$tax_query['relation'] = strtoupper( $clause );
					}
					continue;
				}

				if ( ! is_array( $clause ) || ! isset( $clause['taxonomy'] ) || ! is_string( $clause['taxonomy'] ) || ! taxonomy_exists( $clause['taxonomy'] ) ) {
					continue;
				}

				if ( isset( $clean['post_type'] ) && ! is_object_in_taxonomy( $clean['post_type'], $clause['taxonomy'] ) ) {
					continue;
				}

				$field = isset( $clause['field'] ) && is_string( $clause['field'] ) ? $clause['field'] : 'term_id';

				if ( ! in_array( $field, array( 'term_id', 'id', 'slug', 'name', 'term_taxonomy_id' ), true ) ) {
					continue;
				}

				$terms = isset( $clause['terms'] ) ? array_filter( (array) $clause['terms'], 'is_scalar' ) : array();

				if ( in_array( $field, array( 'term_id', 'id', 'term_taxonomy_id' ), true ) ) {
					$terms = array_map( 'absint', $terms );
				} else {
					$terms = array_map( 'strval', $terms );
				}

				$operator = isset( $clause['operator'] ) && is_string( $clause['operator'] ) ? strtoupper( $clause['operator'] ) : 'IN';

				if ( ! in_array( $operator, array( 'IN', 'NOT IN', 'AND', 'EXISTS', 'NOT EXISTS' ), true ) ) {
					continue;
				}

				$tax_query[] = array(
					'taxonomy'         => $clause['taxonomy'],
					'field'            => $field,
					'terms'            => array_values( $terms ),
					'operator'         => $operator,
					'include_children' => isset( $clause['include_children'] ) && is_scalar( $clause['include_children'] ) ? (bool) $clause['include_children'] : true,
				);

				// A portfolio area filters by one taxonomy.
				if ( count( $tax_query ) >= 5 ) {
					break;
				}
			}

			if ( array_diff( array_keys( $tax_query ), array( 'relation' ) ) ) {
				$clean['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The portfolio's own category filter.
			}
		}

		return $clean;
	}
}

/**
 * Processing data query for load more
 *
 * @param string $method Processing method $wp_query.
 * @param array  $data Data array.
 */
function sight_portfolio_load_more_query_data( $method = 'get', $data = array() ) {
	global $wp_query;

	$output = array();

	$vars = array(
		'in_the_loop',
		'is_single',
		'is_page',
		'is_archive',
		'is_author',
		'is_category',
		'is_tag',
		'is_tax',
		'is_home',
		'is_singular',
		'is_post_query',
	);

	if ( 'get' === $method ) {
		$output = $data;
	}

	foreach ( $vars as $variable ) {
		if ( ! isset( $wp_query->$variable ) ) {
			continue;
		}
		if ( 'get' === $method ) {
			$output[ $variable ] = $wp_query->$variable;
		}
		if ( ! isset( $data[ $variable ] ) ) {
			continue;
		}
		if ( 'init' === $method ) {
			$wp_query->$variable = (bool) $data[ $variable ];
		}
	}

	if ( 'get' === $method ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public hook name since 1.0.0, kept for existing customizations.
		$output = apply_filters( 'ajax_query_args', $output );
	}

	return wp_json_encode( $output );
}

/**
 * Get load more args.
 *
 * @param array $data       The data.
 * @param array $attributes The attributes.
 * @param array $options    The options.
 */
function sight_portfolio_get_load_more_args( $data, $attributes = false, $options = false ) {
	// Ajax Type.
	$ajax_type = version_compare( get_bloginfo( 'version' ), '4.7', '>=' ) ? 'ajax_restapi' : 'ajax';

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public hook name since 1.0.0, kept for existing customizations.
	$ajax_type = apply_filters( 'ajax_load_more_method', $ajax_type );

	$args = array(
		'type'            => $ajax_type,
		'nonce'           => wp_create_nonce( 'sight_load_more' ),
		'url'             => admin_url( 'admin-ajax.php' ),
		'rest_url'        => esc_url( get_rest_url( null, '/sight/v1/portfolio-more-posts' ) ),
		'posts_per_page'  => get_query_var( 'posts_per_page' ),
		'query_data'      => sight_portfolio_load_more_query_data( 'get', $data ),
		'attributes'      => wp_json_encode( $attributes ),
		'options'         => wp_json_encode( $options ),
		'max_num_pages'   => $data['max_num_pages'],
		'pagination_type' => $data['pagination_type'],
		'translation'     => array(
			'load_more' => esc_html__( 'Load more', 'sight' ),
			'loading'   => esc_html__( 'Loading', 'sight' ),
		),
	);

	return $args;
}

/**
 * Fires after the query variable object is created, but before the actual query is run.
 *
 * @param object $wp_query WP Query.
 */
function sight_portfolio_pre_get_posts( &$wp_query ) {

	if ( isset( $wp_query->query['is_sight_query'] ) ) {
		$offset         = (int) $wp_query->get( 'offset' );
		$paged          = (int) $wp_query->get( 'paged' );
		$posts_per_page = (int) $wp_query->get( 'posts_per_page' );

		if ( $wp_query->is_paged ) {
			$page_offset = $offset + ( ( $paged - 1 ) * $posts_per_page );

			$wp_query->set( 'offset', $page_offset );
		} else {
			$wp_query->set( 'offset', $offset );
		}
	}
}
add_action( 'pre_get_posts', 'sight_portfolio_pre_get_posts', 1 );

/**
 * Filters the number of found posts for the query.
 *
 * @param int    $found_posts The number of posts found.
 * @param object $wp_query     WP Query.
 */
function sight_portfolio_found_posts( $found_posts, $wp_query ) {

	if ( isset( $wp_query->query['is_sight_query'] ) ) {

		$offset = isset( $wp_query->query['offset'] ) ? $wp_query->query['offset'] : 0;

		$found_posts = (int) $found_posts - (int) $offset;
	}

	return $found_posts;
}
add_filter( 'found_posts', 'sight_portfolio_found_posts', 1, 2 );

/**
 * Get More Posts
 */
function sight_portfolio_load_more_posts() {

	$posts_end = false;

	// Response default.
	$response = array(
		'page'           => 2,
		'posts_per_page' => 10,
		'query_data'     => array(),
	);

	// Pages printed before Sight 1.1.9, still served from page caches, carry a nonce for the default action.
	if ( wp_doing_ajax() && false === check_ajax_referer( 'sight_load_more', false, false ) && false === check_ajax_referer( -1, false, false ) ) {
		wp_die( '-1', 403 );
	}

	// Read the request.
	$page           = isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 0;
	$posts_per_page = isset( $_POST['posts_per_page'] ) ? absint( wp_unslash( $_POST['posts_per_page'] ) ) : 0;
	$query_data     = isset( $_POST['query_data'] ) ? sanitize_text_field( wp_unslash( $_POST['query_data'] ) ) : '';
	$attributes_raw = isset( $_POST['attributes'] ) ? sanitize_text_field( wp_unslash( $_POST['attributes'] ) ) : '';
	$options_raw    = isset( $_POST['options'] ) ? sanitize_text_field( wp_unslash( $_POST['options'] ) ) : '';

	// Set response values of ajax query.
	if ( $page ) {
		$response['page'] = $page;
	}

	// The block and the widget show at most 100 items per page.
	if ( $posts_per_page ) {
		$response['posts_per_page'] = min( $posts_per_page, 100 );
	}

	if ( $query_data ) {
		$response['query_data'] = map_deep( (array) json_decode( $query_data, true ), 'sanitize_text_field' );
	}

	if ( $attributes_raw ) {
		$response['attributes'] = map_deep( (array) json_decode( $attributes_raw, true ), 'sanitize_text_field' );
	}

	if ( $options_raw ) {
		$response['options'] = map_deep( (array) json_decode( $options_raw, true ), 'sanitize_text_field' );
	}

	// Keep only the query vars a portfolio area sets.
	$clean_vars = sight_portfolio_load_more_clean_query_vars( isset( $response['query_data']['query_vars'] ) ? $response['query_data']['query_vars'] : array() );

	if ( false === $clean_vars ) {
		return array(
			'posts_end' => true,
			'content'   => '',
		);
	}

	$response['query_data']['query_vars'] = $clean_vars;

	// Set Query Vars.
	$query_vars = array_merge(
		$clean_vars,
		array(
			'is_sight_query' => true,
			'paged'          => (int) $response['page'],
			'posts_per_page' => (int) $response['posts_per_page'],
			// What the page itself lists. On admin-ajax, an admin context, WP_Query would add drafts.
			'post_status'    => sight_portfolio_post_statuses(),
			'perm'           => 'readable',
		)
	);

	// Supportfolio filtering for wp authors.
	if ( ! empty( $response['query_data']['is_author'] ) && ! empty( $query_vars['author'] ) ) {
		$query_vars['supportfolio_filters'] = true;
	}

	$attributes = isset( $response['attributes'] ) ? $response['attributes'] : array();
	$options    = isset( $response['options'] ) ? $response['options'] : array();

	// Get Posts.
	ob_start();

	$terms = isset( $_POST['terms'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['terms'] ) ) : array();

	if ( $terms ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The portfolio's category filter: one taxonomy, by slug.
		$query_vars['tax_query'] = array();

		$query_vars['tax_query'][] = array(
			'taxonomy' => 'sight-categories',
			'field'    => 'slug',
			'terms'    => $terms,
		);

		$query_vars['tax_query']['relation'] = 'AND';
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_tax_query
	}

	$the_query = new WP_Query( $query_vars );

	$GLOBALS['wp_query'] = $the_query;

	sight_portfolio_load_more_query_data( 'init', $response['query_data'] );

	if ( $the_query->have_posts() ) :

		// Set query vars, so that we can get them across all templates.
		set_query_var( 'sight_query', $response['query_data'] );

		// Get total number of posts.
		$total = $the_query->post_count;

		while ( $the_query->have_posts() ) :
			$the_query->the_post();

			// Start counting posts.
			$current = $the_query->current_post + 1 + $query_vars['posts_per_page'] * $query_vars['paged'] - $query_vars['posts_per_page'];

			// Check End of posts.
			if ( $the_query->found_posts - $current <= 0 ) {
				$posts_end = true;
			}

			$portfolio_entry = new Sight_Entry( $attributes, $options );

			// Init portfolio entry.
			$portfolio_entry->init();

			// Get item project.
			require apply_filters( 'sight_portfolio_item_path', SIGHT_PATH . 'render/handler/portfolio-entry.php', $attributes, $options, $portfolio_entry );

		endwhile;

	endif;

	wp_reset_postdata();

	$content = ob_get_clean();

	if ( ! $content ) {
		$posts_end = true;
	}

	// Return Result.
	$result = array(
		'posts_end' => $posts_end,
		'content'   => $content,
	);

	return $result;
}

/**
 * AJAX Load More
 */
function sight_portfolio_ajax_load_more() {

	// Check Nonce. Pages printed before Sight 1.1.9, still served from page caches, carry a nonce for the default action.
	if ( false === check_ajax_referer( 'sight_load_more', false, false ) && false === check_ajax_referer( -1, false, false ) ) {
		wp_die( '-1', 403 );
	}

	// Flag the legacy admin-ajax context so entries can add the request-only class.
	sight_doing_ajax_load_more( true );

	// Get Posts.
	$data = sight_portfolio_load_more_posts();

	// Return Result.
	wp_send_json_success( $data );

}
add_action( 'wp_ajax_sight_portfolio_ajax_load_more', 'sight_portfolio_ajax_load_more' );
add_action( 'wp_ajax_nopriv_sight_portfolio_ajax_load_more', 'sight_portfolio_ajax_load_more' );


/**
 * More Posts API Response
 *
 * @param array $request REST API Request.
 */
function sight_portfolio_more_posts_restapi( $request ) {

	// Get Data.
	$data = array(
		'success' => true,
		'data'    => sight_portfolio_load_more_posts(),
	);

	// Return Result.
	return rest_ensure_response( $data );
}

/**
 * Register REST More Posts Routes
 */
function sight_portfolio_register_more_posts_route() {

	register_rest_route(
		'sight/v1',
		'/portfolio-more-posts',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'sight_portfolio_more_posts_restapi',
			// Public and read-only, like the page it serves: the handler rebuilds the query from the allowed vars.
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'sight_portfolio_register_more_posts_route' );
