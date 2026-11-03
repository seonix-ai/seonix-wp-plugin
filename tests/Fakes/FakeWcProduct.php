<?php
/**
 * Minimal WC_Product stand-in for the WooCommerce product routes.
 *
 * Global class name on purpose: production code checks is_a( $p, 'WC_Product' ).
 * Defining WC_Product does NOT make the suite think WooCommerce is active —
 * that check is class_exists( 'WooCommerce' ), which stays undefined, and the
 * product routes take an injected "is active" callable in tests.
 *
 * Getters return the seeded props; setters record every call in $calls so a
 * test can prove exactly which fields an update touched, and save() counts.
 */

if ( ! class_exists( 'WC_Product' ) ) {
	class WC_Product {
		/** @var array<string,mixed> */
		public array $props = array(
			'id'                => 0,
			'description'       => '',
			'short_description' => '',
			'sku'               => '',
			'price'             => '',
			'regular_price'     => '',
			'sale_price'        => '',
			'stock_status'      => 'instock',
			'type'              => 'simple',
			'image_id'          => 0,
			'gallery_image_ids' => array(),
			'status'            => 'publish',
		);

		/** Setter calls in order: [method, value]. @var array<int,array{0:string,1:mixed}> */
		public array $calls = array();

		public int $save_calls = 0;

		/** When set, save() throws it. */
		public ?\Throwable $save_throws = null;

		/** @param array<string,mixed> $props */
		public function __construct( array $props = array() ) {
			$this->props = array_merge( $this->props, $props );
		}

		public function get_id() { return $this->props['id']; }
		public function get_description( $context = 'view' ) { return $this->props['description']; }
		public function get_short_description( $context = 'view' ) { return $this->props['short_description']; }
		public function get_sku( $context = 'view' ) { return $this->props['sku']; }
		public function get_price( $context = 'view' ) { return $this->props['price']; }
		public function get_regular_price( $context = 'view' ) { return $this->props['regular_price']; }
		public function get_sale_price( $context = 'view' ) { return $this->props['sale_price']; }
		public function get_stock_status( $context = 'view' ) { return $this->props['stock_status']; }
		public function get_type() { return $this->props['type']; }
		public function get_image_id( $context = 'view' ) { return $this->props['image_id']; }
		public function get_gallery_image_ids( $context = 'view' ) { return $this->props['gallery_image_ids']; }
		public function get_status( $context = 'view' ) { return $this->props['status']; }

		public function set_description( $value ): void {
			$this->calls[]              = array( 'set_description', $value );
			$this->props['description'] = $value;
		}

		public function set_short_description( $value ): void {
			$this->calls[]                    = array( 'set_short_description', $value );
			$this->props['short_description'] = $value;
		}

		public function set_status( $value ): void {
			$this->calls[]         = array( 'set_status', $value );
			$this->props['status'] = $value;
		}

		public function save() {
			++$this->save_calls;
			if ( null !== $this->save_throws ) {
				throw $this->save_throws;
			}
			return $this->props['id'];
		}
	}
}
