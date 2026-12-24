<?php

namespace FlyWP\StaticSite;

/**
 * Accepts the comments that visitors send from the static copy of this site.
 *
 * - The static copy has no WordPress. A script in the copy sends its comments to this site, from the domain of the copy.
 * - The address is /index.php?flywp_comment=1. The browser asks before it sends the comment (preflight), and
 *   wp-comments-post.php refuses that question before it loads WordPress and this plugin.
 * - WordPress handles the comment as usual: the moderation, the spam check and the emails.
 * - Only a request with the origin of the copy (option flywp_static_url) and the script header is accepted.
 *   The script header makes a browser ask first, so a page on another domain cannot send it.
 *
 * @since 1.11.0
 */
class Comments {

    /**
     * Option with the URL of the static copy. The app sets it.
     */
    const URL_OPTION = 'flywp_static_url';

    /**
     * The full query string, because a web server that blocks comments compares it too.
     */
    const QUERY = 'flywp_comment=1';

    /**
     * Handle the current request when it is a comment of the static copy.
     *
     * @return void
     */
    public static function register_hooks() {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput -- compared with fixed values only.
        if ( ! isset( $_SERVER['QUERY_STRING'] ) || $_SERVER['QUERY_STRING'] !== self::QUERY ) {
            return;
        }

        $method     = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
        $origin     = isset( $_SERVER['HTTP_ORIGIN'] ) ? wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : '';
        $has_header = isset( $_SERVER['HTTP_X_FLYWP_STATIC'] );
        // phpcs:enable
        $static_url = rtrim( (string) get_option( self::URL_OPTION ), '/' );

        if ( ! self::is_static_origin( $origin, $static_url ) || ! ( $method === 'OPTIONS' || ( $method === 'POST' && $has_header ) ) ) {
            status_header( 403 );
            exit;
        }

        header( 'Access-Control-Allow-Origin: ' . $static_url );
        header( 'Vary: Origin', false );

        if ( $method === 'OPTIONS' ) {
            status_header( 204 );
            header( 'Access-Control-Allow-Methods: POST' );
            header( 'Access-Control-Allow-Headers: X-FlyWP-Static' );
            header( 'Access-Control-Max-Age: 600' );
            exit;
        }

        self::receive();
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
     * Handle this request as a request to wp-comments-post.php.
     *
     * WordPress sets $pagenow before it loads the plugins, and spam plugins read it or the address of the request.
     *
     * @return void
     */
    private static function receive() {
        $path = (string) wp_parse_url( site_url( '/wp-comments-post.php' ), PHP_URL_PATH );

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request is a comment.
        $GLOBALS['pagenow']     = 'wp-comments-post.php';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['SCRIPT_NAME'] = $path;
        $_SERVER['PHP_SELF']    = $path;

        // A visitor of the copy is never logged in, also when the browser has a cookie of this site.
        add_filter( 'determine_current_user', '__return_zero', PHP_INT_MAX );
        header_register_callback( [ self::class, 'on_send_headers' ] );

        add_action(
            'wp_loaded',
            function () {
                require ABSPATH . 'wp-comments-post.php';
            },
            PHP_INT_MAX
        );
    }

    /**
     * WordPress redirects the visitor after it accepted the comment. The script needs only the result.
     *
     * @return void
     */
    public static function on_send_headers() {
        foreach ( headers_list() as $header ) {
            if ( stripos( $header, 'Location:' ) === 0 ) {
                header_remove( 'Location' );
                status_header( 204 );
            }
        }
    }
}
