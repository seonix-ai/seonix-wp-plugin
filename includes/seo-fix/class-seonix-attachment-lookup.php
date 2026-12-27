<?php
/**
 * Finds the media library item behind an image address.
 *
 * Pages show an upload under several addresses, and the library knows one of
 * them. attachment_url_to_postid() compares with that one only, so the other
 * addresses have to be traced back to it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Seonix_Attachment_Lookup {

	/**
	 * What is tried, strictest first:
	 *   - the address as it is, then with decoded letters: file names in Cyrillic
	 *     arrive URL-encoded and are stored decoded;
	 *   - the file a size ("-300x200") was made from;
	 *   - "-scaled" and "-rotated": for a photo over 2560 px, or one the camera
	 *     stored sideways, WordPress attaches a copy with this suffix, while the
	 *     sizes keep the plain name (photo-300x200.jpg of photo-scaled.jpg).
	 *
	 * @param string $url Image address, as found on a page.
	 * @return int Attachment id, 0 when the image is not in the library.
	 */
	public static function id_by_url( string $url ): int {
		// "//host/…": core matches any scheme, but needs one.
		$url       = (string) preg_replace( array( '~[?#].*$~s', '~^//~' ), array( '', 'https://' ), $url );
		$given     = array( $url, rawurldecode( $url ) );
		$originals = (array) preg_replace( '~-\d+x\d+(\.[^./]+)$~', '$1', $given );
		$addresses = array_merge(
			$given,
			$originals,
			(array) preg_replace( '~(\.[^./]+)$~', '-scaled$1', $originals ),
			(array) preg_replace( '~(\.[^./]+)$~', '-rotated$1', $originals )
		);

		foreach ( array_unique( array_filter( $addresses ) ) as $address ) {
			$id = (int) attachment_url_to_postid( $address );
			if ( $id > 0 ) {
				return $id;
			}
		}
		return 0;
	}
}
