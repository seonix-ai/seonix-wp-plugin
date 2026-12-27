<?php
namespace Seonix\Tests\Unit\Methods;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Seonix_Fix_Image_Alt;
use Seonix_SEO_Fix_History;
use WP_Error;

/**
 * Covers Seonix_Fix_Image_Alt's deep pass (rewriting empty alt="" in
 * post_content across posts) and its SURGICAL rollback: undo reverts the
 * attachment meta AND puts the alt we wrote back to empty on the current
 * content of every post the fix touched — only where the alt is still exactly
 * our value, so unrelated edits survive. No page copies are stored or used.
 *
 * The attachment id is passed directly (resolve_attachment_id short-circuits on
 * post_id) so these tests don't need attachment_url_to_postid.
 */
final class ImageAltTest extends TestCase {

	private const IMG    = 'https://example.com/wp-content/uploads/cat.jpg';
	private const ALT    = 'A grey cat';
	private const ATT_ID = 42;

	/** @var \Mockery\MockInterface */
	private $history;

	private Seonix_Fix_Image_Alt $method;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->history = Mockery::mock( Seonix_SEO_Fix_History::class );
		$this->method  = new Seonix_Fix_Image_Alt( $this->history );

		Functions\when( 'sanitize_text_field' )->alias( static fn ( $v ) => trim( strip_tags( (string) $v ) ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/** Wire a $wpdb that returns the given posts from the deep-scan SELECT. */
	private function wpdb_returning( array $rows ): void {
		$wpdb        = Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( fn( $s ) => $s );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $q ) => $q );
		$wpdb->shouldReceive( 'get_results' )->andReturn( $rows );
		$GLOBALS['wpdb'] = $wpdb;
	}

	public function test_apply_sets_meta_rewrites_alt_and_records_affected_post_ids(): void {
		Functions\when( 'get_post' )->justReturn( null ); // Seonix_Content_Write date probe
		Functions\when( 'get_post_meta' )->justReturn( '' ); // attachment alt currently empty
		Functions\when( 'update_post_meta' )->justReturn( true );

		$this->wpdb_returning( array(
			(object) array(
				'ID'           => 100,
				'post_content' => '<p>Hi</p><img src="' . self::IMG . '" alt="">',
			),
		) );

		$written = null;
		Functions\expect( 'wp_update_post' )
			->once()
			->with( Mockery::on( function ( $u ) use ( &$written ) {
				$written = $u['post_content'];
				return 100 === (int) $u['ID'];
			} ), true )
			->andReturn( 100 );

		$r = $this->method->apply( array(
			'post_id'         => self::ATT_ID,
			'image_url'       => self::IMG,
			'suggested_value' => self::ALT,
		) );

		$this->assertIsArray( $r );
		$this->assertFalse( $r['no_op'] );
		// The <img> alt was filled with our value (quote-free needle: wp_slash
		// escapes the surrounding quotes in the written content).
		$this->assertStringContainsString( self::ALT, $written );
		// Affected post ids are persisted UNDER after_state so rollback can find
		// them — a top-level key would be dropped by the controller.
		$this->assertSame( array( 100 => 1 ), $r['after']['post_rewrites'] );
		$this->assertTrue( $r['after']['exact_image'] );
	}

	public function test_rollback_reverts_meta_and_surgically_reverts_alt_in_posts(): void {
		$this->history->shouldReceive( 'get' )
			->with( 7 )
			->andReturn( array(
				'id'          => 7,
				'method'      => 'image_alt',
				'params'      => array( 'image_url' => self::IMG, 'suggested_value' => self::ALT ),
				'target_id'   => self::ATT_ID,
				'before_state' => array( 'value' => '' ), // meta was empty before the fix
				'after_state' => array( 'value' => self::ALT, 'post_rewrites' => array( '100' => 1 ) ),
			) );

		// Attachment meta still holds the value we wrote — the stale-guard passes.
		Functions\when( 'get_post_meta' )->justReturn( self::ALT );
		// Meta revert (base rollback) writes the old empty value.
		Functions\expect( 'update_post_meta' )->once()->andReturn( true );

		// Current content still carries exactly the alt we wrote.
		Functions\when( 'get_post' )->justReturn( (object) array(
			'ID'           => 100,
			'post_content' => '<img src="' . self::IMG . '" alt="' . self::ALT . '">',
		) );

		$written = null;
		Functions\expect( 'wp_update_post' )
			->once()
			->with( Mockery::on( function ( $u ) use ( &$written ) {
				$written = $u['post_content'];
				return 100 === (int) $u['ID'];
			} ), true )
			->andReturn( 100 );

		$r = $this->method->rollback( 7 );

		$this->assertIsArray( $r );
		// alt reverted back to empty — our value is gone from the written content.
		$this->assertStringNotContainsString( self::ALT, $written );
		$this->assertSame( 1, $r['reverted_posts'] );
	}

