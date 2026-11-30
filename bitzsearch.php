<?php
/**
 * Plugin Name:       BitzSearch
 * Plugin URI:        https://wordpress.org/plugins/bitzsearch/
 * Description:       Lets the BitzSearch service set the SEO title, meta description, focus keyphrase and canonical URL of the posts it publishes, in Yoast SEO, Rank Math or SEOPress. It only touches posts published by BitzSearch.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            BitzSearch
 * Author URI:        https://bitzsearch.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bitzsearch
 *
 * @package BitzSearch
 *
 * How it works (one rule, one place):
 * - A post belongs to BitzSearch when it carries the post meta `_bitzsearch_id` (the id of the text in BitzSearch). The BitzSearch
 *   server sets it, in the same REST request that creates or updates the post, and only on posts it published itself.
 * - BitzSearch sends four values as post meta through the normal REST API (`meta` of /wp/v2/posts): `_bitzsearch_title`,
 *   `_bitzsearch_description`, `_bitzsearch_focus_keyword` and `_bitzsearch_canonical`. The marker and the values can only be
 *   written by users who may edit that post and edit the posts of others (editors and administrators), the values only on a BitzSearch
 *   post. Authors and contributors cannot: SEO plugins keep fields such as the canonical URL from them, and so does this plugin.
 * - After the post is saved, the values are copied into the fields of every active SEO plugin (Yoast SEO, Rank Math, SEOPress). A field
 *   the site owner changed or cleared by hand is never overwritten: the plugin remembers what it wrote last and only replaces its own value.
 * - Without any SEO plugin, the plugin prints the title, meta description and canonical itself, on BitzSearch posts only.
 * - GET /wp-json/bitzsearch/v1/status tells BitzSearch that the plugin is active, its version and which SEO plugin it serves.
 * No options, no tables, no cron, no admin screens, no outgoing requests, no tracking.
 */

defined( 'ABSPATH' ) || exit;

define( 'BITZSEARCH_VERSION', '1.0.0' );

/** The marker: a post is a BitzSearch post when this meta holds a BitzSearch text id. */
define( 'BITZSEARCH_MARKER', '_bitzsearch_id' );

/** What the plugin wrote last into each SEO-plugin field, per post (internal, not exposed). */
define( 'BITZSEARCH_SYNCED', '_bitzsearch_synced' );

/**
 * The values BitzSearch sends: field name => own post meta key.
 *
 * @return array<string, string>
 */
function bitzsearch_fields() {
	return array(
		'title'         => '_bitzsearch_title',
		'description'   => '_bitzsearch_description',
		'focus_keyword' => '_bitzsearch_focus_keyword',
		'canonical'     => '_bitzsearch_canonical',
	);
}

/**
 * The SEO plugins the plugin serves: slug => field name => meta key of that SEO plugin.
 *
 * @return array<string, array<string, string>>
 */
function bitzsearch_seo_targets() {
	return array(
		'yoast'     => array(
			'title'         => '_yoast_wpseo_title',
			'description'   => '_yoast_wpseo_metadesc',
			'focus_keyword' => '_yoast_wpseo_focuskw',
			'canonical'     => '_yoast_wpseo_canonical',
		),
		'rank-math' => array(
			'title'         => 'rank_math_title',
			'description'   => 'rank_math_description',
			'focus_keyword' => 'rank_math_focus_keyword',
			'canonical'     => 'rank_math_canonical_url',
		),
		'seopress'  => array(
			'title'         => '_seopress_titles_title',
			'description'   => '_seopress_titles_desc',
			'focus_keyword' => '_seopress_analysis_target_kw',
			'canonical'     => '_seopress_robots_canonical',
		),
	);
}

/**
 * The served SEO plugins that are active on this site. All of them, never only the first.
 *
 * @return string[]
 */
function bitzsearch_active_seo_plugins() {
	$active = array();
	if ( defined( 'WPSEO_VERSION' ) ) {
		$active[] = 'yoast';
	}
	if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
		$active[] = 'rank-math';
	}
	if ( defined( 'SEOPRESS_VERSION' ) ) {
		$active[] = 'seopress';
	}
	return $active;
}

