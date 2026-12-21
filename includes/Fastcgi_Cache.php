<?php

namespace FlyWP;

use WP_Error;

class Fastcgi_Cache {

    /**
     * Cache path.
     *
     * @var string
     */
    const CACHE_PATH = '/var/run/nginx-cache';

    /**
     * Cache option settings key.
     *
     * @var string
     */
    const SETTINGS_KEY = 'flywp_fastcgi_cache';

    /**
     * The purge helper of the server. It purges only the cache of the site that runs it.
     *
     * @var string
     */
    const PURGE_COMMAND = 'sudo -n /usr/local/sbin/flywp-cache-purge';

    /**
     * Command that purges the cache for this site, or empty.
     *
     * Some servers keep the cache in a folder that PHP cannot write. There,
     * `FLYWP_CACHE_PURGE` is true and the plugin purges through the purge helper.
     *
     * @var string
     */
    private $purge_command;

    /**
     * @param string|null $purge_command Purge command. Null reads `FLYWP_CACHE_PURGE`.
     */
    public function __construct( $purge_command = null ) {
        if ( null === $purge_command ) {
            $purge_command = defined( 'FLYWP_CACHE_PURGE' ) && true === FLYWP_CACHE_PURGE ? self::PURGE_COMMAND : '';
        }

        $this->purge_command = $purge_command;

        add_action( 'save_post', [ $this, 'on_save_post' ], 10, 2 );
        add_action( 'delete_post', [ $this, 'wp_trash_post' ], 10, 2 );
        // add_action( 'edited_term', [ $this, 'purge_taxonomy_cache' ], 10, 2 );
        // add_action( 'wp_update_nav_menu', [ $this, 'purge_home_cache' ], 10, 2 );
    }

    /**
     * FastCGI cache purge url.
     *
     * @return string
     */
    public function purge_cache_url() {
        return wp_nonce_url(
            add_query_arg(
                [ 'flywp-action' => 'purge-fastcgi-cache' ],
                admin_url( 'index.php?page=flywp' )
            ),
            'fly-fastcgi-purge-cache'
        );
    }

    /**
     * Check if the cache is enabled.
     *
     * @return bool
     */
    public function enabled() {
        return $this->settings() && $this->settings()['enabled'];
    }

    /**
     * Get all cache settings.
     *
     * @return array
     */
    public function settings() {
        $default = [
            'enabled'         => true,
            'home_created'    => true,
            'home_deleted'    => true,
            // 'single_modified' => true,
            // 'single_comment'  => true,
        ];

        return get_option( self::SETTINGS_KEY, $default );
    }

    /**
     * Get a cache setting.
     *
     * @param string $key Setting key
     *
     * @return mixed
     */
    public function get_setting( $key ) {
        return isset( $this->settings()[ $key ] ) ? $this->settings()[ $key ] : false;
    }

    /**
     * Purge all cache.
     *
     * @return true|WP_Error
     */
    public function clear_cache() {
        global $wp_filesystem;

        if ( $this->purge_command ) {
            return $this->run_purge_command( 'all' );
        }

        if ( ! is_object( $wp_filesystem ) ) {
            require_once ABSPATH . '/wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if ( ! $wp_filesystem->exists( self::CACHE_PATH ) ) {
            return new WP_Error( 'cache_not_exists', __( 'Cache directory does not exist.', 'flywp' ) );
        }

        if ( ! $wp_filesystem->is_dir( self::CACHE_PATH ) ) {
            return new WP_Error( 'cache_not_dir', __( 'Cache directory is not a directory.', 'flywp' ) );
        }

        if ( ! $wp_filesystem->is_writable( self::CACHE_PATH ) ) {
            return new WP_Error( 'cache_not_writable', __( 'Cache directory is not writable.', 'flywp' ) );
        }

        $wp_filesystem->rmdir( self::CACHE_PATH, true );
        $wp_filesystem->mkdir( self::CACHE_PATH );

        return true;
    }

    /**
     * Purge cache by URL.
     *
     * @param string $url URL to purge
     *
     * @return true|WP_Error|void
     */
    public function purge_cache_by_url( $url ) {
        $parsed = wp_parse_url( $url );
        $host   = isset( $parsed['host'] ) ? $parsed['host'] : '';
        $path   = isset( $parsed['path'] ) ? $parsed['path'] : '';

        // Ensure path ends with trailing slash
        if ( substr( $path, -1 ) !== '/' ) {
            $path .= '/';
        }

        if ( $this->purge_command ) {
            return $this->run_purge_command( 'url ' . escapeshellarg( $host ) . ' ' . escapeshellarg( $path ) );
        }

        // cache key format (without space): $protocal $method $host $path
        // because of nginx-proxy, all request will be http, so we don't need to check protocal
        // $method is always GET as we only cache GET request
        $hash = md5( 'httpGET' . $host . $path );

        $cache_path = self::CACHE_PATH . '/' . substr( $hash, -1 ) . '/' . substr( $hash, -3, 2 ) . '/' . $hash;

        if ( file_exists( $cache_path ) ) {
            unlink( $cache_path );
        }
    }

    /**
     * Purge homepage cache.
     *
     * @return void
     */
    public function purge_home_cache() {
        $this->purge_cache_by_url( home_url() );
    }

    /**
     * Purge cache when a post is saved.
     *
     * @param int    $post_id Post ID
     * @param object $post    Post object
     *
     * @return void
     */
    public function on_save_post( $post_id, $post ) {
        if ( $post->post_status !== 'publish' ) {
            return;
        }

        if ( $this->get_setting( 'home_created' ) ) {
            $this->purge_home_cache();
        }

        $this->purge_cache_by_url( get_permalink( $post ) );
    }

    /**
     * Purge cache when a post is trashed.
     *
     * @param int $post_id Post ID
     *
     * @return void
     */
    public function wp_trash_post( $post_id ) {
        $post = get_post( $post_id );

        if ( $this->get_setting( 'single_modified' ) ) {
            $this->purge_cache_by_url( get_permalink( $post ) );
        }

        if ( $this->get_setting( 'home_created' ) && $post->post_status === 'publish' ) {
            $this->purge_home_cache();
        }
    }

    /**
     * Run the purge command with the given arguments.
     *
     * @param string $arguments Arguments, already escaped
     *
     * @return true|WP_Error
     */
    private function run_purge_command( $arguments ) {
        if ( ! function_exists( 'exec' ) ) {
            return new WP_Error( 'cache_purge_disabled', __( 'PHP cannot run the cache purge command.', 'flywp' ) );
        }

        $output = [];
        $code   = 0;

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- the server gives this command for the purge.
        exec( $this->purge_command . ' ' . $arguments . ' 2>&1', $output, $code );

        if ( 0 !== $code ) {
            return new WP_Error( 'cache_purge_failed', __( 'The cache purge command failed.', 'flywp' ), implode( "\n", $output ) );
        }

        return true;
    }

    public function purge_taxonomy_cache( $term_id, $taxonomy ) {
        // :TODO
    }

    public function purge_archive_cache() {
        // :TODO
    }
}
