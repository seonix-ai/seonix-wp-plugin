<?php
namespace Seonix\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Seonix_Fix_Image_Alt;
use Seonix_SEO_Fix_Controller;
use Seonix_SEO_Fix_History;
use Seonix_SEO_Fix_Registry;
use WP_Error;
use WP_REST_Request;

/**
 * An image alt fix finds the attachment twice: Seonix first asks for the image
 * behind an address (to write the text), then sends the fix. Both must know the
 * attachment from every address a page can show it under.
 */
final class AttachmentLookupTest extends TestCase {

	private const DIR = 'https://example.com/wp-content/uploads/2026/12/';

	/** Attached files of the library, as WordPress stores them. */
	private const LIBRARY = array(
		self::DIR . 'small.jpg'       => 1,
		self::DIR . 'phone-scaled.jpg' => 2,
		self::DIR . 'turned-rotated.jpg' => 3,
		self::DIR . 'кухня-scaled.jpg' => 4,
		self::DIR . 'phone-1-scaled.jpg' => 5,
		'http://localhost:8080/wp-content/uploads/dev.jpg' => 6,
	);

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'attachment_url_to_postid' )->alias( static fn ( $url ) => self::LIBRARY[ $url ] ?? 0 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_get_attachment_url' )->alias( static fn ( $id ) => (string) array_search( $id, self::LIBRARY, true ) );
		Functions\when( 'get_post' )->alias( static fn ( $id ) => (object) array( 'ID' => $id, 'post_type' => 'attachment', 'post_parent' => 0 ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/** @return array<string,array{0:string,1:int}> */
	public static function addresses(): array {
		return array(
			'the attached file'                    => array( self::DIR . 'small.jpg', 1 ),
			'a size'                               => array( self::DIR . 'small-300x200.jpg', 1 ),
			'with a version'                       => array( self::DIR . 'small-300x200.jpg?ver=2', 1 ),
			'without a scheme'                     => array( '//example.com/wp-content/uploads/2026/12/small-300x200.jpg', 1 ),
			'large photo, the attached file'       => array( self::DIR . 'phone-scaled.jpg', 2 ),
			'large photo, a size'                  => array( self::DIR . 'phone-1024x768.jpg', 2 ),
			'large photo, the original upload'     => array( self::DIR . 'phone.jpg', 2 ),
			'large photo, a size of the scaled'    => array( self::DIR . 'phone-scaled-300x225.jpg', 2 ),
			'numbered copy of a large photo'       => array( self::DIR . 'phone-1-300x225.jpg', 5 ),
			'rotated on upload, a size'            => array( self::DIR . 'turned-300x200.jpg', 3 ),
			'large photo with an encoded name'     => array( self::DIR . rawurlencode( 'кухня' ) . '-300x200.jpg', 4 ),
			'site on a port'                       => array( 'http://localhost:8080/wp-content/uploads/dev-300x200.jpg', 6 ),
		);
	}

	/** @dataProvider addresses */
	public function test_the_image_behind_an_address_is_found_for_the_text( string $url, int $id ): void {
		$controller = new Seonix_SEO_Fix_Controller( new Seonix_SEO_Fix_Registry(), Mockery::mock( Seonix_SEO_Fix_History::class ) );

		$response = $controller->handle_attachment_by_url( new WP_REST_Request( array( 'url' => $url ) ) );

		$this->assertNotInstanceOf( WP_Error::class, $response );
		$this->assertSame( array_search( $id, self::LIBRARY, true ), $response->get_data()['url'] );
	}

	/** @dataProvider addresses */
	public function test_the_fix_writes_to_the_same_image( string $url, int $id ): void {
		$written = array();
		Functions\when( 'update_post_meta' )->alias( static function ( $post_id, $key, $value ) use ( &$written ) {
			$written = array( $post_id, $key, $value );
			return true;
		} );
		$method = new Seonix_Fix_Image_Alt( Mockery::mock( Seonix_SEO_Fix_History::class ) );

		$method->apply( array( 'image_url' => $url, 'suggested_value' => 'Bright kitchen' ) );

		$this->assertSame( array( $id, '_wp_attachment_image_alt', 'Bright kitchen' ), $written );
	}

	/** @dataProvider unknown_addresses */
	public function test_an_address_outside_the_library_is_not_found( string $url ): void {
		$controller = new Seonix_SEO_Fix_Controller( new Seonix_SEO_Fix_Registry(), Mockery::mock( Seonix_SEO_Fix_History::class ) );
		$method     = new Seonix_Fix_Image_Alt( Mockery::mock( Seonix_SEO_Fix_History::class ) );

		foreach ( array(
			$controller->handle_attachment_by_url( new WP_REST_Request( array( 'url' => $url ) ) ),
			$method->apply( array( 'image_url' => $url, 'suggested_value' => 'Bright kitchen' ) ),
		) as $result ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'attachment_not_found', $result->get_error_code() );
		}
	}

	/** @return array<string,array{0:string}> */
	public static function unknown_addresses(): array {
		return array(
			'another numbered copy' => array( self::DIR . 'phone-2-300x225.jpg' ),
			'similar name'          => array( self::DIR . 'telephone-300x225.jpg' ),
			'another folder'        => array( 'https://example.com/wp-content/uploads/2025/01/phone-300x225.jpg' ),
		);
	}

	/** The seo-fix classes call it, so seonix.php has to load it before them. */
	public function test_the_lookup_is_loaded_by_the_bootstrap(): void {
		$this->assertStringContainsString(
			"require_once SEONIX_DIR . 'includes/seo-fix/class-seonix-attachment-lookup.php';",
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/seonix.php' )
		);
	}
}
