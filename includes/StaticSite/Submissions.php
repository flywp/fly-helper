<?php

namespace FlyWP\StaticSite;

/**
 * Accepts the form submissions that visitors send from the static copy of this site.
 *
 * - The static copy has no WordPress. A script in the copy sends its forms to this site, from the domain of the copy.
 * - WordPress and the form plugin handle the submission as usual. This class only changes what a request from
 *   another domain needs: the CORS headers, the links in the answer, redirects and old nonces.
 * - Only a request with the origin of the copy (option flywp_static_url) and the script header is accepted.
 *   The script header makes a browser ask first (preflight), so a page on another domain cannot send it.
 *
 * @since 1.11.0
 */
class Submissions {

    /**
     * Option with the URL of the static copy. The app sets it.
     */
    const URL_OPTION = 'flywp_static_url';

    /**
     * Request header of the script: "form" for a form that reloads the page, "ajax" for a background request.
     */
    const HEADER = 'HTTP_X_FLYWP_STATIC';

    /**
     * Response header with the target of a redirect. A script cannot read the target of a real redirect.
     */
    const LOCATION_HEADER = 'X-FlyWP-Location';

    /**
     * Query string of a comment. The script sends it to the home page.
     */
    const COMMENT_QUERY = 'flywp_comment=1';

    /**
     * How old a nonce of the copy can be.
     */
    const NONCE_MAX_AGE = 31536000;

    /**
     * URL of the static copy, without trailing slash.
     *
     * @var string
     */
    private $static_url;

    /**
     * URL of this site, without trailing slash.
     *
     * @var string
     */
    private $home_url;

    /**
     * Strings in the request that look like a nonce.
     *
     * @var string[]|null
     */
    private $nonces = null;

    /**
     * Nonce life by action.
     *
     * @var array<string, int|float>
     */
    private $nonce_lives = [];

    /**
     * Action of the nonce that WordPress checks now.
     *
     * @var string|int|null
     */
    private $nonce_action = null;

    /**
     * @param string $static_url URL of the static copy.
     * @param string $home_url   URL of this site.
     */
    public function __construct( $static_url, $home_url ) {
        $this->static_url = rtrim( $static_url, '/' );
        $this->home_url   = rtrim( $home_url, '/' );
    }

    /**
     * Handle the current request when the script of the static copy sent it.
     *
     * @return void
     */
    public static function register_hooks() {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput -- compared with fixed values only.
        $origin    = isset( $_SERVER['HTTP_ORIGIN'] ) ? wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : '';
        $preflight = isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS';
        $asked     = isset( $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ) ? wp_unslash( $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ) : '';
        $sent      = isset( $_SERVER[ self::HEADER ] );
        // phpcs:enable

        if ( ! $sent && ! ( $preflight && self::asks_for_script_header( $asked ) ) ) {
            return;
        }

        $static_url = (string) get_option( self::URL_OPTION );

        if ( ! self::is_static_origin( $origin, $static_url ) || self::reads_with_post() ) {
            status_header( 403 );
            exit;
        }

        $submissions = new self( $static_url, home_url() );

        if ( $preflight ) {
            $submissions->answer_preflight( $asked );
        }

        $submissions->start();
    }

