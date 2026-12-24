<?php
namespace Seonix\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Seonix_Image_Loading;

/**
 * Why: Seonix sends in-body images with loading="lazy", the publish route stores
 * a canonical image block without it, and WordPress does not lazy-load the first
 * three images of a page. The pictures of a normal article were never lazy.
 */
final class ImageLoadingTest extends TestCase {

	private const IMPORTED = 10;
	private const OWN      = 20;

	private bool $lazy_enabled = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->lazy_enabled = true;
		Functions\when( 'wp_lazy_loading_enabled' )->alias( fn () => $this->lazy_enabled );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( $id, $key ) => self::IMPORTED === $id && '_seonix_source_url' === $key
				? 'https://api.example.test/api/uploads/p/a.webp'
				: ''
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function filter( string $image, int $attachment_id = self::IMPORTED ): string {
		return ( new Seonix_Image_Loading() )->filter_image_tag( $image, 'the_content', $attachment_id );
	}

	/** WordPress before 6.3 does not mark the first-screen image. */
	public function test_older_wordpress_keeps_its_own_rule(): void {
		if ( function_exists( 'wp_get_loading_optimization_attributes' ) ) {
			$this->markTestSkipped( 'The function is already defined in this process.' );
		}
		( new Seonix_Image_Loading() )->register();
		$this->assertFalse( has_filter( 'wp_content_img_tag', 'Seonix_Image_Loading->filter_image_tag()' ) );
	}

	public function test_registers_on_the_rendered_image_tag(): void {
		Functions\when( 'wp_get_loading_optimization_attributes' )->justReturn( array() );
		( new Seonix_Image_Loading() )->register();
		$this->assertNotFalse( has_filter( 'wp_content_img_tag', 'Seonix_Image_Loading->filter_image_tag()' ) );
	}

	public function test_imported_article_image_becomes_lazy(): void {
		$this->assertSame(
			'<img loading="lazy" decoding="async" width="1000" height="563" src="https://example.test/a.webp" alt="A pier" class="wp-image-10"/>',
			$this->filter( '<img decoding="async" width="1000" height="563" src="https://example.test/a.webp" alt="A pier" class="wp-image-10"/>' )
		);
	}

	/**
	 * @dataProvider untouched
	 */
	public function test_left_alone( string $image, int $attachment_id ): void {
		$this->assertSame( $image, $this->filter( $image, $attachment_id ) );
	}

	public static function untouched(): array {
		return array(
			'already lazy'                 => array( '<img loading="lazy" width="10" height="10" src="a.webp">', self::IMPORTED ),
			'eager on purpose'             => array( '<img width="10" height="10" loading="eager" src="a.webp">', self::IMPORTED ),
			'first screen image'           => array( '<img fetchpriority="high" width="10" height="10" src="a.webp">', self::IMPORTED ),
			'no height, would shift text'  => array( '<img width="10" src="a.webp">', self::IMPORTED ),
			'no width, would shift text'   => array( '<img height="10" src="a.webp">', self::IMPORTED ),
			'the owner\'s own image'       => array( '<img width="10" height="10" src="a.webp">', self::OWN ),
			'not in the media library'     => array( '<img width="10" height="10" src="a.webp">', 0 ),
		);
	}

	public function test_site_with_lazy_loading_switched_off_is_left_alone(): void {
		$this->lazy_enabled = false;
		$image              = '<img width="10" height="10" src="a.webp">';
		$this->assertSame( $image, $this->filter( $image ) );
	}

	/** An alt or a file name that mentions the attribute is not the attribute. */
	public function test_attribute_names_inside_values_do_not_count(): void {
		$image = '<img width="10" height="10" src="a.webp" alt="A crew-loading ramp">';
		$this->assertStringStartsWith( '<img loading="lazy" ', $this->filter( $image ) );
	}
}