	public function test_rollback_skips_post_whose_alt_was_changed_since(): void {
		$this->history->shouldReceive( 'get' )
			->with( 7 )
			->andReturn( array(
				'method'      => 'image_alt',
				'params'      => array( 'image_url' => self::IMG, 'suggested_value' => self::ALT ),
				'target_id'   => self::ATT_ID,
				'before_state' => array( 'value' => '' ),
				'after_state' => array( 'value' => self::ALT, 'post_rewrites' => array( '100' => 1 ) ),
			) );

		// Attachment meta still holds the value we wrote — the stale-guard passes.
		Functions\when( 'get_post_meta' )->justReturn( self::ALT );
		Functions\expect( 'update_post_meta' )->once()->andReturn( true ); // meta still reverts

		// An editor replaced our alt with their own caption — must NOT be clobbered.
		Functions\when( 'get_post' )->justReturn( (object) array(
			'ID'           => 100,
			'post_content' => '<img src="' . self::IMG . '" alt="Editor wrote a better caption">',
		) );
		Functions\expect( 'wp_update_post' )->never(); // content left untouched

		$r = $this->method->rollback( 7 );

		$this->assertIsArray( $r );
		$this->assertSame( 0, $r['reverted_posts'] );
	}

	public function test_apply_rewrites_block_json_alt(): void {
		// Spectra/UAGB store the image inside block-attribute JSON, not an <img>
		// tag. The shared walker must fill "alt":"" forward.
		Functions\when( 'get_post' )->justReturn( null ); // Seonix_Content_Write date probe
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );

		$block = '<!-- wp:uagb/image {"id":9,"url":"' . self::IMG . '","alt":""} /-->';
		$this->wpdb_returning( array( (object) array( 'ID' => 100, 'post_content' => $block ) ) );

		$written = null;
		Functions\expect( 'wp_update_post' )
			->once()
			->with( Mockery::on( function ( $u ) use ( &$written ) {
				$written = $u['post_content'];
				return 100 === (int) $u['ID'];
			} ), true )
			->andReturn( 100 );

		$r = $this->method->apply( array(
			'post_id'         => self::ATT_ID,
			'image_url'       => self::IMG,
			'suggested_value' => self::ALT,
		) );