/**
 * Other SEO plugins that print their own title and description. The plugin does not write into them and stays out of the head, so
 * there are never two meta descriptions on a page.
 *
 * @return string[]
 */
function bitzsearch_other_seo_plugins() {
	$other = array();
	if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
		$other[] = 'aioseo';
	}
	if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		$other[] = 'the-seo-framework';
	}
	if ( defined( 'SLIM_SEO_VER' ) ) {
		$other[] = 'slim-seo';
	}
	if ( defined( 'SQ_VERSION' ) ) {
		$other[] = 'squirrly-seo';
	}
	if ( defined( 'SMARTCRAWL_VERSION' ) ) {
		$other[] = 'smartcrawl';
	}
	return $other;
}

/**
 * The active served SEO plugins that print nothing in the head yet. Rank Math stays silent on the front end until its setup wizard is
 * finished (connected or skipped); the values are copied into it all the same and take effect as soon as it is set up.
 *
 * @return string[]
 */
function bitzsearch_idle_seo_plugins() {
	$idle = array();
	if ( in_array( 'rank-math', bitzsearch_active_seo_plugins(), true ) && is_callable( array( '\RankMath\Helper', 'is_invalid_registration' ) ) && \RankMath\Helper::is_invalid_registration() ) {
		$idle[] = 'rank-math';
	}
	return $idle;
}

/**
 * Whether the plugin prints the head tags itself: only when no SEO plugin prints them.
 *
 * @return bool
 */
function bitzsearch_prints_head() {
	return ! array_diff( bitzsearch_active_seo_plugins(), bitzsearch_idle_seo_plugins() ) && ! bitzsearch_other_seo_plugins();
}

/**
 * Whether a post is a BitzSearch post: a regular post that carries the marker.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function bitzsearch_is_own_post( $post_id ) {
	$post_id = (int) $post_id;
	if ( $post_id <= 0 || 'post' !== get_post_type( $post_id ) ) {
		return false;
	}
	$marker = get_post_meta( $post_id, BITZSEARCH_MARKER, true );
	return is_string( $marker ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $marker );
}

/**
 * Sanitizes the BitzSearch text id. Anything else becomes empty, which is not a marker.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function bitzsearch_sanitize_marker( $value ) {
	$value = is_scalar( $value ) ? trim( (string) $value ) : '';
	return 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ) ? $value : '';
}

/**
 * Sanitizes a canonical URL: an absolute http(s) URL, or empty.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function bitzsearch_sanitize_canonical( $value ) {
	$value = is_scalar( $value ) ? trim( (string) $value ) : '';
	if ( '' === $value ) {
		return '';
	}
	$url   = esc_url_raw( $value, array( 'http', 'https' ) );
	$parts = $url ? wp_parse_url( $url ) : false;
	return ( is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) ? $url : '';
}

/**
 * Sanitizes a single line of text (title, description, focus keyphrase).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function bitzsearch_sanitize_text( $value ) {
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

add_action( 'init', 'bitzsearch_register_meta' );

/**
 * Registers the marker and the four values as post meta, readable and writable through the REST API (edit context only).
 *
 * The marker is registered first: the REST API writes meta in registration order, so a request that creates a BitzSearch post with
 * marker and values together stores the marker before the values are checked.
 *
 * @return void
 */
