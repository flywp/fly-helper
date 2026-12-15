<?php

namespace FlyWP\Tests;

use FlyWP\Fastcgi_Cache;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once __DIR__ . '/stubs/wordpress.php';

/**
 * A server can keep the page cache where PHP cannot write. There, the plugin purges through the
 * command in FLYWP_CACHE_PURGE_COMMAND. A fake command records its arguments.
 */
class FastcgiCacheTest extends TestCase {

    private $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . '/flywp-purge-' . uniqid();
        mkdir( $this->dir );
        file_put_contents( $this->dir . '/purge', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg( $this->dir . '/args' ) . "\nexit \${PURGE_EXIT:-0}\n" );
        chmod( $this->dir . '/purge', 0755 );
    }

    protected function tearDown(): void {
        putenv( 'PURGE_EXIT' );
        array_map( 'unlink', glob( $this->dir . '/*' ) );
        rmdir( $this->dir );
    }

    public function test_it_purges_all_through_the_command() {
        $cache = new Fastcgi_Cache( $this->dir . '/purge' );

        $this->assertTrue( $cache->clear_cache() );
        $this->assertSame( "all\n", file_get_contents( $this->dir . '/args' ) );
    }

    public function test_it_purges_one_url_through_the_command_with_quoted_arguments() {
        $cache = new Fastcgi_Cache( $this->dir . '/purge' );

        $this->assertTrue( $cache->purge_cache_by_url( 'https://example.com/a page;id' ) );
        $this->assertSame( "url\nexample.com\n/a page;id/\n", file_get_contents( $this->dir . '/args' ) );
    }

    public function test_a_failed_command_is_an_error() {
        putenv( 'PURGE_EXIT=1' );

        $result = ( new Fastcgi_Cache( $this->dir . '/purge' ) )->clear_cache();

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'cache_purge_failed', $result->get_error_code() );
    }

    public function test_without_a_command_it_runs_nothing() {
        ( new Fastcgi_Cache( '' ) )->purge_cache_by_url( 'https://example.com/' );

        $this->assertFileDoesNotExist( $this->dir . '/args' );
    }
}
