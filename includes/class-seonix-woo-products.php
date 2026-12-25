<?php
/**
 * WooCommerce product content routes for Seonix product checks and editing.
 *
 * Namespace: seonix/v1 (mirrored under the legacy content-engine/v1)
 *
 * Endpoints:
 *   GET  /products?ids=1,2,3 - Read up to 50 products in one call
 *   GET  /products/{id}      - Read one product
 *   POST /products/{id}      - Partial update: description, short description,
 *                              SEO title, SEO description — nothing else
 *
 * Why these do not reuse /posts: the publish route is built for articles. It
 * defaults the status to draft, converts the body to blocks, re-assigns the
 * author and strips HTML from the excerpt — every one of those would damage a
 * product. Here the description is written through the WC_Product object, so
 * WooCommerce's own hooks, caches and lookup tables run exactly as they do when
 * the owner edits the product in wp-admin, and no other field is touched.
 *
 * Every route answers 409 woocommerce_inactive when WooCommerce is not running.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seonix_Woo_Products {

	// Not named NAMESPACE: PHP 8.6 deprecates that constant name.
	private const REST_NAMESPACE   = 'seonix/v1';
	private const LEGACY_NAMESPACE = 'content-engine/v1';

	/** Upper bound for GET /products?ids=… — one Seonix product check page. */
	private const MAX_BATCH = 50;

	/** Statuses a product must have to be readable or writable here. */
	private const READABLE_STATUSES = array( 'publish', 'private' );

	/** Product reads per minute per API key; one call returns up to MAX_BATCH. */
	private const READ_MAX_PER_MINUTE = 120;

	/** Product updates per minute per API key. */
	const UPDATE_MAX_PER_MINUTE = 30;

	/**
	 * Reports whether WooCommerce is active. Injectable so tests can flip it
	 * without defining a global WooCommerce class that would leak into every
	 * other test in the suite.
	 *
	 * @var callable
	 */
	private $is_woo_active;

	/**
	 * @param callable|null $is_woo_active Returns true when WooCommerce runs.
	 */
	public function __construct( ?callable $is_woo_active = null ) {
		$this->is_woo_active = $is_woo_active ?? static function () {
			return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
		};
	}

	/**
	 * Register the product routes under both namespaces, like every other
	 * backend-facing route (API-key auth via Seonix_Auth::validate_request).
	 */
	public function register_routes() {
		foreach ( array( self::REST_NAMESPACE, self::LEGACY_NAMESPACE ) as $ns ) {
			register_rest_route( $ns, '/products', array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_list' ),
				'permission_callback' => array( 'Seonix_Auth', 'validate_request' ),
			) );

			register_rest_route( $ns, '/products/(?P<id>\d+)', array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'handle_get' ),
					'permission_callback' => array( 'Seonix_Auth', 'validate_request' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle_update' ),
					'permission_callback' => array( 'Seonix_Auth', 'validate_request' ),
				),
			) );
		}
	}

	// ─── Read ─────────────────────────────────────────────────────

	/**
	 * GET /products?ids=1,2,3 — read 1 to 50 products.
	 *
	 * Ids that are not a published or private product come back in `missing`
	 * instead of failing the whole batch: a product deleted since the last scan
	 * must not hide the other 49.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_list( WP_REST_Request $request ) {
		$blocked = $this->guard_read( $request );
		if ( is_wp_error( $blocked ) ) {
			return $blocked;
		}

		$ids = $this->parse_ids( $request->get_param( 'ids' ) );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$items   = array();
		$missing = array();
		foreach ( $ids as $id ) {
			$loaded = $this->load_product( $id );
			if ( null === $loaded ) {
				$missing[] = $id;
				continue;
			}
			$items[] = $this->format_item( $loaded['post'], $loaded['product'] );
		}

		return rest_ensure_response( array(
			'items'   => $items,
			'missing' => $missing,
		) );
	}

	/**
	 * GET /products/{id} — read one product.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_get( WP_REST_Request $request ) {
		$blocked = $this->guard_read( $request );
		if ( is_wp_error( $blocked ) ) {
			return $blocked;
		}

		$loaded = $this->load_product( (int) $request->get_param( 'id' ) );
		if ( null === $loaded ) {
			return $this->not_a_product();
		}

		return rest_ensure_response( array(
			'item' => $this->format_item( $loaded['post'], $loaded['product'] ),
		) );
	}

	// ─── Update ───────────────────────────────────────────────────

	/**
	 * POST /products/{id} — partial update of the product's text.
	 *
	 * Body (all optional, at least one of the first four):
	 *   description, short_description, seo_title, seo_description,
	 *   base_modified (RFC3339 — the modified_gmt the caller last read).
	 *
	 * Only the fields present in the body are written. Status, author, slug,
	 * price, images and every other product field stay exactly as they are.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_update( WP_REST_Request $request ) {
		$inactive = $this->require_woocommerce();
		if ( is_wp_error( $inactive ) ) {
			return $inactive;
		}

		$rl = Seonix_REST_API::check_rate_limit( $request, 'product_update', self::UPDATE_MAX_PER_MINUTE );
		if ( is_wp_error( $rl ) ) {
			return $rl;
		}

		$post_id = (int) $request->get_param( 'id' );
		$loaded  = $this->load_product( $post_id );
		if ( null === $loaded ) {
			return $this->not_a_product();
		}

		// Collect the fields the caller actually sent. null = absent = untouched.
		$fields = array();
		foreach ( array( 'description', 'short_description', 'seo_title', 'seo_description' ) as $name ) {
			$value = $request->get_param( $name );
			if ( null === $value ) {
				continue;
			}
			if ( ! is_string( $value ) ) {
				return new WP_Error(
					'invalid_param',
					sprintf( 'Field "%s" must be a string.', $name ),
					array( 'status' => 400 )
				);
			}
			$fields[ $name ] = $value;
		}
		if ( empty( $fields ) ) {
			return new WP_Error(
				'nothing_to_update',
				'Send at least one of description, short_description, seo_title, seo_description.',
				array( 'status' => 400 )
			);
		}

		// Optimistic concurrency: the owner reviewed a specific revision in
		// Seonix. If the product changed on the site since then (an edit in
		// wp-admin, a stock sync bumping the row), writing would silently drop
		// that change — answer 409 with the current stamp instead.
		$base_modified = $request->get_param( 'base_modified' );
		if ( null !== $base_modified && '' !== $base_modified ) {
			$base_ts = $this->parse_rfc3339( $base_modified );
			if ( false === $base_ts ) {
				return new WP_Error(
					'invalid_base_modified',
					'base_modified must be an RFC3339 timestamp.',
					array( 'status' => 400 )
				);
			}
			$current_ts = $this->gmt_timestamp( $loaded['post']->post_modified_gmt );
			if ( $current_ts !== $base_ts ) {
				return new WP_Error(
					'product_changed',
					'The product was changed on the site after Seonix read it.',
					array(
						'status'       => 409,
						'modified_gmt' => $this->to_rfc3339( $loaded['post']->post_modified_gmt ),
					)
				);
			}
		}

		$product = $loaded['product'];

		// Description / short description through the WC product object, so
		// WooCommerce's save hooks, transients and lookup tables run as they do
		// for an edit in wp-admin. HTML is kept (it is the product page body)
		// and filtered through wp_kses_post — no block conversion.
		// A description holding markup the safe HTML filter removes (an embedded
		// video, a form, inline styles, page-builder code) would lose it on a
		// rewrite from Seonix, and products keep no revisions to undo with.
		// Refuse those fields; the SEO title and description still go through.
		foreach ( array( 'description' => 'post_content', 'short_description' => 'post_excerpt' ) as $field => $column ) {
			if ( isset( $fields[ $field ] ) && $this->would_lose_markup( (string) $loaded['post']->{$column} ) ) {
				return new WP_Error(
					'rich_markup',
					'This product text contains embedded content (a video, a form or custom code) that would be lost. Edit it on the site.',
					array(
						'status' => 409,
						'field'  => $field,
					)
				);
			}
		}

		if ( isset( $fields['description'] ) || isset( $fields['short_description'] ) ) {
			// wp_slash: the WC data store hands the text to wp_update_post(),
			// which wp_unslash()es it — without this "C:\dir" is saved as
			// "C:dir". WooCommerce's own REST API slashes the same way
			// (wp_filter_post_kses).
			if ( isset( $fields['description'] ) ) {
				$product->set_description( wp_slash( wp_kses_post( $fields['description'] ) ) );
			}
			if ( isset( $fields['short_description'] ) ) {
				$product->set_short_description( wp_slash( wp_kses_post( $fields['short_description'] ) ) );
			}
			try {
				// The data store saves both texts together: the one that was not
				// sent has to stay exactly as the owner wrote it.
				Seonix_Content_Write::keep_unchanged_text(
					$post_id,
					static function () use ( $product ) {
						return $product->save();
					}
				);
			} catch ( \Throwable $e ) {
				// The exception text can carry SQL or file paths: log it, answer
				// with a generic message.
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->error( 'Seonix product update failed: ' . $e->getMessage(), array( 'source' => 'seonix' ) );
				}
				return new WP_Error(
					'product_update_failed',
					'The product could not be saved.',
					array( 'status' => 500 )
				);
			}
		}

		// SEO title / description through the meta bridge: Seonix's own keys
		// plus every active SEO engine. Only the keys sent are passed, and the
		// bridge leaves absent keys untouched. AIOSEO is covered inside write()
		// (it fans out to write_aioseo() when AIOSEO is active) — unlike the
		// publish route, which writes postmeta through meta_input and therefore
		// has to complete AIOSEO separately after the insert.
		$seo = array();
		if ( isset( $fields['seo_title'] ) ) {
			$seo['seo_title'] = $fields['seo_title'];
		}
		if ( isset( $fields['seo_description'] ) ) {
			$seo['meta_description'] = $fields['seo_description'];
		}
		if ( ! empty( $seo ) ) {
			Seonix_Meta_Bridge::write( $post_id, $seo );
		}

		// Same post-write refresh as the publish route: drop the cached row,
		// rebuild the SEO indexable from the new values, and invalidate the
		// engines' XML sitemap caches so the new lastmod shows up.
		clean_post_cache( $post_id );
		Seonix_REST_API::rebuild_yoast_indexable( $post_id );
		Seonix_Meta_Bridge::invalidate_sitemap_caches();

		$fresh = $this->load_product( $post_id );
		if ( null === $fresh ) {
			// Only reachable if another plugin's save hook trashed or retyped
			// the product mid-request.
			return $this->not_a_product();
		}

		return rest_ensure_response( array(
			'item'    => $this->format_item( $fresh['post'], $fresh['product'] ),
			'updated' => array_keys( $fields ),
		) );
	}

	// ─── Helpers ──────────────────────────────────────────────────

	/**
	 * @return true|WP_Error
	 */
	private function require_woocommerce() {
		if ( call_user_func( $this->is_woo_active ) ) {
			return true;
		}
		return new WP_Error(
			'woocommerce_inactive',
			'WooCommerce is not active on this site.',
			array( 'status' => 409 )
		);
	}

	/**
	 * @return WP_Error
	 */
	private function not_a_product() {
		return new WP_Error(
			'not_a_product',
			'No published or private WooCommerce product with this ID.',
			array( 'status' => 404 )
		);
	}

	/**
	 * Gate shared by the read routes: WooCommerce active, the plugin connected
	 * to Seonix (nothing is sent before that, as readme.txt promises) and a
	 * per-key rate limit — one call reads up to 50 products.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	private function guard_read( WP_REST_Request $request ) {
		$inactive = $this->require_woocommerce();
		if ( is_wp_error( $inactive ) ) {
			return $inactive;
		}
		if ( ! Seonix_Auth::is_connected() ) {
			return new WP_Error( 'not_connected', 'The plugin is not connected to Seonix.', array( 'status' => 403 ) );
		}
		$rl = Seonix_REST_API::check_rate_limit( $request, 'product_read', self::READ_MAX_PER_MINUTE );
		if ( is_wp_error( $rl ) ) {
			return $rl;
		}
		return true;
	}

	/**
	 * Strict RFC3339 parse ("2026-11-03T10:00:00+00:00" or "...Z"); false
	 * for anything else, so "now" or a bare date cannot pass the guard.
	 *
	 * @param mixed $raw Raw value.
	 * @return int|false Unix timestamp.
	 */
	private function parse_rfc3339( $raw ) {
		if ( ! is_string( $raw ) ) {
			return false;
		}
		$raw = trim( $raw );
		foreach ( array( DATE_RFC3339, 'Y-m-d\TH:i:s\Z', DATE_RFC3339_EXTENDED ) as $format ) {
			$dt = DateTimeImmutable::createFromFormat( $format, $raw, new DateTimeZone( 'UTC' ) );
			if ( false !== $dt ) {
				return $dt->getTimestamp();
			}
		}
		return false;
	}

	/**
	 * Whether rewriting this HTML through wp_kses_post would drop markup
	 * (iframes, forms, style/script, svg, page-builder attributes): the safe
	 * filter's output differs from the stored text once whitespace is ignored.
	 *
	 * @param string $html Stored HTML.
	 * @return bool
	 */
	private function would_lose_markup( $html ) {
		if ( '' === trim( $html ) ) {
			return false;
		}
		$normalize = static function ( $s ) {
			return preg_replace( '/\s+/', '', (string) $s );
		};
		return $normalize( wp_kses_post( $html ) ) !== $normalize( $html );
	}

	/**
	 * Parse the ids query param: comma-separated positive integers, 1 to 50,
	 * duplicates collapsed, request order kept.
	 *
	 * @param mixed $raw Raw param.
	 * @return int[]|WP_Error
	 */
	private function parse_ids( $raw ) {
		if ( is_array( $raw ) ) {
			foreach ( $raw as $part ) {
				if ( ! is_scalar( $part ) ) {
					return new WP_Error(
						'invalid_ids',
						'ids must be a comma-separated list of positive integers.',
						array( 'status' => 400 )
					);
				}
			}
			$raw = implode( ',', array_map( 'strval', $raw ) );
		}
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';

		$ids = array();
		if ( '' !== $raw ) {
			foreach ( explode( ',', $raw ) as $token ) {
				$token = trim( $token );
				if ( '' === $token ) {
					continue;
				}
				if ( ! ctype_digit( $token ) || (int) $token <= 0 ) {
					return new WP_Error(
						'invalid_ids',
						'ids must be a comma-separated list of positive integers.',
						array( 'status' => 400 )
					);
				}
				$ids[ (int) $token ] = true;
			}
		}
		$ids = array_keys( $ids );

		if ( empty( $ids ) || count( $ids ) > self::MAX_BATCH ) {
			return new WP_Error(
				'invalid_ids',
				sprintf( 'Pass between 1 and %d product ids.', self::MAX_BATCH ),
				array( 'status' => 400 )
			);
		}
		return $ids;
	}

	/**
	 * Load a product as both its post row and its WC_Product object.
	 *
	 * Null unless the id is a `product` post in a readable status and
	 * WooCommerce resolves it to a product object.
	 *
	 * @param int $id Post ID.
	 * @return array{post:WP_Post,product:WC_Product}|null
	 */
	private function load_product( $id ) {
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! ( $post instanceof WP_Post )
			|| 'product' !== $post->post_type
			|| ! in_array( $post->post_status, self::READABLE_STATUSES, true ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return null;
		}
		return array(
			'post'    => $post,
			'product' => $product,
		);
	}

	/**
	 * The ITEM shape Seonix's product check reads.
	 *
	 * Description and short description are the raw stored HTML — the caller
	 * edits and sends them back, so they must round-trip without any rendering
	 * filter (shortcodes, wpautop) applied.
	 *
	 * @param WP_Post    $post    Product post row.
	 * @param WC_Product $product WooCommerce product.
	 * @return array<string,mixed>
	 */
	private function format_item( $post, $product ) {
		$seo = Seonix_Meta_Bridge::read_effective( (int) $post->ID );

		return array(
			'id'                => (int) $post->ID,
			'permalink'         => (string) get_permalink( $post->ID ),
			'title'             => (string) $post->post_title,
			'status'            => (string) $post->post_status,
			'modified_gmt'      => $this->to_rfc3339( $post->post_modified_gmt ),
			'description'       => (string) $post->post_content,
			'short_description' => (string) $post->post_excerpt,
			'seo'               => array(
				'title'         => (string) $seo['seo_title'],
				'description'   => (string) $seo['meta_description'],
				'focus_keyword' => (string) $seo['focus_keyword'],
			),
			'images'            => $this->format_images( $product ),
			'sku'               => (string) $product->get_sku(),
			'price'             => (string) $product->get_price(),
			'regular_price'     => (string) $product->get_regular_price(),
			'sale_price'        => (string) $product->get_sale_price(),
			'currency'          => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'stock_status'      => (string) $product->get_stock_status(),
			'type'              => (string) $product->get_type(),
		);
	}

	/**
	 * Featured image first, then the gallery in its stored order. An image
	 * used as both featured and gallery is listed once; attachments that no
	 * longer resolve to a file are skipped.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return array<int,array{id:int,src:string,alt:string,width:int,height:int}>
	 */
	private function format_images( $product ) {
		$ids = array();
		$featured = (int) $product->get_image_id();
		if ( $featured > 0 ) {
			$ids[] = $featured;
		}
		foreach ( (array) $product->get_gallery_image_ids() as $gallery_id ) {
			$gallery_id = (int) $gallery_id;
			if ( $gallery_id > 0 && ! in_array( $gallery_id, $ids, true ) ) {
				$ids[] = $gallery_id;
			}
		}

		$images = array();
		foreach ( $ids as $attachment_id ) {
			$src = wp_get_attachment_image_src( $attachment_id, 'full' );
			if ( ! is_array( $src ) || empty( $src[0] ) ) {
				continue;
			}
			$images[] = array(
				'id'     => $attachment_id,
				'src'    => (string) $src[0],
				'alt'    => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
				'width'  => isset( $src[1] ) ? (int) $src[1] : 0,
				'height' => isset( $src[2] ) ? (int) $src[2] : 0,
			);
		}
		return $images;
	}

	/**
	 * MySQL GMT datetime → Unix timestamp, false for zero/unparseable dates.
	 *
	 * @param string $mysql_gmt e.g. "2026-11-03 10:30:00".
	 * @return int|false
	 */
	private function gmt_timestamp( $mysql_gmt ) {
		if ( empty( $mysql_gmt ) || 0 === strpos( (string) $mysql_gmt, '0000-00-00' ) ) {
			return false;
		}
		return strtotime( $mysql_gmt . ' UTC' );
	}

	/**
	 * MySQL GMT datetime → RFC3339 ("2026-11-03T10:30:00+00:00"), '' when
	 * the date is zero or unparseable.
	 *
	 * @param string $mysql_gmt GMT datetime.
	 * @return string
	 */
	private function to_rfc3339( $mysql_gmt ) {
		$ts = $this->gmt_timestamp( $mysql_gmt );
		return false === $ts ? '' : gmdate( 'Y-m-d\TH:i:sP', $ts );
	}
}
