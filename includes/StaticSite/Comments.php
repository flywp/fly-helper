<?php

namespace FlyWP\StaticSite;

/**
 * Tells the static copy of this site what happened to a comment of a visitor.
 *
 * - The static copy has no WordPress. A script in the copy sends its comments to wp-comments-post.php of this site,
 *   from the domain of the copy.
 * - WordPress handles the comment as usual: the moderation, the spam check and the emails.
 * - A script of another domain cannot read the answer. Only the copy (option flywp_static_url) gets the CORS header.
 *
 * @since 1.11.0
 */
class Comments {

    /**
     * Option with the URL of the static copy. The app sets it.
     */
    const URL_OPTION = 'flywp_static_url';

    /**
     * Whether WordPress stored the comment.
     *
     * @var bool
     */
    private static $stored = false;

    /**
     * Prepare WordPress when the current request is a comment of the static copy.
     *
     * @return void
     */
    public static function register_hooks() {
        global $pagenow;

        $origin     = isset( $_SERVER['HTTP_ORIGIN'] ) ? wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a fixed value only.
        $static_url = rtrim( (string) get_option( self::URL_OPTION ), '/' );

        if ( $pagenow !== 'wp-comments-post.php' || ! self::is_static_origin( $origin, $static_url ) ) {
            return;
        }

        header( 'Access-Control-Allow-Origin: ' . $static_url );
        header( 'Vary: Origin', false );

        // A visitor of the copy is never logged in, also when the browser has a cookie of this site.
        add_filter( 'determine_current_user', '__return_zero', PHP_INT_MAX );
        add_action( 'comment_post', [ self::class, 'on_stored' ] );
        header_register_callback( [ self::class, 'on_send_headers' ] );

        self::hide_fields();
    }

    /**
     * Whether an Origin header is the origin of the static copy.
     *
     * @param string $origin     Origin header.
     * @param string $static_url URL of the static copy.
     *
     * @return bool
     */
    public static function is_static_origin( $origin, $static_url ) {
        return $static_url !== '' && strtolower( $origin ) === strtolower( rtrim( $static_url, '/' ) );
    }

    /**
     * Hide the fields until WordPress is ready to read the comment.
     *
     * The password protection of a site lets this request through. Without this, it would also reach other forms of
     * the site, for example a login form of a theme.
     *
     * @return void
     */
    public static function hide_fields() {
        $fields = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checks the comment.

        $_POST    = [];
        $_REQUEST = [];

        add_action(
            'wp_loaded',
            function () use ( $fields ) {
                $_POST    = wp_slash( $fields );
                $_REQUEST = wp_slash( $fields );
            },
            PHP_INT_MAX
        );
    }

    /**
     * @return void
     */
    public static function on_stored() {
        self::$stored = true;
    }

    /**
     * WordPress redirects the visitor after it stored the comment. A script cannot read a redirect, so it gets 204.
     * Another redirect means that a plugin stopped the comment.
     *
     * @return void
     */
    public static function on_send_headers() {
        foreach ( headers_list() as $header ) {
            if ( stripos( $header, 'Location:' ) === 0 ) {
                header_remove( 'Location' );
                status_header( self::$stored ? 204 : 403 );
            }
        }
    }
}