    /**
     * Whether a preflight request asks for the header of the script.
     *
     * @param string $asked Access-Control-Request-Headers value.
     *
     * @return bool
     */
    public static function asks_for_script_header( $asked ) {
        return in_array( 'x-flywp-static', array_map( 'trim', explode( ',', strtolower( $asked ) ) ), true );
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
     * Whether the REST API would handle this request as a read. The password protection of a site lets the requests
     * of the copy through, but only to send forms.
     *
     * @return bool
     */
    public static function reads_with_post() {
        // phpcs:disable WordPress.Security -- compared with fixed values only.
        $methods = [
            isset( $_GET['_method'] ) ? $_GET['_method'] : '',
            isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] : '',
        ];
        // phpcs:enable

        foreach ( $methods as $method ) {
            if ( ! is_string( $method ) || in_array( strtoupper( trim( $method ) ), [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell the browser that the script can send its request.
     *
     * @param string $asked Access-Control-Request-Headers value.
     *
     * @return void
     */
    private function answer_preflight( $asked ) {
        status_header( 204 );
        $this->send_cors_headers();
        header( 'Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE' );
        header( 'Access-Control-Allow-Headers: ' . preg_replace( '/[^A-Za-z0-9, _-]/', '', $asked ) );
        header( 'Access-Control-Max-Age: 600' );
        exit;
    }

    /**
     * Prepare WordPress for the submission.
     *
     * @return void
     */
    private function start() {
        // A visitor of the copy is never logged in, also when the browser has a cookie of this site.
        add_filter( 'determine_current_user', '__return_zero', PHP_INT_MAX );
        // The copy has no login, so nobody can use it to guess a password.
        add_filter( 'authenticate', '__return_null', PHP_INT_MAX );
        add_filter( 'nonce_user_logged_out', [ $this, 'remember_nonce_action' ], PHP_INT_MAX, 2 );
        add_filter( 'nonce_life', [ $this, 'nonce_life' ], PHP_INT_MAX, 2 );
        add_filter( 'allowed_redirect_hosts', [ $this, 'allow_static_host' ] );

        // The script adds the file name to the address of the home page. Plugins use this address in their answers.
        if ( isset( $_SERVER['REQUEST_URI'] ) ) {
            $_SERVER['REQUEST_URI'] = self::without_file_name( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only the file name is removed.
        }

        // Some form handlers send the visitor back to the referrer. WordPress ignores a referrer of another domain.
        if ( isset( $_SERVER['HTTP_REFERER'] ) ) {
            $_SERVER['HTTP_REFERER'] = $this->to_home( $_SERVER['HTTP_REFERER'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only the domain changes.
        }

        // The full query string, because a web server that blocks comments compares it too.
        if ( isset( $_SERVER['QUERY_STRING'] ) && $_SERVER['QUERY_STRING'] === self::COMMENT_QUERY ) {
            $this->receive_comment();
        }

        header_register_callback( [ $this, 'on_send_headers' ] );
        ob_start( [ $this, 'on_output' ] );
    }

    /**
     * @param string $address Path and query.
     *
     * @return string
     */
    public static function without_file_name( $address ) {
        return preg_replace( '~^([^?]*/)index\.php(?=\?|$)~', '$1', $address );
    }

    /**
     * Handle this request as a comment.
     *
     * - The browser asks before it sends the comment (preflight). wp-comments-post.php refuses that question before it
     *   loads WordPress and this plugin, so the script cannot send the comment there.
     * - WordPress sets $pagenow before it loads the plugins, and spam plugins read it or the address of the request.
     *
     * @return void
     */
    private function receive_comment() {
        $path = (string) wp_parse_url( site_url( '/wp-comments-post.php' ), PHP_URL_PATH );

        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request is a comment.
        $GLOBALS['pagenow']     = 'wp-comments-post.php';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['SCRIPT_NAME'] = $path;
        $_SERVER['PHP_SELF']    = $path;

        add_action(
            'wp_loaded',
            function () {
                require ABSPATH . 'wp-comments-post.php';
            },
            PHP_INT_MAX
        );
    }

    /**
     * The links of the copy are also in hidden fields, for example the address of a thank-you page.
     *
     * @param string[] $hosts Hosts that wp_safe_redirect() accepts.
     *
     * @return string[]
     */
    public function allow_static_host( $hosts ) {
        $hosts[] = wp_parse_url( $this->static_url, PHP_URL_HOST );

        return $hosts;
    }

    /**
     * WordPress before 6.1 does not give the action to the filter nonce_life. It calls this filter just before it.
     *
     * @param int        $user   User ID.
     * @param string|int $action Nonce action.
     *
     * @return int
     */
    public function remember_nonce_action( $user, $action = null ) {
        $this->nonce_action = $action;

        return $user;
    }

    /**
     * Accept the nonces of the copy, which are as old as its last deploy.
     *
     * - A nonce of a logged-out visitor is the same for all visitors, so it proves nothing about the visitor.
     * - When the request has a nonce that this site made for the action in the last year, the life is set so that
     *   the current tick is the tick of that nonce. Else the life does not change.
     *
     * @param int             $life   Nonce life in seconds.
     * @param string|int|null $action Nonce action.
     *
     * @return int|float
     */
    public function nonce_life( $life, $action = null ) {
        if ( $action === null ) {
            $action = $this->nonce_action;
        }

        if ( $action === null || $life <= 0 ) {
            return $life;
        }

        $key = $life . '|' . $action;

        if ( ! isset( $this->nonce_lives[ $key ] ) ) {
            $this->nonce_lives[ $key ] = $this->find_nonce_life( $life, $action );
        }

        return $this->nonce_lives[ $key ];
    }

    /**
     * @param int        $life   Nonce life in seconds.
     * @param string|int $action Nonce action.
     *
     * @return int|float
     */
    private function find_nonce_life( $life, $action ) {
        $nonces = $this->request_nonces();

        if ( ! $nonces ) {
            return $life;
        }

        $now    = time();
        $tick   = (int) ceil( $now / ( $life / 2 ) );
        $oldest = $tick - (int) ceil( self::NONCE_MAX_AGE / ( $life / 2 ) );
        $user   = (int) apply_filters( 'nonce_user_logged_out', 0, $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- a filter of WordPress.

        // WordPress accepts the current tick and the one before it.
        for ( $old = $tick - 2; $old >= $oldest && $old > 0; $old-- ) {
            // The same value as wp_create_nonce() for a visitor without a session.
            if ( in_array( substr( wp_hash( $old . '|' . $action . '|' . $user . '|', 'nonce' ), -12, 10 ), $nonces, true ) ) {
                return 2 * $now / ( $old - 0.5 );
            }
        }

        return $life;
    }

    /**
     * @return string[]
     */
    private function request_nonces() {
        if ( $this->nonces === null ) {
            // phpcs:disable WordPress.Security -- searched for nonces, never used as a value.
            $header = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? $_SERVER['HTTP_X_WP_NONCE'] : '';
            $text   = $header . ' ' . wp_json_encode( [ $_GET, $_POST ] ) . ' ' . file_get_contents( 'php://input' );
            // phpcs:enable

            preg_match_all( '/(?<![A-Za-z0-9])[a-f0-9]{10}(?![A-Za-z0-9])/', $text, $matches );

            $this->nonces = array_values( array_unique( $matches[0] ) );
        }

        return $this->nonces;
    }

    /**
     * Last change to the headers. It runs after all plugins, also when a plugin sends its own headers and exits.
     *
     * @return void
     */
    public function on_send_headers() {
        $this->send_cors_headers();

        foreach ( headers_list() as $header ) {
            if ( stripos( $header, 'Location:' ) !== 0 ) {
                continue;
            }

            $target = $this->to_static( $this->absolute( trim( substr( $header, 9 ) ) ) );

            if ( isset( $_SERVER[ self::HEADER ] ) && $_SERVER[ self::HEADER ] === 'form' ) {
                header_remove( 'Location' );
                header( self::LOCATION_HEADER . ': ' . $target );
                http_response_code( 200 );
            } else {
                header( 'Location: ' . $target, true, http_response_code() );
            }
        }
    }

    /**
     * Point the links in a text answer to the static copy.
     *
     * @param string $output Output.
     *
     * @return string
     */
    public function on_output( $output ) {
        foreach ( headers_list() as $header ) {
            if ( stripos( $header, 'Content-Type:' ) === 0 && ! preg_match( '~text/|json|xml|javascript~i', $header ) ) {
                return $output;
            }
        }

        if ( ! headers_sent() ) {
            header_remove( 'Content-Length' );
        }

        return $this->to_static( $output );
    }

    /**
     * Replace the URL of this site with the URL of the copy, in plain and in JSON-escaped text.
     *
     * @param string $text Text.
     *
     * @return string
     */
    public function to_static( $text ) {
        $home = preg_replace( '~^https?:~i', '', $this->home_url );

        foreach ( [ [ $home, $this->static_url ], [ str_replace( '/', '\/', $home ), str_replace( '/', '\/', $this->static_url ) ] ] as $pair ) {
            $replaced = preg_replace_callback(
                '~https?:' . preg_quote( $pair[0], '~' ) . '(?![A-Za-z0-9._:@-])~i',
                function () use ( $pair ) {
                    return $pair[1];
                },
                $text
            );

            $text = $replaced === null ? $text : $replaced;
        }

        return $text;
    }

    /**
     * @param string $url Redirect target. It can be a path.
     *
     * @return string
     */
    private function absolute( $url ) {
        if ( preg_match( '~^([a-z][a-z0-9+.-]*:|//)~i', $url ) ) {
            return $url;
        }

        if ( strpos( $url, '/' ) !== 0 ) {
            $path = isset( $_SERVER['REQUEST_URI'] ) ? strtok( $_SERVER['REQUEST_URI'], '?' ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the browser resolves a relative target in the same way.
            $url  = ( strpos( $url, '?' ) === 0 ? $path : substr( $path, 0, strrpos( $path, '/' ) + 1 ) ) . $url;
        }

        return preg_replace( '~^(https?://[^/]+).*$~i', '$1', $this->home_url ) . $url;
    }

    /**
     * @param string $url URL of the static copy.
     *
     * @return string URL of the same page on this site. Another URL does not change.
     */
    public function to_home( $url ) {
        return preg_match( '~^' . preg_quote( $this->static_url, '~' ) . '(?=[/?]|$)~i', $url, $match )
            ? $this->home_url . substr( $url, strlen( $match[0] ) )
            : $url;
    }

    /**
     * @return void
     */
    private function send_cors_headers() {
        header( 'Access-Control-Allow-Origin: ' . $this->static_url );
        header( 'Access-Control-Expose-Headers: ' . self::LOCATION_HEADER );
        header( 'Vary: Origin', false );
    }
}
