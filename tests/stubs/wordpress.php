<?php
/**
 * Just enough of WordPress for the unit tests of the hook classes. The suite loads no WordPress:
 * each function returns its input, and `flywp()` answers with the brand a test sets.
 */

if ( ! defined( 'FLYWP_PLUGIN_BASENAME' ) ) {
    define( 'FLYWP_PLUGIN_BASENAME', 'flywp/flywp.php' );
}

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = 'default' ) {
        return $text;
    }
}

if ( ! function_exists( 'esc_url' ) ) {
    function esc_url( $url ) {
        return $url;
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
        $GLOBALS['flywp_test_filters'][ $hook ] = $args;

        return true;
    }
}

if ( ! function_exists( 'flywp' ) ) {
    function flywp() {
        return $GLOBALS['flywp_test_plugin'];
    }
}

if ( ! function_exists( 'add_action' ) ) {
    function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
        $GLOBALS['flywp_test_actions'][ $hook ][] = $callback;

        return true;
    }
}

if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $name ) {
        return $GLOBALS['flywp_test_transients'][ $name ] ?? false;
    }
}

if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $name, $value, $expiration = 0 ) {
        $GLOBALS['flywp_test_transients'][ $name ] = $value;

        return true;
    }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
    function wp_parse_url( $url ) {
        return parse_url( $url );
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;

        public function __construct( $code = '', $message = '', $data = '' ) {
            $this->code = $code;
        }

        public function get_error_code() {
            return $this->code;
        }
    }
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
    function wp_verify_nonce( $nonce, $action = -1 ) {
        return false;
    }
}

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) {
        return true;
    }
}

if ( ! function_exists( 'wp_unslash' ) ) {
    function wp_unslash( $value ) {
        return $value;
    }
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) {
        return $value;
    }
}

if ( ! function_exists( 'wp_die' ) ) {
    function wp_die( $message = '' ) {
        throw new RuntimeException( 'refused' );
    }
}

if ( ! function_exists( 'update_option' ) ) {
    function update_option( $option, $value ) {
        throw new RuntimeException( 'acted' );
    }
}

if ( ! function_exists( 'trailingslashit' ) ) {
    function trailingslashit( $value ) {
        return rtrim( $value, '/\\' ) . '/';
    }
}

if ( ! function_exists( 'wp_is_writable' ) ) {
    function wp_is_writable( $path ) {
        return is_writable( $path );
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data ) {
        return json_encode( $data );
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return $thing instanceof WP_Error;
    }
}

// The tests set the answer and read the request in these globals.
if ( ! function_exists( 'wp_remote_post' ) ) {
    function wp_remote_post( $url, $args = [] ) {
        $GLOBALS['flywp_test_requests'][] = [ 'url' => $url, 'args' => $args ];

        return $GLOBALS['flywp_test_response'];
    }
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
    function wp_remote_retrieve_response_code( $response ) {
        return is_array( $response ) ? $response['response']['code'] : '';
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value ) {
        return $value;
    }
}

if ( ! function_exists( 'wp_slash' ) ) {
    function wp_slash( $value ) {
        return is_array( $value ) ? array_map( 'wp_slash', $value ) : addslashes( $value );
    }
}

if ( ! function_exists( 'is_plugin_active' ) ) {
    function is_plugin_active( $plugin ) {
        return in_array( $plugin, $GLOBALS['flywp_test_active_plugins'] ?? [], true );
    }
}
