<?php
namespace Seonix\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Seonix\Tests\Support\PostStore;
use Seonix_Content_Write;
use Seonix_Fix_Broken_Link;
use Seonix_Fix_Image_Alt;
use Seonix_Fix_SSL_Mixed_Content;
use Seonix_REST_API;
use Seonix_SEO_Fix_History;
use WP_REST_Request;

/**
 * A fix changes one thing on the page and leaves every other byte alone.
 *
 * Why: our REST calls run without a user, so WordPress filters every text
 * column of every wp_update_post(). Replacing one broken link removed the map,
 * the form and the script from the whole page, and the rollback could not bring
 * them back.
 */
final class StoredContentTest extends TestCase {

	use PostStore;

	/** What an owner's page may hold: classic embeds plus block markup. */
	private const PAGE = <<<'HTML'
<!-- wp:paragraph -->
<p>Read <a href="https://example.com/old/">this</a> &amp; <a href='https://example.com/other/'>that</a>.</p>
<!-- /wp:paragraph -->

<!-- wp:html -->
<iframe src="https://www.google.com/maps/embed?pb=!1m18!2d2.29&amp;x=1" width="600" height="450" style="border:0;" allowfullscreen="" loading="lazy"></iframe>
<form action="/send" method="post"><input type="hidden" name="t" value="a\b"><select name="s"><option value="1">1</option></select></form>
<script>var re = /\d+\.\d{2}/; var s = "\u00e4 \"x\""; if (1 < 2 && re) { track('a\\b'); }</script>
<!-- /wp:html -->

<!-- wp:uagb/info-box {"block_id":"a1b2","headingTitle":"Gr\u00f6\u00dfe \u0026 Preis","icon":"C:\\icons\\x","svg":"\u003csvg\u003e","url":"https:\/\/example.com\/other"} -->
<div class="wp-block-uagb-info-box"><svg viewBox="0 0 1 1"><path d="M0 0"></path></svg><img src="https://example.com/wp-content/uploads/team.jpg" alt=""></div>
<!-- /wp:uagb/info-box -->
HTML;