function bitzsearch_register_meta() {
	register_post_meta(
		'post',
		BITZSEARCH_MARKER,
		array(
			'type'              => 'string',
			'description'       => __( 'Id of the BitzSearch text this post was published from.', 'bitzsearch' ),
			'single'            => true,
			'default'           => '',
			'sanitize_callback' => 'bitzsearch_sanitize_marker',
			'auth_callback'     => 'bitzsearch_can_manage_post',
			'show_in_rest'      => array(
				'schema' => array(
					'type'      => 'string',
					'context'   => array( 'edit' ),
					'maxLength' => 64,
				),
			),
		)
	);

	$limits = array(
		'title'         => 300,
		'description'   => 1000,
		'focus_keyword' => 200,
		'canonical'     => 2000,
	);
	$labels = array(
		'title'         => __( 'SEO title set by BitzSearch.', 'bitzsearch' ),
		'description'   => __( 'Meta description set by BitzSearch.', 'bitzsearch' ),
		'focus_keyword' => __( 'Focus keyphrase set by BitzSearch.', 'bitzsearch' ),
		'canonical'     => __( 'Canonical URL set by BitzSearch.', 'bitzsearch' ),
	);
	foreach ( bitzsearch_fields() as $field => $key ) {
		register_post_meta(
			'post',
			$key,
			array(
				'type'              => 'string',
				'description'       => $labels[ $field ],
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'canonical' === $field ? 'bitzsearch_sanitize_canonical' : 'bitzsearch_sanitize_text',
				'auth_callback'     => 'bitzsearch_can_edit_own_post',
				'show_in_rest'      => array(
					'schema' => array(
						'type'      => 'string',
						'context'   => array( 'edit' ),
						'maxLength' => $limits[ $field ],
					),
				),
			)
		);
	}
}

/**
 * Meta auth for the marker: the user may edit this post and the posts of others (editor, administrator).
 *
 * Authors and contributors may not: through the marker they could set a canonical URL or SEO title that their SEO plugin keeps from
 * them (Yoast SEO hides its advanced fields from authors by default). BitzSearch uses the WordPress account the site owner approves
 * when connecting the site; to set these fields, that account must be an editor or administrator.
 *
 * @param bool   $allowed  Whether the user can add the meta (unused).
 * @param string $meta_key Meta key (unused).
 * @param int    $post_id  Post ID.
 * @param int    $user_id  User ID.
 * @return bool
 */
function bitzsearch_can_manage_post( $allowed, $meta_key, $post_id, $user_id ) {
	unset( $allowed, $meta_key );
	$user_id = (int) $user_id;
	return (int) $post_id > 0 && user_can( $user_id, 'edit_post', (int) $post_id ) && user_can( $user_id, 'edit_others_posts' );
}

/**
 * Meta auth for the four values: as for the marker, and it is a BitzSearch post.
 *
 * @param bool   $allowed  Whether the user can add the meta.
 * @param string $meta_key Meta key.
 * @param int    $post_id  Post ID.
 * @param int    $user_id  User ID.
 * @return bool
 */
function bitzsearch_can_edit_own_post( $allowed, $meta_key, $post_id, $user_id ) {
	return bitzsearch_can_manage_post( $allowed, $meta_key, $post_id, $user_id ) && bitzsearch_is_own_post( $post_id );
}

add_action( 'wp_after_insert_post', 'bitzsearch_after_save', 10, 2 );

/**
 * After a post is saved (REST API included, after its meta): copy the values into the active SEO plugins.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post object.
 * @return void
 */
function bitzsearch_after_save( $post_id, $post ) {
	if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
		return;
	}
	bitzsearch_sync( (int) $post_id );
}

/**
 * Copies the BitzSearch values of one post into the fields of every active SEO plugin.
 *
 * A field is written only when it is still the plugin's own: empty and never written before, or still exactly the value the plugin
 * wrote last. A field the site owner filled, changed or cleared by hand stays as it is and is reported as kept.
 *
 * @param int $post_id Post ID.
 * @return array{written: string[], kept: string[]}
 */
