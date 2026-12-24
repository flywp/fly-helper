<?php

namespace FlyWP;

class FlyApi {

    /**
     * Get the site's info.
     *
     * @return array|false
     */
    public function site_info() {
        return $this->get( '/info' );
    }

    /**
     * Set the site's cache status.
     *
     * @param string $action
     *
     * @return array|false
     */
    public function cache_toggle( $action = 'enable', $type = 'fastcgi' ) {
        return $this->post(
            '/cache-toggle',
            [
                'action' => $action,
                'type'   => $type,
            ]
        );
    }

    /**
     * Ask FlyWP to purge the page cache: `all`, or some `urls` of this site.
     *
     * @param array $purge What to purge
     * @param bool  $wait  Wait for the result (a button), or send and go on
     *
     * @return true|\WP_Error
     */
    public function cache_purge( $purge, $wait ) {
        $response = wp_remote_post(
            $this->get_endpoint() . '/cache-purge',
            [
                'headers'  => [
                    'Authorization' => 'Bearer ' . flywp()->get_key(),
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                ],
                'body'     => wp_json_encode( array_merge( $purge, [ 'wait' => $wait ] ) ),
                'blocking' => $wait,
                'timeout'  => $wait ? 30 : 5,
            ]
        );

        if ( ! $wait ) {
            return true;
        }

        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
            return new \WP_Error( 'cache_purge_failed', __( 'FlyWP could not clear the cache.', 'flywp' ) );
        }

        return true;
    }

    /**
     * Tell FlyWP that the content of the static copy changed. Does not wait for the answer.
     *
     * @return void
     */
    public function static_change() {
        wp_remote_post(
            $this->get_endpoint() . '/static-change',
            [
                'headers'  => [
                    'Authorization' => 'Bearer ' . flywp()->get_key(),
                    'Accept'        => 'application/json',
                ],
                'blocking' => false,
                'timeout'  => 5,
            ]
        );
    }

    /**
     * Get the API endpoint.
     *
     * @return string
     */
    protected function get_endpoint() {
        return apply_filters( 'flywp_api_endpoint', 'https://app.flywp.com/site-api' );
    }

    /**
     * Send a GET request to the API.
     *
     * @param string $path
     *
     * @return array|false
     */
    public function get( $path ) {
        $url = $this->get_endpoint() . $path;

        $response = wp_remote_get(
            $url,
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . flywp()->get_key(),
                ],
            ]
        );

        if ( is_wp_error( $response ) ) {
            // Handle error if needed
            return false;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        return $data;
    }

    /**
     * Send a POST request to the API.
     *
     * @param string $path
     * @param array $data
     *
     * @return array|false
     */
    public function post( $path, $data = [] ) {
        $url = $this->get_endpoint() . $path;

        $response = wp_remote_post(
            $url,
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . flywp()->get_key(),
                ],
                'body'    => $data,
            ]
        );

        if ( is_wp_error( $response ) ) {
            error_log( print_r( $response, true ) );

            return false;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        return $data;
    }
}
