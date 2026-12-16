<?php

namespace FlyWP\Tests;

use FlyWP\Admin\Fastcgi_Cache;
use FlyWP\Admin\Litespeed;
use FlyWP\Admin\Opcache;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/stubs/wordpress.php';

/**
 * Each admin action link carries a nonce. A request without one must change nothing, or any page
 * can make the browser of a logged-in admin run the action. The plugin parts throw on any use.
 */
class AdminActionNonceTest extends TestCase {

    protected function setUp(): void {
        $GLOBALS['flywp_test_plugin'] = new class() {
            public function __get( $name ) {
                return new class() {
                    public function __call( $method, $args ) {
                        throw new RuntimeException( 'acted' );
                    }
                };
            }
        };
    }

    protected function tearDown(): void {
        $_GET = [];
    }

    public static function actions() {
        return [
            'page cache purge'  => [ Fastcgi_Cache::class, 'handle_cleanup', 'purge-fastcgi-cache' ],
            'page cache toggle' => [ Fastcgi_Cache::class, 'handle_enable_disable', 'toggle-fastcgi-cache' ],
            'opcache purge'     => [ Opcache::class, 'handle_cleanup', 'purge-opcache' ],
            'lscache toggle'    => [ Litespeed::class, 'handle_enable_disable', 'toggle-lscache' ],
        ];
    }

    /**
     * @dataProvider actions
     */
    public function test_a_request_without_a_nonce_changes_nothing( $class, $method, $action ) {
        $_GET = [
            'flywp-action' => $action,
            'type'         => 'disable',
        ];

        try {
            ( new $class() )->$method();
        } catch ( RuntimeException $e ) {
            $this->assertSame( 'refused', $e->getMessage() );

            return;
        }

        $this->addToAssertionCount( 1 );
    }
}
