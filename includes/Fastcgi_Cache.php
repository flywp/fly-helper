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
     * The cache folder that PHP can use here, or empty when it cannot.
     *
     * @var string
     */
    private $cache_path;

    /**
     * Pages to purge through FlyWP at the end of the request.
     *
     * @var string[]
     */
    private $pending_urls = [];

    /**
     * Some servers keep the cache where PHP cannot write. There, the plugin
     * asks FlyWP to purge it.
     *
     * @param string|null $cache_path Cache folder. Null: `CACHE_PATH`.
     */
    public function __construct( $cache_path = null ) {
        $this->cache_path = $this->usable_cache_path( null === $cache_path ? self::CACHE_PATH : $cache_path );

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

        if ( '' === $this->cache_path ) {
            return flywp()->flyapi->cache_purge( [ 'all' => true ], true );
        }

        if ( ! is_object( $wp_filesystem ) ) {
            require_once ABSPATH . '/wp-admin/includes/file.php';
            WP_Filesystem();
        }

        if ( ! $wp_filesystem->exists( $this->cache_path ) ) {
            return new WP_Error( 'cache_not_exists', __( 'Cache directory does not exist.', 'flywp' ) );
        }

        if ( ! $wp_filesystem->is_dir( $this->cache_path ) ) {
            return new WP_Error( 'cache_not_dir', __( 'Cache directory is not a directory.', 'flywp' ) );
        }

        if ( ! $wp_filesystem->is_writable( $this->cache_path ) ) {
            return new WP_Error( 'cache_not_writable', __( 'Cache directory is not writable.', 'flywp' ) );
        }

        $wp_filesystem->rmdir( $this->cache_path, true );
        $wp_filesystem->mkdir( $this->cache_path );

        return true;
    }

    /**
     * Purge cache by URL.
     *
     * @param string $url  URL to purge
     * @param bool   $wait Wait for FlyWP to purge it (a button). Else, a post
     *                     save, FlyWP gets all the pages of the request at once.
     *
     * @return true|WP_Error|void
     */
    public function purge_cache_by_url( $url, $wait = false ) {
        if ( '' === $this->cache_path ) {
            if ( $wait ) {
                return flywp()->flyapi->cache_purge( [ 'urls' => [ $url ] ], true );
            }

            if ( empty( $this->pending_urls ) ) {
                add_action( 'shutdown', [ $this, 'send_pending_purge' ] );
            }

            $this->pending_urls[] = $url;

            return true;
        }

        $parsed = wp_parse_url( $url );
        $host   = isset( $parsed['host'] ) ? $parsed['host'] : '';
        $path   = isset( $parsed['path'] ) ? $parsed['path'] : '';

        // Ensure path ends with trailing slash
        if ( substr( $path, -1 ) !== '/' ) {
            $path .= '/';
        }

        // cache key format (without space): $protocal $method $host $path
        // because of nginx-proxy, all request will be http, so we don't need to check protocal
        // $method is always GET as we only cache GET request
        $hash = md5( 'httpGET' . $host . $path );

        $cache_path = $this->cache_path . '/' . substr( $hash, -1 ) . '/' . substr( $hash, -3, 2 ) . '/' . $hash;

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
     * Ask FlyWP once for all the pages of this request. FlyWP purges them
     * later; the request does not wait for it.
     *
     * @return void
     */
    public function send_pending_purge() {
        $urls               = array_slice( array_values( array_unique( $this->pending_urls ) ), 0, 20 );
        $this->pending_urls = [];

        if ( $urls ) {
            flywp()->flyapi->cache_purge( [ 'urls' => $urls ], false );
        }
    }

    /**
     * The cache folder, when PHP may use it. A path outside `open_basedir` is
     * not checked at all, so PHP gives no warning.
     *
     * @param string $path Cache folder
     *
     * @return string The folder, or empty
     */
    private function usable_cache_path( $path ) {
        $allowed = (string) ini_get( 'open_basedir' );

        if ( '' !== $allowed ) {
            $inside = false;

            foreach ( explode( PATH_SEPARATOR, $allowed ) as $base ) {
                if ( '' !== $base && 0 === strpos( trailingslashit( $path ), trailingslashit( $base ) ) ) {
                    $inside = true;
                }
            }

            if ( ! $inside ) {
                return '';
            }
        }

        return is_dir( $path ) && wp_is_writable( $path ) ? $path : '';
    }

    public function purge_taxonomy_cache( $term_id, $taxonomy ) {
        // :TODO
    }

    public function purge_archive_cache() {
        // :TODO
    }
}
