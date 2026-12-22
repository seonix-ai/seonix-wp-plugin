<?php
namespace Seonix\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Seonix_Sync;

/**
 * Covers Seonix_Sync::collect_all_content() paging.
 *
 * Why: the weekly push used to load every page, post and product in one query
 * (posts_per_page -1). On a store with tens of thousands of products that ran
 * out of PHP memory or time. Content is now read in batches of COLLECT_BATCH.
 */
final class SyncCollectBatchTest extends TestCase {

	/** @var array<int,array<string,mixed>> Captured get_posts() arguments. */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->queries = array();
		Functions\when( 'get_permalink' )->alias( static fn ( $id ) => "https://shop.test/?p=$id" );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** Fake get_posts() that serves $total posts of each type in pages. */
	private function serve( int $total ): void {
		Functions\when( 'get_posts' )->alias( function ( array $args ) use ( $total ) {
			$this->queries[] = $args;
			$per   = (int) $args['posts_per_page'];
			$start = ( (int) $args['paged'] - 1 ) * $per;
			$posts = array();
			for ( $i = $start; $i < min( $total, $start + $per ); $i++ ) {
				$posts[] = (object) array(
					'ID'                => $i + 1,
					'post_title'        => "{$args['post_type']} $i",
					'post_name'         => "{$args['post_type']}-$i",
					'post_status'       => 'publish',
					'post_modified_gmt' => '2026-11-03 10:00:00',
				);
			}
			return $posts;
		} );
	}

	public function test_reads_in_batches_and_keeps_every_item(): void {
		$this->serve( Seonix_Sync::COLLECT_BATCH * 2 + 3 );

		$items = ( new Seonix_Sync() )->collect_all_content();

		$pages = array_filter( $items, static fn ( $i ) => 'page' === $i['content_type'] );
		$this->assertCount( Seonix_Sync::COLLECT_BATCH * 2 + 3, $pages );

		foreach ( $this->queries as $args ) {
			$this->assertSame( Seonix_Sync::COLLECT_BATCH, $args['posts_per_page'] );
			$this->assertTrue( $args['no_found_rows'] );
			$this->assertFalse( $args['update_post_meta_cache'] );
			// Equal titles or dates must not shuffle rows between batches.
			$this->assertSame( 'ID', array_keys( $args['orderby'] )[1] );
		}
		// Pages: 3 batches (the last one short stops the loop); posts: the same.
		$page_queries = array_filter( $this->queries, static fn ( $a ) => 'page' === $a['post_type'] );
		$this->assertCount( 3, $page_queries );
	}

	public function test_exact_multiple_stops_on_the_empty_page(): void {
		$this->serve( Seonix_Sync::COLLECT_BATCH );

		( new Seonix_Sync() )->collect_all_content();

		$page_queries = array_values( array_filter( $this->queries, static fn ( $a ) => 'page' === $a['post_type'] ) );
		$this->assertCount( 2, $page_queries );
		$this->assertSame( 2, $page_queries[1]['paged'] );
	}

	public function test_items_keep_the_pushed_shape(): void {
		$this->serve( 1 );

		$items = ( new Seonix_Sync() )->collect_all_content();

		$this->assertSame(
			array(
				'wp_id'        => 1,
				'content_type' => 'page',
				'title'        => 'page 0',
				'slug'         => 'page-0',
				'url'          => 'https://shop.test/?p=1',
				'status'       => 'publish',
				'updated_at'   => '2026-11-03T10:00:00+00:00',
			),
			$items[0]
		);
	}
}
