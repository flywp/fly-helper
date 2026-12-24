<?php

namespace FlyWP\Tests\StaticSite;

use FlyWP\StaticSite\Submissions;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wordpress.php';

class SubmissionsTest extends TestCase {

    protected function tearDown(): void {
        $_POST = [];
        $_GET  = [];
        unset( $_SERVER['HTTP_X_WP_NONCE'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
    }

    /**
     * The nonce of WordPress for a visitor, made some seconds ago.
     */
    private function nonce( $action, $age ) {
        return substr( wp_hash( ceil( ( time() - $age ) / 43200 ) . '|' . $action . '|0|', 'nonce' ), -12, 10 );
    }

    /**
     * What wp_verify_nonce() does with a nonce life.
     */
    private function verify( $nonce, $action, $life ) {
        $tick = ceil( time() / ( $life / 2 ) );

        return $nonce === substr( wp_hash( $tick . '|' . $action . '|0|', 'nonce' ), -12, 10 )
            || $nonce === substr( wp_hash( ( $tick - 1 ) . '|' . $action . '|0|', 'nonce' ), -12, 10 );
    }

    public static function ages() {
        return [
            'one hour'  => [ 3600, true ],
            '7 days'    => [ 7 * 86400, true ],
            '300 days'  => [ 300 * 86400, true ],
            'too old'   => [ 400 * 86400, false ],
        ];
    }

    /**
     * @dataProvider ages
     */
    public function test_a_nonce_of_an_old_deploy_is_valid( $age, $valid ) {
        $nonce = $this->nonce( 'contact', $age );
        $_POST = [ 'data' => 'name=Ann&security=' . $nonce ];
        $life  = ( new Submissions( 'https://static.test', 'https://wp.test' ) )->nonce_life( 86400, 'contact' );

        $this->assertSame( $valid, $this->verify( $nonce, 'contact', $life ) );
    }

    public function test_the_address_of_the_home_page_has_no_file_name() {
        $this->assertSame( '/blog/?sent=1', Submissions::without_file_name( '/blog/index.php?sent=1' ) );
        $this->assertSame( '/index.php/contact/?a=/index.php', Submissions::without_file_name( '/index.php/contact/?a=/index.php' ) );
    }

    public function test_a_nonce_of_another_action_changes_nothing() {
        $_POST = [ 'security' => $this->nonce( 'contact', 7 * 86400 ) ];

        $this->assertSame( 86400, ( new Submissions( 'https://static.test', 'https://wp.test' ) )->nonce_life( 86400, 'delete' ) );
    }

    public function test_only_the_static_domain_is_accepted() {
        $this->assertTrue( Submissions::is_static_origin( 'https://static.test', 'https://static.test' ) );
        $this->assertFalse( Submissions::is_static_origin( 'https://evil.test', 'https://static.test' ) );
        $this->assertFalse( Submissions::is_static_origin( 'https://static.test.evil.test', 'https://static.test' ) );
        $this->assertFalse( Submissions::is_static_origin( '', '' ), 'No static site: nothing is accepted.' );
    }

    public function test_links_point_to_the_copy() {
        $submissions = new Submissions( 'https://static.test', 'https://wp.test/blog' );

        $this->assertSame(
            '<a href="https://static.test/thanks/"> {"u":"https:\/\/static.test\/a"} https://wp.test/other https://wp.test/blogger',
            $submissions->to_static( '<a href="http://wp.test/blog/thanks/"> {"u":"https:\/\/wp.test\/blog\/a"} https://wp.test/other https://wp.test/blogger' )
        );
    }

    public function test_wordpress_before_6_1_gives_the_action_in_another_filter() {
        $nonce       = $this->nonce( 'contact', 7 * 86400 );
        $_POST       = [ 'security' => $nonce ];
        $submissions = new Submissions( 'https://static.test', 'https://wp.test' );

        $submissions->remember_nonce_action( 0, 'contact' );

        $this->assertTrue( $this->verify( $nonce, 'contact', $submissions->nonce_life( 86400 ) ) );
    }

    public function test_a_post_that_the_rest_api_handles_as_a_read_is_refused() {
        $this->assertFalse( Submissions::reads_with_post() );

        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'PUT';
        $this->assertFalse( Submissions::reads_with_post() );

        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'get';
        $this->assertTrue( Submissions::reads_with_post() );

        unset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
        $_GET = [ '_method' => 'GET' ];
        $this->assertTrue( Submissions::reads_with_post() );
    }

    public function test_the_referrer_points_to_this_site() {
        $submissions = new Submissions( 'https://static.test', 'https://wp.test/blog' );

        $this->assertSame( 'https://wp.test/blog/contact/?a=1', $submissions->to_home( 'https://static.test/contact/?a=1' ) );
        $this->assertSame( 'https://static.test.evil.test/', $submissions->to_home( 'https://static.test.evil.test/' ) );
    }
}
