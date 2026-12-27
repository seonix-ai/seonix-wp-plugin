<?php
/**
 * Minimal stand-ins for the WP REST classes our controllers depend on.
 *
 * Just enough surface for unit tests to wire request/response objects without
 * pulling in WordPress. Real WP loads its own definitions long before any of
 * our code runs in production, so these stubs are test-only.
 */

if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request implements ArrayAccess {
        private array $params;
        private array $headers;

        public function __construct( array $params = array(), array $headers = array() ) {
            $this->params  = $params;
            $this->headers = $headers;
        }

        public function get_param( string $key ) {
            return $this->params[ $key ] ?? null;
        }

        public function set_param( string $key, $value ): void {
            $this->params[ $key ] = $value;
        }

        public function get_json_params(): array {
            return $this->params;
        }

        public function get_header( string $name ) {
            return $this->headers[ strtolower( $name ) ] ?? '';
        }

        // The real class reads $request['id'] like get_param( 'id' ).
        public function offsetExists( $offset ): bool {
            return isset( $this->params[ $offset ] );
        }

        #[\ReturnTypeWillChange]
        public function offsetGet( $offset ) {
            return $this->get_param( $offset );
        }

        public function offsetSet( $offset, $value ): void {
            $this->params[ $offset ] = $value;
        }

        public function offsetUnset( $offset ): void {
            unset( $this->params[ $offset ] );
        }
    }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        private int $status;

        public function __construct( $data = null, int $status = 200 ) {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data() {
            return $this->data;
        }

        public function get_status(): int {
            return $this->status;
        }
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public string $code;
        public string $message;
        public array $data;

        public function __construct( string $code = '', string $message = '', $data = array() ) {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = is_array( $data ) ? $data : array();
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
        return $thing instanceof WP_Error;
    }
}

/**
 * WP_Post stand-in.
 *
 * Only the fields our code reads. Production code type-checks with
 * `instanceof WP_Post` (get_post() returns null for a missing id), so without
 * this class those checks are silently false in tests and every guarded branch
 * looks dead — a test would "pass" while exercising nothing.
 */
if ( ! class_exists( 'WP_Post' ) ) {
    class WP_Post {
        public int $ID = 0;
        public string $post_name = '';
        public string $post_title = '';
        public string $post_status = 'publish';
        public string $post_content = '';
        public string $post_excerpt = '';
        public string $post_content_filtered = '';
        public string $post_password = '';
        public string $post_modified = '';
        public string $post_modified_gmt = '';
        // Needed by the redirect watcher, which decides from the type whether a
        // URL was ever public and from the parent where a trashed child should
        // point. Declared (not dynamic) so PHP 8.2 doesn't deprecate them.
        public string $post_type = 'post';
        public int $post_parent = 0;

        /**
         * @param array<string,mixed> $fields Field values to seed.
         */
        public function __construct( array $fields = array() ) {
            foreach ( $fields as $key => $value ) {
                if ( property_exists( $this, $key ) ) {
                    $this->$key = $value;
                }
            }
        }
    }
}

/**
 * WP_Query stub for the inventory route.
 *
 * The real class runs a database query in its constructor; here the rows are
 * seeded by the test through the static queue and the constructor just records
 * the args it was given, so a test can assert BOTH what came back and how it
 * was asked for (post types, status, ordering, and the cache flags that keep an
 * inventory of a few thousand rows from turning into a per-row meta lookup).
 */
if ( ! class_exists( 'WP_Query' ) ) {
    class WP_Query {
        /** Rows the next instance returns. @var array<int,object> */
        public static array $next_posts = array();

        /** Value the next instance reports as max_num_pages. */
        public static int $next_max_num_pages = 1;

        /** Args every instance was constructed with, in order. @var array<int,array> */
        public static array $calls = array();

        /** @var array<int,object> */
        public array $posts = array();

        public int $max_num_pages = 1;

        /** @param array<string,mixed> $args */
        public function __construct( array $args = array() ) {
            self::$calls[]       = $args;
            $this->posts         = self::$next_posts;
            $this->max_num_pages = self::$next_max_num_pages;
        }

        /** Reset between tests — static state must not leak across cases. */
        public static function reset(): void {
            self::$next_posts         = array();
            self::$next_max_num_pages = 1;
            self::$calls              = array();
        }
    }
}
