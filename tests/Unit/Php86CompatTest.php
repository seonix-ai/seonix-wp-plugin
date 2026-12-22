<?php
namespace Seonix\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PHP 8.6 deprecates class constants named "namespace". The notice fires at
 * compile time, so one such constant logs a line on every page load.
 */
final class Php86CompatTest extends TestCase {

	public function test_no_class_constant_is_named_namespace(): void {
		$root  = dirname( __DIR__, 2 );
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS )
		);
		$found = array();
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension()
				&& preg_match( '/\bconst\s+namespace\b/i', (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}
		$this->assertSame( array(), $found );
	}
}
