<?php
/**
 * Uninstall: removes the four values BitzSearch sent (SEO title, meta description, focus keyphrase, canonical URL).
 *
 * Two small hidden post meta stay on BitzSearch posts: the marker `_bitzsearch_id` and `_bitzsearch_synced` (what the plugin wrote in the
 * SEO plugin). Without them, a reinstalled plugin would take every value it wrote earlier for one the site owner set himself, and never
 * update it again. The values copied into Yoast SEO, Rank Math or SEOPress stay as well: they are part of the post now. Nothing else is
 * stored (no options, no tables).
 *
 * @package BitzSearch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes the four values on the current site; the marker and the sync record stay (see above).
 *
 * @return void
 */
function bitzsearch_uninstall_site() {
	$keys = array(
		'_bitzsearch_title',
		'_bitzsearch_description',
		'_bitzsearch_focus_keyword',
		'_bitzsearch_canonical',
	);
	foreach ( $keys as $key ) {
		delete_post_meta_by_key( $key );
	}
}

if ( is_multisite() ) {
	$bitzsearch_offset = 0;
	do {
		$bitzsearch_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $bitzsearch_offset,
			)
		);
		foreach ( $bitzsearch_sites as $bitzsearch_site ) {
			switch_to_blog( (int) $bitzsearch_site );
			bitzsearch_uninstall_site();
			restore_current_blog();
		}
		$bitzsearch_offset += 100;
		$bitzsearch_more    = 100 === count( $bitzsearch_sites );
	} while ( $bitzsearch_more );
} else {
	bitzsearch_uninstall_site();
}
