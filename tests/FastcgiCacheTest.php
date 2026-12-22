<?php

namespace FlyWP\Tests;

use FlyWP\Fastcgi_Cache;
use FlyWP\FlyApi;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once __DIR__ . '/stubs/wordpress.php';

/**
 * A server can keep the page cache where PHP cannot write. There, the plugin
 * asks FlyWP to purge it through the site API. Where PHP can use the cache
 * folder, it deletes the files itself, as before.
 */
class FastcgiCacheTest extends TestCase {

    private $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/flywp-cache-' . uniqid();
        mkdir( $this->dir );

        $GLOBALS['flywp_test_requests'] = [];
        $GLOBALS['flywp_test_response'] = [ 'response' => [ 'code' => 200 ] ];
        $GLOBALS['flywp_test_plugin']   = new class() {
            public $flyapi;

            public function __construct() {
                $this->flyapi = new FlyApi();
            }

            public function get_key() {
                return 'site_key_1_test';
            }
        };
    }

    protected function tearDown(): void {
        exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
    }

    public function test_where_php_can_use_the_cache_folder_it_deletes_the_page_itself() {
        $hash = md5( 'httpGETshop.example.test/hello/' );
        $page = $this->dir . '/' . substr( $hash, -1 ) . '/' . substr( $hash, -3, 2 ) . '/' . $hash;
        mkdir( dirname( $page ), 0777, true );
        file_put_contents( $page, 'cached' );

        ( new Fastcgi_Cache( $this->dir ) )->purge_cache_by_url( 'https://shop.example.test/hello/', true );

        $this->assertFileDoesNotExist( $page );
        $this->assertSame( [], $GLOBALS['flywp_test_requests'] );
    }

    public function test_a_clear_cache_button_waits_for_flywp_to_purge_all() {
        $result = ( new Fastcgi_Cache( $this->dir . '/missing' ) )->clear_cache();

        $this->assertTrue( $result );
        $this->assertCount( 1, $GLOBALS['flywp_test_requests'] );
        $this->assertStringEndsWith( '/site-api/cache-purge', $GLOBALS['flywp_test_requests'][0]['url'] );
        $this->assertTrue( $GLOBALS['flywp_test_requests'][0]['args']['blocking'] );
        $this->assertSame( [ 'all' => true, 'wait' => true ], json_decode( $GLOBALS['flywp_test_requests'][0]['args']['body'], true ) );
    }

    public function test_a_purge_that_flywp_refuses_or_cannot_do_is_an_error() {
        $GLOBALS['flywp_test_response'] = [ 'response' => [ 'code' => 502 ] ];

        $result = ( new Fastcgi_Cache( $this->dir . '/missing' ) )->purge_cache_by_url( 'https://shop.example.test/hello/', true );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'cache_purge_failed', $result->get_error_code() );
    }

    public function test_the_pages_of_a_post_save_go_to_flywp_in_one_request_that_does_not_wait() {
        $cache = new Fastcgi_Cache( $this->dir . '/missing' );

        $cache->purge_cache_by_url( 'https://shop.example.test/hello/' );
        $cache->purge_cache_by_url( 'https://shop.example.test/' );
        $cache->purge_cache_by_url( 'https://shop.example.test/hello/' );

        $this->assertSame( [], $GLOBALS['flywp_test_requests'] );

        $cache->send_pending_purge();

        $this->assertCount( 1, $GLOBALS['flywp_test_requests'] );
        $this->assertFalse( $GLOBALS['flywp_test_requests'][0]['args']['blocking'] );
        $this->assertSame(
            [ 'urls' => [ 'https://shop.example.test/hello/', 'https://shop.example.test/' ], 'wait' => false ],
            json_decode( $GLOBALS['flywp_test_requests'][0]['args']['body'], true )
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_a_cache_folder_outside_open_basedir_goes_to_flywp_with_no_php_warning() {
        ini_set( 'open_basedir', dirname( __DIR__ ) . PATH_SEPARATOR . sys_get_temp_dir() );

        // failOnWarning: a check of the folder outside open_basedir would fail this test.
        $result = ( new Fastcgi_Cache( '/var/run/nginx-cache' ) )->clear_cache();

        $this->assertTrue( $result );
        $this->assertCount( 1, $GLOBALS['flywp_test_requests'] );
    }
}