		$this->assertSame( array( 100 => 1 ), $r['after']['post_rewrites'] );
		$this->assertStringContainsString( self::ALT, $written ); // alt written into the JSON
	}

	public function test_rollback_reverts_block_json_alt(): void {
		// The shared block-JSON walker must also run in reverse.
		$this->history->shouldReceive( 'get' )
			->with( 7 )
			->andReturn( array(
				'method'      => 'image_alt',
				'params'      => array( 'image_url' => self::IMG, 'suggested_value' => self::ALT ),
				'target_id'   => self::ATT_ID,
				'before_state' => array( 'value' => '' ),
				'after_state' => array( 'value' => self::ALT, 'post_rewrites' => array( '100' => 1 ) ),
			) );
		// Attachment meta still holds the value we wrote — the stale-guard passes.
		Functions\when( 'get_post_meta' )->justReturn( self::ALT );
		Functions\expect( 'update_post_meta' )->once()->andReturn( true );

		$block = '<!-- wp:uagb/image {"id":9,"url":"' . self::IMG . '","alt":"' . self::ALT . '"} /-->';
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 100, 'post_content' => $block ) );

		$written = null;
		Functions\expect( 'wp_update_post' )
			->once()
			->with( Mockery::on( function ( $u ) use ( &$written ) {
				$written = $u['post_content'];
				return 100 === (int) $u['ID'];
			} ), true )
			->andReturn( 100 );

		$r = $this->method->rollback( 7 );

		$this->assertStringNotContainsString( self::ALT, $written ); // our alt reverted out of the JSON
		$this->assertSame( 1, $r['reverted_posts'] );
	}

	public function test_rollback_old_row_without_post_rewrites_reverts_meta_only(): void {
		// Rows applied before this fix shipped never persisted post_rewrites;
		// rollback must still revert the attachment meta and touch no content.
		$this->history->shouldReceive( 'get' )
			->with( 7 )
			->andReturn( array(
				'method'      => 'image_alt',
				'params'      => array( 'image_url' => self::IMG, 'suggested_value' => self::ALT ),
				'target_id'   => self::ATT_ID,
				'before_state' => array( 'value' => '' ),
				'after_state' => array( 'value' => self::ALT ), // no post_rewrites
			) );

		// Attachment meta still holds the value we wrote — the stale-guard passes.
		Functions\when( 'get_post_meta' )->justReturn( self::ALT );
		Functions\expect( 'update_post_meta' )->once()->andReturn( true );
		Functions\expect( 'wp_update_post' )->never();

		$r = $this->method->rollback( 7 );

		$this->assertIsArray( $r );
		$this->assertSame( 0, $r['reverted_posts'] );
	}

	public function test_alt_text_is_stored_as_plain_text(): void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\expect( 'update_post_meta' )
			->once()
			->with( self::ATT_ID, '_wp_attachment_image_alt', 'Team' )
			->andReturn( true );

		$r = $this->method->apply( array( 'post_id' => self::ATT_ID, 'suggested_value' => '<img src=x onerror=alert(1)>Team' ) );

		$this->assertSame( 'Team', $r['after']['value'], 'the stale guard of the rollback compares with what was stored' );
	}

	/**
	 * The page is saved without the kses filters, so an alt text must not be able
	 * to end the block comment it is written into.
	 */
	public function test_alt_text_cannot_leave_the_block_comment(): void {
		$rewrite = new \ReflectionMethod( $this->method, 'rewrite_alt_in_html' );
		$revert  = new \ReflectionMethod( $this->method, 'revert_alt_in_html' );
		$rewrite->setAccessible( true );
		$revert->setAccessible( true );
		$html = '<!-- wp:x/gallery {"items":[{"url":"' . self::IMG . '","alt":""}]} /-->';
		$alt  = 'A --> B & "C"';

		$count = 0;
		$out   = $rewrite->invokeArgs( $this->method, array( $html, self::IMG, $alt, &$count ) );

		$this->assertSame( 1, $count );
		$this->assertSame( 1, substr_count( $out, '-->' ) );
		preg_match( '/\{.*\}/', $out, $json );
		$this->assertSame( $alt, json_decode( $json[0], true )['items'][0]['alt'] );
		$this->assertSame( $html, $revert->invokeArgs( $this->method, array( $out, self::IMG, $alt, &$count ) ) );

		// A value written by plugin 2.20.1 and older can still be taken back.
		$old = str_replace( '"alt":""', '"alt":"A \"C\" & B"', $html );
		$this->assertSame( $html, $revert->invokeArgs( $this->method, array( $old, self::IMG, 'A "C" & B', &$count ) ) );
	}

	private const DIR = 'https://example.com/wp-content/uploads/2026/12/';

	/** The scanner reports an encoded address, the editor stores the letters. */
	public function test_apply_finds_the_page_of_an_image_with_a_non_latin_name(): void {
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'wp_update_post' )->justReturn( 100 );
		$row  = (object) array( 'ID' => 100, 'post_content' => '<img src="' . self::DIR . 'кухня.jpg" alt="">' );
		$wpdb = Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( fn( $s ) => $s );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $q, ...$likes ) => $likes );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( static function ( $likes ) use ( $row ) {
			foreach ( $likes as $like ) {
				if ( false !== strpos( $row->post_content, trim( $like, '%' ) ) ) {
					return array( $row );
				}
			}
			return array();
		} );
		$GLOBALS['wpdb'] = $wpdb;

		$r = $this->method->apply( array(
			'post_id'         => self::ATT_ID,
			'image_url'       => self::DIR . rawurlencode( 'кухня' ) . '.jpg',
			'suggested_value' => self::ALT,
		) );

		$this->assertSame( array( 100 => 1 ), $r['after']['post_rewrites'] ?? null );
	}

	/** @return array{0:string,1:int} The html after the fix and the number of rewrites. */
	private function rewrite( string $html, string $image_url ): array {
		$m = new \ReflectionMethod( $this->method, 'rewrite_alt_in_html' );
		$m->setAccessible( true );
		$count = 0;
		$out   = $m->invokeArgs( $this->method, array( $html, $image_url, self::ALT, &$count ) );
		return array( $out, $count );
	}

	/**
	 * A fix used to look for the file name anywhere in the address, so the fix for
	 * image.jpg also described image-1.jpg, and the one for team.jpg steam.jpg.
	 *
	 * @dataProvider other_images
	 */
	public function test_other_images_keep_their_empty_alt( string $image, string $other_url ): void {
		$tag  = '<img src="' . $other_url . '" alt="">';
		$json = '<!-- wp:x/gallery {"items":[{"id":2,"url":"' . $other_url . '","alt":""}]} /-->';

		$this->assertSame( array( $tag, 0 ), $this->rewrite( $tag, self::DIR . $image ) );
		$this->assertSame( array( $json, 0 ), $this->rewrite( $json, self::DIR . $image ) );
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function other_images(): array {
		return array(
			'numbered copy'             => array( 'image.jpg', self::DIR . 'image-1.jpg' ),
			'size of a numbered copy'   => array( 'image.jpg', self::DIR . 'image-1-300x200.jpg' ),
			'number with more digits'   => array( 'image-1.jpg', self::DIR . 'image-10.jpg' ),
			'name ends the same'        => array( 'team.jpg', self::DIR . 'steam.jpg' ),
			'name starts the same'      => array( 'team.jpg', self::DIR . 'team-berlin.jpg' ),
			'name is a folder'          => array( 'team.jpg', 'https://example.com/team/office.jpg' ),
			'name is in the query'      => array( 'team.jpg', self::DIR . 'office.jpg?ref=team.jpg' ),
			'same name, other month'    => array( 'image.jpg', 'https://example.com/wp-content/uploads/2025/01/image.jpg' ),
			'same name, other format'   => array( 'image.jpg', self::DIR . 'image.png' ),
		);
	}

	/**
	 * @dataProvider same_image
	 */
	public function test_every_variant_of_the_image_gets_the_alt( string $image_url, string $url ): void {
		list( $tag, $tags ) = $this->rewrite( '<img class="a" src="' . $url . '" alt="" width="9">', $image_url );
		$this->assertSame( 1, $tags );
		$this->assertSame( '<img class="a" src="' . $url . '" alt="' . self::ALT . '" width="9">', $tag );

		list( $json, $objects ) = $this->rewrite( '<!-- wp:uagb/image {"url":"' . $url . '","alt":""} /-->', $image_url );
		$this->assertSame( 1, $objects );
		$this->assertStringContainsString( '"alt":"' . self::ALT . '"', $json );
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function same_image(): array {
		return array(
			'the file itself'            => array( self::DIR . 'image.jpg', self::DIR . 'image.jpg' ),
			'a size'                     => array( self::DIR . 'image.jpg', self::DIR . 'image-300x200.jpg' ),
			'the original of a size'     => array( self::DIR . 'image-300x200.jpg', self::DIR . 'image.jpg' ),
			'another size'               => array( self::DIR . 'image-300x200.jpg', self::DIR . 'image-1024x683.jpg' ),
			'scaled on upload'           => array( self::DIR . 'image.jpg', self::DIR . 'image-scaled.jpg' ),
			'rotated on upload'          => array( self::DIR . 'image.jpg', self::DIR . 'image-rotated.jpg' ),
			'edited in the library'      => array( self::DIR . 'image.jpg', self::DIR . 'image-e1766850336123-300x200.jpg' ),
			'numbered copy, its size'    => array( self::DIR . 'image-1.jpg', self::DIR . 'image-1-300x200.jpg' ),
			'size of a capital .JPG'     => array( self::DIR . 'IMG_1.JPG', self::DIR . 'IMG_1-300x200.jpg' ),
			'version in the query'       => array( self::DIR . 'image.jpg', self::DIR . 'image.jpg?ver=2&amp;w=300' ),
			'relative address'           => array( self::DIR . 'image.jpg', '/wp-content/uploads/2026/12/image.jpg' ),
			'image CDN'                  => array( self::DIR . 'image.jpg', 'https://i0.wp.com/example.com/wp-content/uploads/2026/12/image.jpg?w=300' ),
			'encoded vs. plain letters'  => array( self::DIR . '%D0%BA%D1%96%D1%82.jpg', self::DIR . 'кіт.jpg' ),
		);
	}

	/** Each fix of a "fix them all" run must leave the other images to their own fix. */
	public function test_a_run_over_similar_names_gives_each_image_its_own_alt(): void {
		$m = new \ReflectionMethod( $this->method, 'rewrite_alt_in_html' );
		$m->setAccessible( true );
		$html = '';
		foreach ( array( 'image.jpg', 'image-1.jpg', 'image-2.jpg' ) as $file ) {
			$html .= '<img src="' . self::DIR . $file . '" alt="">';
		}

		foreach ( array( 'image.jpg' => 'Kitchen', 'image-1.jpg' => 'Bathroom', 'image-2.jpg' => 'Garden' ) as $file => $alt ) {
			$count = 0;
			$html  = $m->invokeArgs( $this->method, array( $html, self::DIR . $file, $alt, &$count ) );
			$this->assertSame( 1, $count, $file );
		}

		preg_match_all( '/alt="([^"]*)"/', $html, $alts );
		$this->assertSame( array( 'Kitchen', 'Bathroom', 'Garden' ), $alts[1] );
	}

	/** The library object of a gallery item: own url, sizes, and a type icon. */
	public function test_block_json_follows_the_objects_own_image(): void {
		$item = static fn ( string $name ) => '{"alt":"","icon":"https://example.com/wp-includes/images/media/default.png","sizes":{"medium":{"url":"' . self::DIR . $name . '-300x200.jpg"}},"url":"' . self::DIR . $name . '.jpg"}';
		$html = '<!-- wp:uagb/image-gallery {"alt":"","mediaGallery":[' . $item( 'image' ) . ',' . $item( 'image-1' ) . ']} /-->';

		list( $out, $count ) = $this->rewrite( $html, self::DIR . 'image.jpg' );

		$this->assertSame( 1, $count );
		preg_match( '/\{.*\}/', $out, $json );
		$attrs = json_decode( $json[0], true );
		$this->assertSame( self::ALT, $attrs['mediaGallery'][0]['alt'] );
		$this->assertSame( '', $attrs['mediaGallery'][1]['alt'] );
		$this->assertSame( '', $attrs['alt'], 'the gallery holds other images too' );
	}

	/** An object without its own url is recognised by the images inside it. */
	public function test_block_json_image_known_only_by_its_sizes(): void {
		$html = '<!-- wp:x/y {"alt":"","sizes":{"thumbnail":{"url":"' . self::DIR . 'image-150x150.jpg"},"full":{"url":"' . self::DIR . 'image.jpg"}}} /-->';

		$this->assertSame( 1, $this->rewrite( $html, self::DIR . 'image.jpg' )[1] );
		$this->assertSame( 0, $this->rewrite( $html, self::DIR . 'image-1.jpg' )[1] );
	}

	public function test_only_the_alt_attribute_of_the_tag_changes(): void {
		list( $out, $count ) = $this->rewrite( "<img data-alt=\"\" alt='' src='" . self::DIR . "image.jpg'>", self::DIR . 'image.jpg' );

		$this->assertSame( 1, $count );
		$this->assertSame( "<img data-alt=\"\" alt='" . self::ALT . "' src='" . self::DIR . "image.jpg'>", $out );
		$written = '<img src="' . self::DIR . 'image.jpg" alt="Editor text">';
		$this->assertSame( array( $written, 0 ), $this->rewrite( $written, self::DIR . 'image.jpg' ) );
	}

	/** What the rollback leaves of a page where two images carry the same alt text. */
	private function content_after_rollback( array $after_state ): string {
		$this->history->shouldReceive( 'get' )->with( 7 )->andReturn( array(
			'method'       => 'image_alt',
			'params'       => array( 'image_url' => self::DIR . 'image.jpg', 'suggested_value' => self::ALT ),
			'target_id'    => self::ATT_ID,
			'before_state' => array( 'value' => '' ),
			'after_state'  => $after_state,
		) );
		Functions\when( 'get_post_meta' )->justReturn( self::ALT );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( (object) array(
			'ID'           => 100,
			'post_content' => '<img src="' . self::DIR . 'image.jpg" alt="' . self::ALT . '"><img src="' . self::DIR . 'image-1.jpg" alt="' . self::ALT . '">',
		) );
		$written = '';
		Functions\when( 'wp_update_post' )->alias( static function ( $u ) use ( &$written ) {
			$written = stripslashes( $u['post_content'] );
			return 100;
		} );
		$this->method->rollback( 7 );
		return $written;
	}

	public function test_rollback_leaves_the_same_alt_on_another_image(): void {
		$after = array( 'value' => self::ALT, 'post_rewrites' => array( '100' => 1 ), 'exact_image' => true );

		$this->assertSame(
			'<img src="' . self::DIR . 'image.jpg" alt=""><img src="' . self::DIR . 'image-1.jpg" alt="' . self::ALT . '">',
			$this->content_after_rollback( $after )
		);
	}

	/** Plugin 2.20.2 and older wrote the alt to image-1.jpg too; undo takes all of it back. */
	public function test_rollback_of_an_old_fix_also_clears_the_images_it_hit_by_mistake(): void {
		$after = array( 'value' => self::ALT, 'post_rewrites' => array( '100' => 2 ) );

		$this->assertSame(
			'<img src="' . self::DIR . 'image.jpg" alt=""><img src="' . self::DIR . 'image-1.jpg" alt="">',
			$this->content_after_rollback( $after )
		);
	}
}
