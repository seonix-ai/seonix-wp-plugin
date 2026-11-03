<?php
namespace Seonix\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Seonix_Woo_Products;
use WC_Product;
use WP_Error;
use WP_Post;
use WP_REST_Request;

require_once __DIR__ . '/../Fakes/FakeWcProduct.php';

/**
 * Covers the WooCommerce product routes (plugin 2.20.0):
 * GET /products?ids=…, GET /products/{id}, POST /products/{id}.
 *
 * Why separate routes instead of /posts: the publish route defaults the status
 * to draft, converts the body to blocks, re-assigns the author and strips HTML
 * from the excerpt. Any of that on a product breaks the shop page. The update
 * here must change the description / short description (through the WC_Product
 * object) and the SEO title / description (through the meta bridge) — and
 * nothing else.
 */
final class WooProductsRouteTest extends TestCase {

	private Seonix_Woo_Products $routes;

	/** @var array<int,WP_Post> */
	private array $posts = array();

	/** @var array<int,WC_Product> */
	private array $products = array();

	/** Post meta store: [post_id][key] => value. @var array<int,array<string,mixed>> */
	private array $meta = array();

	/** update_post_meta calls: [post_id, key, value]. @var array<int,array> */
	private array $meta_writes = array();

	/** Attachment id => [src, width, height]. @var array<int,array> */
	private array $attachments = array();

	/** @var int[] */
	private array $cleaned = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Seonix\Tests\TransientStub::$store = array();
		\WPSEO_Options::reset();

