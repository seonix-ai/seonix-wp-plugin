<?php
/**
 * Lazy loading for the article images Seonix imported.
 *
 * Seonix sends every in-body image with loading="lazy", but the stored image
 * block cannot carry it: Gutenberg's image block does not write a `loading`
 * attribute, so markup that has one is reported as "unexpected or invalid
 * content" in the editor. The publish route therefore stores the canonical
 * block without it and leaves loading to WordPress. WordPress in turn skips
 * lazy loading for the first three images of a page, and an article usually has
 * a cover and two or three pictures, so none of them was ever lazy.
 *
 * The attribute is added back while the page is rendered. The stored post is
 * untouched, which also covers the articles published before this existed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seonix_Image_Loading {

	/** Attachment meta the publish route sets on every image it imports. */
	const SOURCE_META = '_seonix_source_url';

	/**
	 * Hook after WordPress has added its own size and loading attributes.
	 *
	 * WordPress names the first-screen image (fetchpriority="high") since 6.3.
	 * Older versions give no way to tell it apart, so they keep their own rule.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_get_loading_optimization_attributes' ) ) {
			return;
		}
		add_filter( 'wp_content_img_tag', array( $this, 'filter_image_tag' ), 10, 3 );
	}

	/**
	 * Mark an imported article image as lazy.
	 *
	 * Left alone:
	 * - an image that already says how it loads;
	 * - the image WordPress marked fetchpriority="high". It is the likely
	 *   largest element of the first screen (a theme that does not show the
	 *   cover), and a lazy one would load later, not sooner;
	 * - an image without width and height, which would shift the text when it
	 *   arrives. WordPress applies the same rule;
	 * - everything, when lazy loading is switched off for the site.
	 *
	 * @param string $image         Full <img> tag.
	 * @param string $context       Where the tag is rendered, e.g. the_content.
	 * @param int    $attachment_id Attachment ID, 0 when the image is not one.
	 * @return string
	 */
	public function filter_image_tag( $image, $context = '', $attachment_id = 0 ) {
		$attachment_id = (int) $attachment_id;
		if ( ! is_string( $image ) || $attachment_id <= 0 ) {
			return $image;
		}
		if ( preg_match( '/\sloading\s*=/i', $image ) || preg_match( '/\sfetchpriority\s*=\s*["\']?high/i', $image ) ) {
			return $image;
		}
		if ( ! preg_match( '/\swidth\s*=/i', $image ) || ! preg_match( '/\sheight\s*=/i', $image ) ) {
			return $image;
		}
		if ( ! wp_lazy_loading_enabled( 'img', (string) $context ) ) {
			return $image;
		}
		if ( '' === (string) get_post_meta( $attachment_id, self::SOURCE_META, true ) ) {
			return $image;
		}

		$lazy = preg_replace( '/^<img\b/i', '<img loading="lazy"', $image, 1 );

		return null === $lazy ? $image : $lazy;
	}
}