function bitzsearch_sync( $post_id ) {
	$result = array(
		'written' => array(),
		'kept'    => array(),
	);
	if ( ! bitzsearch_is_own_post( $post_id ) ) {
		return $result;
	}
	$active = bitzsearch_active_seo_plugins();
	if ( ! $active ) {
		return $result;
	}
	$state  = bitzsearch_synced_state( $post_id );
	$record = $state['record'];
	$fields = bitzsearch_fields();
	$all    = bitzsearch_seo_targets();
	foreach ( $active as $slug ) {
		foreach ( $all[ $slug ] as $field => $target ) {
			// A value BitzSearch never sent, or that was removed with the plugin, changes nothing: only a value that is stored (an empty
			// string included, which is how BitzSearch clears a field) is copied. So a save after reinstalling never wipes a field.
			if ( ! metadata_exists( 'post', $post_id, $fields[ $field ] ) ) {
				continue;
			}
			$ours    = (string) get_post_meta( $post_id, $fields[ $field ], true );
			$current = (string) get_post_meta( $post_id, $target, true );
			$had     = isset( $record[ $target ] );
			// Nothing to do: the field already holds what we would write (the SEO plugin may store a sanitized form of our value).
			if ( $had ? ( $record[ $target ]['src'] === $ours && $record[ $target ]['val'] === $current ) : ( '' === $ours && '' === $current ) ) {
				continue;
			}
			// Still ours: empty and never written by us, or exactly what we stored last time. Otherwise the site owner set it: keep it.
			$still_ours = $had ? ( $record[ $target ]['val'] === $current ) : ( '' === $current );
			if ( ! $still_ours ) {
				$result['kept'][] = $slug . ':' . $field;
				continue;
			}
			if ( '' === $ours ) {
				delete_post_meta( $post_id, $target );
				unset( $record[ $target ] );
			} else {
				update_post_meta( $post_id, $target, wp_slash( $ours ) );
				$record[ $target ] = array(
					'src' => $ours,
					'val' => (string) get_post_meta( $post_id, $target, true ),
				);
			}
			$result['written'][] = $slug . ':' . $field;
		}
	}
	$new_state = array(
		'record' => $record,
		'kept'   => $result['kept'],
	);
	if ( ! $record && ! $result['kept'] ) {
		delete_post_meta( $post_id, BITZSEARCH_SYNCED );
	} elseif ( $new_state !== $state ) {
		update_post_meta( $post_id, BITZSEARCH_SYNCED, wp_slash( wp_json_encode( $new_state ) ) );
	}
	return $result;
}

/**
 * The stored sync state of a post: what the plugin wrote last per SEO-plugin field, and which fields it kept.
 *
 * @param int $post_id Post ID.
 * @return array{record: array<string, array{src: string, val: string}>, kept: string[]}
 */
function bitzsearch_synced_state( $post_id ) {
	$raw    = get_post_meta( $post_id, BITZSEARCH_SYNCED, true );
	$state  = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
	$record = array();
	if ( is_array( $state ) && isset( $state['record'] ) && is_array( $state['record'] ) ) {
		foreach ( $state['record'] as $target => $entry ) {
			if ( is_array( $entry ) && isset( $entry['src'], $entry['val'] ) && is_string( $entry['src'] ) && is_string( $entry['val'] ) ) {
				$record[ (string) $target ] = array(
					'src' => $entry['src'],
					'val' => $entry['val'],
				);
			}
		}
	}
	return array(
		'record' => $record,
		'kept'   => is_array( $state ) && isset( $state['kept'] ) && is_array( $state['kept'] ) ? array_values( array_map( 'strval', $state['kept'] ) ) : array(),
	);
}

add_action( 'rest_api_init', 'bitzsearch_rest' );

/**
 * The status route and the read-only `bitzsearch` field on posts (edit context).
 *
 * @return void
 */
function bitzsearch_rest() {
	register_rest_route(
		'bitzsearch/v1',
		'/status',
		array(
			'methods'             => 'GET',
			'callback'            => 'bitzsearch_rest_status',
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
		)
	);
	register_rest_field(
		'post',
		'bitzsearch',
		array(
			'get_callback' => 'bitzsearch_rest_post_field',
			'schema'       => array(
				'description' => __( 'What BitzSearch set in the SEO plugins for this post.', 'bitzsearch' ),
				'type'        => 'object',
				'context'     => array( 'edit' ),
				'readonly'    => true,
			),
		)
	);
}

