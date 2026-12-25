<?php
/**
 * Content writes that keep the post's public "last modified" date.
 *
 * SEO-fix methods repair markup (alt attributes, dead links, http:// asset
 * URLs) — they do not update the article for readers. WordPress stamps
 * post_modified on every wp_update_post(), and themes / feeds / schema
 * surface that date as "Updated on …". A bulk fix run therefore used to
 * re-stamp dozens of old posts in one day with no visible content change —
 * which reads as manufactured freshness to both users and search engines
 * (deep-scan fixes fan out to up to 200 posts per applied item).
 *
 * HOW: wp_insert_post() unconditionally overwrites post_modified with
 * current_time() on every update — caller-supplied values in $postarr are
 * ignored (verified against core; Trac #36595 was never merged). The only
 * reliable hook is the `wp_insert_post_data` filter, which runs after core
 * computes the dates and immediately before the DB write. The filter is
 * added just for the duration of the call and guards on the post ID, so a
 * nested wp_update_post() fired by some save_post hook for a DIFFERENT post
 * keeps its normal date bump.
 *
 * The same scoped filter also protects the post's own text. Our REST calls run
 * without a logged-in user, so WordPress puts every update through the kses
 * filters, and wp_update_post() re-saves ALL text columns, not only the ones
 * passed in. One replaced link therefore used to delete the iframes, forms and
 * scripts the site owner had put on the page. Text that is already stored on
 * the site is written back byte for byte; text that comes from outside is still
 * filtered by WordPress.
 *
 * Why not kses_remove_filters() around the write: hooks fired by the save
 * (save_post listeners of other plugins) would then write their posts
 * unfiltered too, and other save filters (tag balancing, entity conversion)
 * would still alter the page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Seonix_Content_Write {

	/** Text columns WordPress runs through its save filters on every update. */
	private const TEXT_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' );

	/**
	 * What kses removes from (or rewrites in) a page: whole embed elements, and
	 * block delimiters, whose JSON attributes it re-encodes.
	 */
	private const EMBED_PATTERN = '~<(script|style|iframe|form|object|noscript|svg)\b[^>]*>.*?</\1\s*>|<embed\b[^>]*>|<!--\s+/?wp:.*?-->~is';

	/**
	 * wp_update_post() for text that comes from outside: the fields passed in are
	 * filtered by WordPress as usual, the stored fields that are not part of the
	 * write stay as they are.
	 *
	 * @param array $postarr   Slashed post fields including ID (same as wp_update_post).
	 * @param bool  $wp_error  Whether to return a WP_Error on failure.
	 * @param array $held      Elements taken out by hold_stored_embeds().
	 * @return int|WP_Error Post ID on success; 0 or WP_Error on failure.
	 */
	public static function update( array $postarr, bool $wp_error = false, array $held = array() ) {
		return self::guarded(
			(int) ( $postarr['ID'] ?? 0 ),
			static fn () => wp_update_post( $postarr, $wp_error ),
			false,
			array(),
			$held
		);
	}

	/**
	 * Like update(), and the post keeps its modified date.
	 *
	 * @param array $postarr  Slashed post fields including ID (same as wp_update_post).
	 * @param bool  $wp_error Whether to return a WP_Error on failure.
	 * @param array $held     Elements taken out by hold_stored_embeds().
	 * @return int|WP_Error Post ID on success; 0 or WP_Error on failure
	 *                      (matches wp_update_post's signature).
	 */
	public static function update_preserving_modified( array $postarr, bool $wp_error = false, array $held = array() ) {
		return self::guarded(
			(int) ( $postarr['ID'] ?? 0 ),
			static fn () => wp_update_post( $postarr, $wp_error ),
			true,
			array(),
			$held
		);
	}

	/**
	 * Write back content that was READ FROM THIS POST and changed in one place
	 * (a URL, an alt text). It is saved byte for byte, without the kses filters,
	 * and the modified date stays. Never pass text that came in a request: the
	 * caller must have validated and escaped the one value it inserted.
	 *
	 * @param array $postarr  Slashed post fields including ID (same as wp_update_post).
	 * @param bool  $wp_error Whether to return a WP_Error on failure.
	 * @return int|WP_Error Post ID on success; 0 or WP_Error on failure.
	 */
	public static function update_stored_content( array $postarr, bool $wp_error = false ) {
		return self::guarded(
			(int) ( $postarr['ID'] ?? 0 ),
			static fn () => wp_update_post( $postarr, $wp_error ),
			true,
			array_intersect_key( $postarr, array_flip( self::TEXT_FIELDS ) )
		);
	}

	/**
	 * Run a save that goes through someone else's code (the WooCommerce product
	 * object re-saves title, description and short description together) so that
	 * the text fields it does not change stay as stored.
	 *
	 * @param int      $post_id Post being saved.
	 * @param callable $save    The save itself.
	 * @return mixed Whatever $save returns.
	 */
	public static function keep_unchanged_text( int $post_id, callable $save ) {
		return self::guarded( $post_id, $save, false, array(), array(), true );
	}

	/**
	 * Take the embeds the post already contains out of an incoming body, so a
	 * republish does not delete the map, form or script the owner put there.
	 *
	 * Only elements that are byte-identical to one stored in this very post are
	 * replaced, each by an unguessable marker the save filters leave alone; the
	 * write puts them back. Everything else in the body stays subject to
	 * filtering.
	 *
	 * @param string $incoming Body received from the backend (unslashed).
	 * @param string $stored   Current post_content (unslashed).
	 * @param array  $held     OUT: slashed marker => slashed element, for update().
	 * @return string The body with the known elements replaced by markers.
	 */
	public static function hold_stored_embeds( string $incoming, string $stored, array &$held ): string {
		$held = array();
		if ( ! preg_match_all( self::EMBED_PATTERN, $stored, $matches ) ) {
			return $incoming;
		}
		$known = array_flip( $matches[0] );
		$token = bin2hex( random_bytes( 12 ) );
		$out   = preg_replace_callback(
			self::EMBED_PATTERN,
			static function ( $m ) use ( $known, $token, &$held ) {
				if ( ! isset( $known[ $m[0] ] ) ) {
					return $m[0];
				}
				$name = 'keep-' . $token . '-' . count( $held );
				// A block delimiter becomes an empty block, so the body still
				// reads as block markup; an element becomes an empty span.
				$marker = 0 === strpos( $m[0], '<!--' )
					? '<!-- wp:seonix/' . $name . ' /-->'
					: '<span class="seonix-' . $name . '"></span>';

				$held[ wp_slash( $marker ) ] = wp_slash( $m[0] );
				return $marker;
			},
			$incoming
		);
		if ( ! is_string( $out ) ) {
			$held = array();
			return $incoming;
		}
		return $out;
	}

	/**
	 * Run $save with the scoped filter in place.
	 *
	 * @param int      $post_id    Post the save is about.
	 * @param callable $save       The save itself.
	 * @param bool     $keep_dates Pin post_modified to its current value.
	 * @param array    $trusted    Slashed fields to store byte for byte.
	 * @param array    $held       Slashed marker => slashed element.
	 * @param bool     $unslashed  The save passes stored text without slashing it.
	 * @return mixed Whatever $save returns.
	 */
	private static function guarded( int $post_id, callable $save, bool $keep_dates, array $trusted, array $held = array(), bool $unslashed = false ) {
		$current = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! ( $current instanceof WP_Post ) ) {
			return $save();
		}

		$dates = array();
		if ( $keep_dates && ! empty( $current->post_modified_gmt )
			&& '0000-00-00 00:00:00' !== $current->post_modified_gmt ) {
			$dates = array(
				'post_modified'     => $current->post_modified,
				'post_modified_gmt' => $current->post_modified_gmt,
			);
		}

		// $raw_postarr holds the fields before the save filters ran, slashed.
		$filter = static function ( $data, $postarr, $raw_postarr = null ) use ( $post_id, $dates, $trusted, $held, $unslashed ) {
			if ( ! is_array( $data ) || ! is_array( $postarr ) ) {
				return $data;
			}
			// Only THE post this write targets, and the revision WordPress makes
			// of it. A nested wp_update_post() from a save_post hook (another
			// plugin touching a different post) keeps its normal bump and filters.
			$is_target   = (int) ( $postarr['ID'] ?? 0 ) === $post_id;
			$is_revision = ! $is_target && 'revision' === ( $data['post_type'] ?? '' )
				&& (int) ( $data['post_parent'] ?? 0 ) === $post_id;

			if ( $is_target ) {
				$data = array_merge( $data, $dates );
			}
			if ( ! ( $is_target || $is_revision ) || ! is_array( $raw_postarr ) ) {
				return $data;
			}

			$stored = get_post( $post_id );
			foreach ( self::TEXT_FIELDS as $field ) {
				if ( ! isset( $data[ $field ], $raw_postarr[ $field ] ) || ! is_string( $raw_postarr[ $field ] ) ) {
					continue;
				}
				$raw = $raw_postarr[ $field ];
				if ( $is_target && isset( $trusted[ $field ] ) && $trusted[ $field ] === $raw ) {
					$data[ $field ] = $raw;
				} elseif ( $stored instanceof WP_Post ) {
					$kept = wp_slash( (string) $stored->$field );
					if ( $raw === $kept || ( $unslashed && $raw === $stored->$field ) ) {
						$data[ $field ] = $kept;
					}
				}
			}
			if ( $is_target && $held && isset( $data['post_content'] ) ) {
				$data['post_content'] = strtr( $data['post_content'], $held );
			}
			return $data;
		};

		// Attachments go through their own filter name.
		$hooks = array( 'wp_insert_post_data', 'wp_insert_attachment_data' );
		foreach ( $hooks as $hook ) {
			add_filter( $hook, $filter, PHP_INT_MAX, 3 );
		}
		try {
			return $save();
		} finally {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook, $filter, PHP_INT_MAX );
			}
		}
	}
}