		Functions\when( 'rest_ensure_response' )->returnArg();
		Functions\when( 'is_plugin_active' )->justReturn( false );
		// Connected to Seonix (the read routes send nothing before that).
		Functions\when( 'get_option' )->alias( static fn ( $name, $default = false ) => 'seonix_connected' === $name ? true : array() );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_kses_post' )->alias(
			static fn ( $v ) => (string) preg_replace( '#<(script|iframe|style)\b[^>]*>.*?</\1>#is', '', (string) $v )
		);
		Functions\when( 'get_permalink' )->alias( static fn ( $id ) => "https://shop.test/product/$id/" );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'get_post' )->alias( fn ( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'wc_get_product' )->alias( fn ( $id ) => $this->products[ (int) $id ] ?? false );
		Functions\when( 'get_post_meta' )->alias(
			fn ( $id, $key = '', $single = false ) => $this->meta[ (int) $id ][ $key ] ?? ''
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta_writes[]          = array( (int) $id, $key, $value );
				$this->meta[ (int) $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_get_attachment_image_src' )->alias(
			fn ( $id, $size = 'thumbnail' ) => $this->attachments[ (int) $id ] ?? false
		);
		Functions\when( 'clean_post_cache' )->alias(
			function ( $id ) {
				$this->cleaned[] = (int) $id;
			}
		);

		$this->routes = new Seonix_Woo_Products( static fn () => true );
	}

	protected function tearDown(): void {
		\WPSEO_Options::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ─── Registration / gating ───────────────────────────────────────────

	public function test_routes_register_under_both_namespaces(): void {
		$registered = array();
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route ) use ( &$registered ) {
				$registered[] = $ns . $route;
				return true;
			}
		);

		$this->routes->register_routes();

		$this->assertSame(
			array(
				'seonix/v1/products',
				'seonix/v1/products/(?P<id>\d+)',
				'content-engine/v1/products',
				'content-engine/v1/products/(?P<id>\d+)',
			),
			$registered
		);
	}

	public function test_every_route_answers_409_without_woocommerce(): void {
		$routes = new Seonix_Woo_Products( static fn () => false );
		$this->seedProduct( 10 );

		foreach ( array(
			$routes->handle_list( new WP_REST_Request( array( 'ids' => '10' ) ) ),
			$routes->handle_get( new WP_REST_Request( array( 'id' => 10 ) ) ),
			$routes->handle_update( new WP_REST_Request( array( 'id' => 10, 'description' => 'x' ) ) ),
		) as $result ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'woocommerce_inactive', $result->get_error_code() );
			$this->assertSame( 409, $result->get_error_data()['status'] );
		}
		$this->assertSame( 0, $this->products[10]->save_calls );
	}

	public function test_default_gate_is_off_without_the_woocommerce_class(): void {
		// The production default must read class_exists( 'WooCommerce' ),
		// which the test suite never defines.
		$result = ( new Seonix_Woo_Products() )->handle_get( new WP_REST_Request( array( 'id' => 1 ) ) );
		$this->assertSame( 'woocommerce_inactive', $result->get_error_code() );
	}

	// ─── GET /products/{id} ──────────────────────────────────────────────

	public function test_get_returns_404_for_a_post_that_is_not_a_product(): void {
		$this->posts[5] = new WP_Post( array( 'ID' => 5, 'post_type' => 'post' ) );

		$result = $this->routes->handle_get( new WP_REST_Request( array( 'id' => 5 ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_a_product', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_get_returns_404_for_a_draft_or_missing_product(): void {
		$this->seedProduct( 6, array(), array( 'post_status' => 'draft' ) );

		$this->assertSame( 'not_a_product', $this->routes->handle_get( new WP_REST_Request( array( 'id' => 6 ) ) )->get_error_code() );
		$this->assertSame( 'not_a_product', $this->routes->handle_get( new WP_REST_Request( array( 'id' => 999 ) ) )->get_error_code() );
	}

	public function test_get_returns_the_full_item_shape(): void {
		$this->seedProduct(
			20,
			array(
				'sku'               => 'MUG-01',
				'price'             => '9.50',
				'regular_price'     => '12.00',
				'sale_price'        => '9.50',
				'stock_status'      => 'onbackorder',
				'type'              => 'variable',
				'image_id'          => 301,
				// 301 repeated in the gallery: listed once. 303 has no file: skipped.
				'gallery_image_ids' => array( 302, 301, 303, 304 ),
			)
		);
		$this->attachments = array(
			301 => array( 'https://shop.test/u/featured.jpg', 1200, 800 ),
			302 => array( 'https://shop.test/u/g1.jpg', 600, 600 ),
			304 => array( 'https://shop.test/u/g3.jpg', 400, 300 ),
		);
		$this->meta[301]['_wp_attachment_image_alt'] = 'Blue mug front';
		$this->meta[302]['_wp_attachment_image_alt'] = 'Blue mug side';
		$this->meta[20]['_seonix_seo_title']          = 'Own title';
		$this->meta[20]['_yoast_wpseo_title']         = 'Yoast title';
		$this->meta[20]['_yoast_wpseo_metadesc']      = 'Yoast description';
		$this->meta[20]['_seonix_focus_keyword']      = 'blue mug';

		$item = $this->routes->handle_get( new WP_REST_Request( array( 'id' => 20 ) ) )['item'];

		$this->assertSame(
			array( 'id', 'permalink', 'title', 'status', 'modified_gmt', 'description', 'short_description', 'seo', 'images', 'sku', 'price', 'regular_price', 'sale_price', 'currency', 'stock_status', 'type' ),
			array_keys( $item )
		);
		$this->assertSame( 20, $item['id'] );
		$this->assertSame( 'https://shop.test/product/20/', $item['permalink'] );
		$this->assertSame( 'Product 20', $item['title'] );
		$this->assertSame( 'publish', $item['status'] );
		$this->assertSame( '2026-11-01T09:15:00+00:00', $item['modified_gmt'] );
		// Raw stored HTML — no rendering filters.
		$this->assertSame( '<p>Long <strong>body</strong></p>', $item['description'] );
		$this->assertSame( '<p>Short</p>', $item['short_description'] );
		// Effective SEO values: the active engine (Yoast in the suite) wins,
		// Seonix's own store fills what the engine lacks.
		$this->assertSame(
			array( 'title' => 'Yoast title', 'description' => 'Yoast description', 'focus_keyword' => 'blue mug' ),
			$item['seo']
		);
		$this->assertSame(
			array(
				array( 'id' => 301, 'src' => 'https://shop.test/u/featured.jpg', 'alt' => 'Blue mug front', 'width' => 1200, 'height' => 800 ),
				array( 'id' => 302, 'src' => 'https://shop.test/u/g1.jpg', 'alt' => 'Blue mug side', 'width' => 600, 'height' => 600 ),
				array( 'id' => 304, 'src' => 'https://shop.test/u/g3.jpg', 'alt' => '', 'width' => 400, 'height' => 300 ),
			),
			$item['images']
		);
		$this->assertSame( 'MUG-01', $item['sku'] );
		$this->assertSame( '9.50', $item['price'] );
		$this->assertSame( '12.00', $item['regular_price'] );
		$this->assertSame( '9.50', $item['sale_price'] );
		$this->assertSame( 'EUR', $item['currency'] );
		$this->assertSame( 'onbackorder', $item['stock_status'] );
		$this->assertSame( 'variable', $item['type'] );
	}

	public function test_private_products_are_readable(): void {
		$this->seedProduct( 21, array(), array( 'post_status' => 'private' ) );

		$item = $this->routes->handle_get( new WP_REST_Request( array( 'id' => 21 ) ) )['item'];

		$this->assertSame( 'private', $item['status'] );
	}

	// ─── GET /products?ids= ──────────────────────────────────────────────

	public function test_batch_returns_items_in_request_order_and_lists_missing_ids(): void {
		$this->seedProduct( 3 );
		$this->seedProduct( 1 );
		$this->seedProduct( 7, array(), array( 'post_status' => 'draft' ) );
		$this->posts[8] = new WP_Post( array( 'ID' => 8, 'post_type' => 'page' ) );

		$result = $this->routes->handle_list( new WP_REST_Request( array( 'ids' => '3, 1,7,8,404,3' ) ) );

		$this->assertSame( array( 3, 1 ), array_column( $result['items'], 'id' ) );
		$this->assertSame( array( 7, 8, 404 ), $result['missing'] );
	}

	public function test_batch_rejects_bad_id_lists(): void {
		$too_many = implode( ',', range( 1, 51 ) );
		foreach ( array( '', ',,', 'abc', '1,-2', '1.5', $too_many ) as $ids ) {
			$result = $this->routes->handle_list( new WP_REST_Request( array( 'ids' => $ids ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, "ids=$ids" );
			$this->assertSame( 'invalid_ids', $result->get_error_code() );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}

		$fifty = $this->routes->handle_list( new WP_REST_Request( array( 'ids' => implode( ',', range( 1, 50 ) ) ) ) );
		$this->assertCount( 50, $fifty['missing'] );
	}

	// ─── POST /products/{id} ─────────────────────────────────────────────

	public function test_update_returns_404_for_a_non_product(): void {
		$this->posts[5] = new WP_Post( array( 'ID' => 5, 'post_type' => 'page' ) );

		$result = $this->routes->handle_update( new WP_REST_Request( array( 'id' => 5, 'description' => 'x' ) ) );

		$this->assertSame( 'not_a_product', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->meta_writes );
	}

	public function test_update_description_only_touches_the_description(): void {
		$product = $this->seedProduct( 30 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'          => 30,
			'description' => '<p>New body</p>',
		) ) );

		$this->assertSame( array( array( 'set_description', '<p>New body</p>' ) ), $product->calls );
		$this->assertSame( 1, $product->save_calls );
		$this->assertSame( 'publish', $product->props['status'], 'status must never change' );
		$this->assertSame( '<p>Short</p>', $product->props['short_description'] );
		// No SEO field sent: the meta bridge wrote nothing.
		$this->assertSame( array(), $this->meta_writes );
		$this->assertSame( array( 'description' ), $result['updated'] );
		$this->assertSame( array( 30 ), $this->cleaned );
	}

	public function test_update_slashes_descriptions_for_wp_update_post(): void {
		$product = $this->seedProduct( 39 );

		$this->routes->handle_update( new WP_REST_Request( array(
			'id'                => 39,
			'description'       => '<p>Path C:\\clay and 1\\2</p>',
			'short_description' => '<p>A \\ B</p>',
		) ) );

		// The WC data store passes the text to wp_update_post(), which
		// unslashes it once: what is set must be slashed once.
		$this->assertSame(
			array(
				array( 'set_description', wp_slash( '<p>Path C:\\clay and 1\\2</p>' ) ),
				array( 'set_short_description', wp_slash( '<p>A \\ B</p>' ) ),
			),
			$product->calls
		);
	}

	public function test_update_seo_title_only_writes_only_the_title_keys(): void {
		$product = $this->seedProduct( 31 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'        => 31,
			'seo_title' => 'Blue Mug | Shop',
		) ) );

		// Product text untouched: no setter, no save.
		$this->assertSame( array(), $product->calls );
		$this->assertSame( 0, $product->save_calls );

		$keys = array_column( $this->meta_writes, 1 );
		$this->assertSame( array( '_seonix_seo_title', '_yoast_wpseo_title', '_seonix_meta_fingerprint' ), $keys );
		$this->assertSame( 'Blue Mug | Shop', $this->meta[31]['_yoast_wpseo_title'] );
		$this->assertNotContains( '_seonix_meta_description', $keys );
		$this->assertNotContains( '_yoast_wpseo_metadesc', $keys );
		$this->assertNotContains( '_seonix_focus_keyword', $keys );
		$this->assertSame( array( 'seo_title' ), $result['updated'] );
	}

	public function test_update_all_fields_and_return_fresh_item(): void {
		$product = $this->seedProduct( 32 );
		// The fresh read after save must reflect the write: mirror what WC's
		// data store does to the post row.
		Functions\when( 'clean_post_cache' )->alias(
			function ( $id ) use ( $product ) {
				$this->posts[ $id ]->post_content = $product->props['description'];
				$this->posts[ $id ]->post_excerpt = $product->props['short_description'];
			}
		);

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'                => 32,
			'description'       => '<p>Body</p>',
			'short_description' => '<p>Teaser</p>',
			'seo_title'         => 'Title',
			'seo_description'   => 'Meta description',
		) ) );

		$this->assertSame(
			array( array( 'set_description', '<p>Body</p>' ), array( 'set_short_description', '<p>Teaser</p>' ) ),
			$product->calls
		);
		$this->assertSame( 1, $product->save_calls, 'one save for both text fields' );
		$this->assertSame( 'Meta description', $this->meta[32]['_seonix_meta_description'] );
		$this->assertSame( 'Meta description', $this->meta[32]['_yoast_wpseo_metadesc'] );
		$this->assertSame( array( 'description', 'short_description', 'seo_title', 'seo_description' ), $result['updated'] );
		$this->assertSame( '<p>Body</p>', $result['item']['description'] );
		$this->assertSame( '<p>Teaser</p>', $result['item']['short_description'] );
		$this->assertSame( 'Title', $result['item']['seo']['title'] );
		$this->assertSame( 'Meta description', $result['item']['seo']['description'] );
	}

	public function test_update_runs_html_through_kses(): void {
		$product = $this->seedProduct( 33 );

		$this->routes->handle_update( new WP_REST_Request( array(
			'id'                => 33,
			'description'       => '<p>Hi</p><script>alert(1)</script>',
			'short_description' => '<em>ok</em><script>x()</script>',
		) ) );

		$this->assertSame( '<p>Hi</p>', $product->props['description'] );
		$this->assertSame( '<em>ok</em>', $product->props['short_description'] );
	}

	public function test_update_with_stale_base_modified_is_rejected(): void {
		$product = $this->seedProduct( 34 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'            => 34,
			'description'   => '<p>x</p>',
			'base_modified' => '2026-10-30T08:00:00Z',
		) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'product_changed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( '2026-11-01T09:15:00+00:00', $result->get_error_data()['modified_gmt'] );
		$this->assertSame( array(), $product->calls );
		$this->assertSame( 0, $product->save_calls );
		$this->assertSame( array(), $this->meta_writes );
	}

	public function test_update_with_matching_base_modified_in_another_offset_passes(): void {
		$product = $this->seedProduct( 35 );

		// Same instant as 2026-11-01 09:15:00 UTC, written with an offset:
		// compared as timestamps, not strings.
		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'            => 35,
			'seo_title'     => 'T',
			'base_modified' => '2026-11-01T10:15:00+01:00',
		) ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'seo_title' ), $result['updated'] );
		$this->assertSame( 0, $product->save_calls );
	}

	public function test_update_rejects_unparseable_base_modified(): void {
		$this->seedProduct( 36 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'            => 36,
			'seo_title'     => 'T',
			'base_modified' => 'yesterday-ish',
		) ) );

		$this->assertSame( 'invalid_base_modified', $result->get_error_code() );
		$this->assertSame( array(), $this->meta_writes );
	}

	public function test_update_rejects_lenient_dates(): void {
		$this->seedProduct( 38 );
		foreach ( array( 'now', '2026-11-01', '@1793000000' ) as $raw ) {
			$result = $this->routes->handle_update( new WP_REST_Request( array(
				'id'            => 38,
				'seo_title'     => 'T',
				'base_modified' => $raw,
			) ) );
			$this->assertSame( 'invalid_base_modified', $result->get_error_code(), $raw );
		}
		$this->assertSame( array(), $this->meta_writes );
	}

	public function test_update_refuses_to_rewrite_a_description_with_embedded_content(): void {
		$product = $this->seedProduct( 39, array(), array(
			'post_content' => '<p>Watch it:</p><iframe src="https://www.youtube.com/embed/x"></iframe>',
		) );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'          => 39,
			'description' => '<p>New text</p>',
		) ) );

		$this->assertSame( 'rich_markup', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'description', $result->get_error_data()['field'] );
		$this->assertSame( 0, $product->save_calls );

		// The SEO fields of the same product still go through.
		$ok = $this->routes->handle_update( new WP_REST_Request( array(
			'id'        => 39,
			'seo_title' => 'Video product',
		) ) );
		$this->assertIsArray( $ok );
		$this->assertSame( array( 'seo_title' ), $ok['updated'] );
	}

	public function test_reads_are_refused_before_the_plugin_is_connected(): void {
		Functions\when( 'get_option' )->justReturn( false );
		$this->seedProduct( 40 );

		$result = $this->routes->handle_get( new WP_REST_Request( array( 'id' => 40 ) ) );

		$this->assertSame( 'not_connected', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_update_without_fields_is_rejected(): void {
		$this->seedProduct( 37 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'            => 37,
			'base_modified' => '2026-11-01T09:15:00Z',
		) ) );

		$this->assertSame( 'nothing_to_update', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_update_rejects_non_string_fields(): void {
		$product = $this->seedProduct( 38 );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'          => 38,
			'description' => array( 'not', 'html' ),
		) ) );

		$this->assertSame( 'invalid_param', $result->get_error_code() );
		$this->assertSame( 0, $product->save_calls );
	}

	public function test_update_reports_a_failed_save(): void {
		$product              = $this->seedProduct( 39 );
		$product->save_throws = new \RuntimeException( 'lookup table locked' );

		$result = $this->routes->handle_update( new WP_REST_Request( array(
			'id'          => 39,
			'description' => '<p>x</p>',
			'seo_title'   => 'Not written after a failed save',
		) ) );

		$this->assertSame( 'product_update_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->meta_writes );
	}

	public function test_update_is_rate_limited_per_key(): void {
		$this->seedProduct( 40 );
		Functions\when( '__' )->returnArg();
		$request = new WP_REST_Request(
			array( 'id' => 40, 'seo_title' => 'T' ),
			array( 'authorization' => 'Bearer sx_test' )
		);

		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertIsArray( $this->routes->handle_update( $request ) );
		}
		$limited = $this->routes->handle_update( $request );

		$this->assertSame( 'rate_limited', $limited->get_error_code() );
		$this->assertSame( 429, $limited->get_error_data()['status'] );
	}

	// ─── helpers ─────────────────────────────────────────────────────────

	/**
	 * @param array<string,mixed> $product_props
	 * @param array<string,mixed> $post_fields
	 */
	private function seedProduct( int $id, array $product_props = array(), array $post_fields = array() ): WC_Product {
		$this->posts[ $id ] = new WP_Post( array_merge(
			array(
				'ID'                => $id,
				'post_type'         => 'product',
				'post_status'       => 'publish',
				'post_title'        => "Product $id",
				'post_content'      => '<p>Long <strong>body</strong></p>',
				'post_excerpt'      => '<p>Short</p>',
				'post_modified_gmt' => '2026-11-01 09:15:00',
			),
			$post_fields
		) );
		$this->products[ $id ] = new WC_Product( array_merge(
			array(
				'id'                => $id,
				'description'       => '<p>Long <strong>body</strong></p>',
				'short_description' => '<p>Short</p>',
			),
			$product_props
		) );
		return $this->products[ $id ];
	}
}