	/** @var \Mockery\MockInterface */
	private $history;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Seonix\Tests\TransientStub::$store = array();
		$this->history   = Mockery::mock( Seonix_SEO_Fix_History::class );
		$GLOBALS['wpdb'] = null;
		$this->boot_post_store();

		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value = null ) => $value );

		$this->put_post( 5, self::PAGE, array(
			'post_title'            => 'C:\dir <script>x</script>',
			'post_excerpt'          => 'Kurz <iframe src="https://video.test/1"></iframe> a\b',
			'post_content_filtered' => 'src <form>\u00fc</form>',
		) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	// ─── Fix methods ─────────────────────────────────────────────────────

	public function test_broken_link_fix_changes_only_the_link_and_rolls_back_to_the_same_bytes(): void {
		$before = clone $this->rows[5];
		$params = array( 'post_id' => 5, 'old_url' => 'https://example.com/old/', 'new_url' => 'https://example.com/new/' );
		$method = new Seonix_Fix_Broken_Link( $this->history );

		$result = $method->apply( $params );

		$expected = str_replace( 'https://example.com/old/', 'https://example.com/new/', self::PAGE );
		$this->assertSame( 1, $result['after']['replacements'] );
		$this->assert_row( 5, $before, $expected );
		$this->assertSame( $expected, end( $this->revisions )['post_content'], 'a revision made of a filtered copy would lose the embeds on restore' );

		$this->history->shouldReceive( 'get' )->with( 9 )->andReturn( array(
			'target_id'   => 5,
			'status'      => 'applied',
			'params'      => $params,
			'after_state' => $result['after'],
		) );
		$rolled_back = $method->rollback( 9 );

		$this->assertSame( 1, $rolled_back['before']['reverted_posts'] );
		$this->assert_row( 5, $before, self::PAGE );
	}

	public function test_deep_rewrite_keeps_the_embeds_of_the_other_pages(): void {
		$this->put_post( 6, self::PAGE );
		$before = clone $this->rows[6];
		$this->scan_returns( 6 );

		( new Seonix_Fix_Broken_Link( $this->history ) )->apply( array(
			'post_id' => 5,
			'old_url' => 'https://example.com/old/',
			'new_url' => 'https://example.com/new/',
		) );

		$this->assert_row( 6, $before, str_replace( '/old/', '/new/', self::PAGE ) );
	}

	public function test_removing_a_link_keeps_everything_else(): void {
		$before = clone $this->rows[5];

		( new Seonix_Fix_Broken_Link( $this->history ) )->apply( array(
			'post_id' => 5,
			'old_url' => 'https://example.com/old/',
			'mode'    => 'remove_link',
		) );

		$this->assert_row( 5, $before, str_replace( '<a href="https://example.com/old/">this</a>', 'this', self::PAGE ) );
	}

	public function test_image_alt_fix_and_rollback_keep_everything_else(): void {
		$before = clone $this->rows[5];
		$this->scan_returns( 5 );
		$params = array(
			'post_id'         => 77,
			'image_url'       => 'https://example.com/wp-content/uploads/team.jpg',
			'suggested_value' => 'Team "Nord"',
		);
		$method = new Seonix_Fix_Image_Alt( $this->history );

		$result = $method->apply( $params );

		$this->assert_row( 5, $before, str_replace( 'alt=""', 'alt="Team &quot;Nord&quot;"', self::PAGE ) );

		$this->history->shouldReceive( 'get' )->with( 9 )->andReturn( array(
			'target_id'    => 77,
			'params'       => $params,
			'before_state' => $result['before'],
			'after_state'  => array( 'post_rewrites' => $result['after']['post_rewrites'] ),
		) );
		$method->rollback( 9 );

		$this->assert_row( 5, $before, self::PAGE );
	}

	public function test_mixed_content_fix_and_rollback_keep_everything_else(): void {
		$page = str_replace( 'https://example.com', 'http://example.com', self::PAGE );
		$this->put_post( 5, $page );
		$before = clone $this->rows[5];
		$method = new Seonix_Fix_SSL_Mixed_Content( $this->history );

		$result = $method->apply( array( 'post_id' => 5 ) );

		$this->assert_row( 5, $before, self::PAGE );

		$this->history->shouldReceive( 'get' )->with( 9 )->andReturn( array(
			'target_id'    => 5,
			'before_state' => $result['before'],
			'after_state'  => $result['after'],
		) );
		$method->rollback( 9 );

		$this->assert_row( 5, $before, $page );
	}

	// ─── The writer itself ───────────────────────────────────────────────

	public function test_filters_are_back_after_the_write_even_when_it_throws(): void {
		$this->on_save = static function () {
			throw new \RuntimeException( 'listener failed' );
		};
		try {
			Seonix_Content_Write::update_stored_content( array( 'ID' => 5, 'post_content' => wp_slash( self::PAGE . 'x' ) ) );
			$this->fail( 'the exception of the listener must reach the caller' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'listener failed', $e->getMessage() );
		}

		$this->assertSame( array(), array_filter( $this->filters ) );
		wp_update_post( array( 'ID' => 5, 'post_content' => '<script>1</script>' ) );
		$this->assertSame( '1', $this->rows[5]->post_content, 'the next write is filtered again' );
	}

	public function test_text_other_plugins_save_during_the_write_is_still_filtered(): void {
		$this->put_post( 6, 'old' );
		$this->on_save = static function () {
			wp_update_post( array( 'ID' => 6, 'post_content' => wp_slash( '<script>evil()</script>' ) ) );
			wp_update_post( array( 'ID' => 5, 'post_excerpt' => wp_slash( '<script>evil()</script>' ) ) );
		};

		Seonix_Content_Write::update_stored_content( array( 'ID' => 5, 'post_content' => wp_slash( self::PAGE . 'x' ) ) );

		$this->assertSame( 'evil()', $this->rows[6]->post_content, 'another post' );
		$this->assertSame( 'evil()', $this->rows[5]->post_excerpt, 'new text for the same post' );
		$this->assertSame( self::PAGE . 'x', $this->rows[5]->post_content, 'the page body was re-saved, not changed' );
	}

	public function test_product_save_keeps_the_text_it_does_not_change(): void {
		// WooCommerce passes both texts and the name, the stored ones unslashed.
		Seonix_Content_Write::keep_unchanged_text(
			5,
			fn () => wp_update_post( array(
				'ID'           => 5,
				'post_title'   => $this->rows[5]->post_title,
				'post_excerpt' => $this->rows[5]->post_excerpt,
				'post_content' => wp_slash( 'New <script>evil()</script>' ),
			) )
		);

		$this->assertSame( 'New evil()', $this->rows[5]->post_content );
		$this->assertSame( 'Kurz <iframe src="https://video.test/1"></iframe> a\b', $this->rows[5]->post_excerpt );
		$this->assertSame( 'C:\dir <script>x</script>', $this->rows[5]->post_title );
	}

	// ─── Publishing ──────────────────────────────────────────────────────

	/**
	 * @dataProvider republish_modes
	 */
	public function test_republish_keeps_the_embeds_of_the_page_and_filters_new_ones( bool $preserve_modified ): void {
		$incoming = str_replace(
			'<p>Read ',
			'<p><script>evil()</script><iframe src="https://evil.test/"></iframe><a href="https://example.com/link/">New</a> ',
			self::PAGE
		);

		$this->publish( array( 'content' => $incoming, 'preserve_modified' => $preserve_modified ) );

		$this->assertSame(
			str_replace( '<p>Read ', '<p>evil()<a href="https://example.com/link/">New</a> ', self::PAGE ),
			$this->rows[5]->post_content
		);
		$this->assertSame( $this->rows[5]->post_content, end( $this->revisions )['post_content'] );
		$this->assertSame( 'Kurz <iframe src="https://video.test/1"></iframe> a\b', $this->rows[5]->post_excerpt, 'an excerpt that was not sent stays' );
		$this->assertSame( 'Title', $this->rows[5]->post_title );
	}

	public function republish_modes(): array {
		return array( 'normal' => array( false ), 'housekeeping' => array( true ) );
	}

	public function test_republish_of_a_classic_page_keeps_its_map(): void {
		$map = '<iframe src="https://www.google.com/maps/embed?pb=1&amp;x=2"></iframe>';
		$this->put_post( 5, "<p>One</p>\n" . $map );

		$this->publish( array( 'content' => "<p>One, edited</p>\n" . $map ) );

		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>One, edited</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n" . $map . "\n<!-- /wp:html -->",
			$this->rows[5]->post_content
		);
	}

	public function test_a_new_script_with_the_opening_tag_of_a_stored_one_is_filtered(): void {
		$this->publish( array( 'content' => '<p>x</p><script>evil()</script>' ) );

		$this->assertStringNotContainsString( '<script', $this->rows[5]->post_content );
	}

	// ─── Helpers ─────────────────────────────────────────────────────────

	private function publish( array $params ): void {
		Functions\when( 'is_post_type_viewable' )->justReturn( true );
		Functions\when( 'is_object_in_taxonomy' )->justReturn( false );
		Functions\when( 'get_post_type' )->justReturn( 'page' );
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'is_plugin_active' )->justReturn( false );
		Functions\when( 'rest_ensure_response' )->returnArg();
		Functions\when( 'rest_sanitize_boolean' )->alias( static fn ( $v ) => (bool) $v );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/page/' );
		Functions\when( 'esc_html' )->returnArg();

		$response = ( new Seonix_REST_API() )->handle_publish( new WP_REST_Request(
			array_merge( array( 'title' => 'Title', 'status' => 'publish', 'wp_post_id' => 5 ), $params ),
			array( 'authorization' => 'Bearer sx_test' )
		) );
		$this->assertSame( 5, $response['post_id'] );
	}

	/** The row equals $before in every column but the content. */
	private function assert_row( int $id, \WP_Post $before, string $content ): void {
		$expected               = get_object_vars( $before );
		$expected['post_content'] = $content;
		$this->assertSame( $expected, get_object_vars( $this->rows[ $id ] ) );
	}

	/** Make the LIKE scan over wp_posts find these rows. */
	private function scan_returns( int ...$ids ): void {
		$wpdb        = Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn ( $s ) => $s );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			fn () => array_map( fn ( $id ) => clone $this->rows[ $id ], $ids )
		);
		$GLOBALS['wpdb'] = $wpdb;
	}
}
