<?php
namespace Seonix\Tests\Support;

use Brain\Monkey\Functions;
use WP_Post;

/**
 * An in-memory wp_posts with the part of wp_update_post() that matters for page
 * content: the stored row is merged in slashed, EVERY text column runs through
 * the save filters of a request without a user (kses), `wp_insert_post_data`
 * runs after them, the result is unslashed and stored, and a revision is made
 * the same way.
 */
trait PostStore {

	/** @var array<int,WP_Post> */
	protected array $rows = array();

	/** Revisions in the order they were made. @var array<int,array<string,mixed>> */
	protected array $revisions = array();

	/** @var array<string,array<int,callable>> */
	protected array $filters = array();

	/** Runs after a row was stored, like a save_post listener. @var callable|null */
	protected $on_save = null;

	protected function boot_post_store(): void {
		Functions\when( 'get_post' )->alias(
			fn ( $id ) => isset( $this->rows[ (int) $id ] ) ? clone $this->rows[ (int) $id ] : null
		);
		Functions\when( 'add_filter' )->alias(
			function ( $hook, $callback ) {
				$this->filters[ $hook ][] = $callback;
				return true;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			function ( $hook, $callback ) {
				$this->filters[ $hook ] = array_values( array_filter(
					$this->filters[ $hook ] ?? array(),
					static fn ( $registered ) => $registered !== $callback
				) );
				return true;
			}
		);
		Functions\when( 'wp_update_post' )->alias( fn ( $postarr, $wp_error = false ) => $this->save_post( $postarr ) );
		Functions\when( 'wp_kses_post' )->alias( static fn ( $html ) => self::kses( (string) $html ) );
	}

	protected function put_post( int $id, string $content, array $fields = array() ): void {
		$this->rows[ $id ] = new WP_Post( array_merge(
			array(
				'ID'                => $id,
				'post_content'      => $content,
				'post_modified'     => '2025-03-10 09:00:00',
				'post_modified_gmt' => '2025-03-10 08:00:00',
			),
			$fields
		) );
	}

	/** Tags the 'post' kses list does not know. Like kses, the text inside stays. */
	protected static function kses( string $html ): string {
		return (string) preg_replace( '#</?(script|style|iframe|form|input|select|option|embed|noscript|svg|path)\b[^>]*>#i', '', $html );
	}

	private function save_post( array $postarr ): int {
		$id = (int) $postarr['ID'];
		if ( ! isset( $this->rows[ $id ] ) ) {
			return 0;
		}
		$row  = wp_slash( get_object_vars( $this->rows[ $id ] ) );
		$data = $this->filter_data( array_merge( $row, $postarr ) );

		$this->rows[ $id ] = new WP_Post( array_merge( get_object_vars( $this->rows[ $id ] ), $data, array( 'ID' => $id ) ) );

		$revision                = wp_slash( get_object_vars( $this->rows[ $id ] ) );
		$revision['post_type']   = 'revision';
		$revision['post_parent'] = $id;
		unset( $revision['ID'] );
		$this->revisions[] = $this->filter_data( $revision );

		if ( $this->on_save ) {
			$listener      = $this->on_save;
			$this->on_save = null; // once, a listener may save again.
			$listener( $id );
		}
		return $id;
	}

	private function filter_data( array $raw ): array {
		$data = $raw;
		unset( $data['ID'], $data['meta_input'] );
		foreach ( array( 'post_title', 'post_content', 'post_excerpt', 'post_content_filtered' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = wp_slash( self::kses( wp_unslash( $data[ $field ] ) ) );
			}
		}
		$data['post_modified']     = '2026-12-24 12:00:00';
		$data['post_modified_gmt'] = '2026-12-24 11:00:00';
		foreach ( $this->filters['wp_insert_post_data'] ?? array() as $callback ) {
			$data = $callback( $data, $raw, $raw, isset( $raw['ID'] ) );
		}
		return wp_unslash( $data );
	}
}