/**
 * GET /wp-json/bitzsearch/v1/status
 *
 * @return array<string, mixed>
 */
function bitzsearch_rest_status() {
	return array(
		'plugin'            => 'bitzsearch',
		'version'           => BITZSEARCH_VERSION,
		'seo_plugins'       => bitzsearch_active_seo_plugins(),
		'idle_seo_plugins'  => bitzsearch_idle_seo_plugins(),
		'other_seo_plugins' => bitzsearch_other_seo_plugins(),
		'head'              => bitzsearch_prints_head(),
		'marker'            => BITZSEARCH_MARKER,
		'fields'            => bitzsearch_fields(),
	);
}

/**
 * The `bitzsearch` field of a post: whether it is a BitzSearch post, and what the plugin wrote or kept in the SEO plugins.
 *
 * @param array $data Post data prepared for the response.
 * @return array<string, mixed>|null
 */
function bitzsearch_rest_post_field( $data ) {
	$post_id = isset( $data['id'] ) ? (int) $data['id'] : 0;
	if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
		return null;
	}
	$state   = bitzsearch_synced_state( $post_id );
	$targets = bitzsearch_seo_targets();
	$kept    = array();
	foreach ( $state['kept'] as $entry ) {
		$parts = explode( ':', $entry, 2 );
		if ( 2 === count( $parts ) && isset( $targets[ $parts[0] ][ $parts[1] ] ) ) {
			$kept[] = $targets[ $parts[0] ][ $parts[1] ];
		}
	}
	return array(
		'own'         => bitzsearch_is_own_post( $post_id ),
		'seo_plugins' => bitzsearch_active_seo_plugins(),
		'written'     => array_values( array_diff( array_keys( $state['record'] ), $kept ) ),
		'kept'        => $state['kept'],
	);
}

/**
 * The BitzSearch post being shown, when the plugin prints the head itself; otherwise 0.
 *
 * @return int
 */
function bitzsearch_head_post() {
	if ( ! is_singular( 'post' ) || ! bitzsearch_prints_head() ) {
		return 0;
	}
	$post_id = (int) get_queried_object_id();
	return bitzsearch_is_own_post( $post_id ) ? $post_id : 0;
}

add_filter( 'pre_get_document_title', 'bitzsearch_document_title', 20 );

/**
 * Without an SEO plugin: the SEO title of a BitzSearch post becomes the document title.
 *
 * @param string $title Title so far.
 * @return string
 */
function bitzsearch_document_title( $title ) {
	$post_id = bitzsearch_head_post();
	if ( ! $post_id ) {
		return $title;
	}
	$ours = (string) get_post_meta( $post_id, '_bitzsearch_title', true );
	return '' === $ours ? $title : esc_html( $ours );
}

add_action( 'wp_head', 'bitzsearch_meta_description', 1 );

/**
 * Without an SEO plugin: the meta description of a BitzSearch post.
 *
 * @return void
 */
function bitzsearch_meta_description() {
	$post_id = bitzsearch_head_post();
	if ( ! $post_id ) {
		return;
	}
	$ours = (string) get_post_meta( $post_id, '_bitzsearch_description', true );
	if ( '' !== $ours ) {
		echo '<meta name="description" content="' . esc_attr( $ours ) . '" />' . "\n";
	}
}

add_filter( 'get_canonical_url', 'bitzsearch_canonical_url', 20, 2 );

/**
 * Without an SEO plugin: the canonical URL of a BitzSearch post (WordPress prints the tag itself, rel_canonical).
 *
 * @param string  $url  Canonical URL so far.
 * @param WP_Post $post Post.
 * @return string
 */
function bitzsearch_canonical_url( $url, $post ) {
	if ( ! $post instanceof WP_Post || ! bitzsearch_prints_head() || ! bitzsearch_is_own_post( $post->ID ) ) {
		return $url;
	}
	$ours = (string) get_post_meta( $post->ID, '_bitzsearch_canonical', true );
	return '' === $ours ? $url : $ours;
}
