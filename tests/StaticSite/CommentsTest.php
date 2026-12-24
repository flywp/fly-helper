<?php

namespace FlyWP\Tests\StaticSite;

use FlyWP\StaticSite\Comments;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wordpress.php';

class CommentsTest extends TestCase {

    public function test_only_the_static_domain_is_accepted() {
        $this->assertTrue( Comments::is_static_origin( 'https://static.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( 'https://evil.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( 'https://static.test.evil.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( '', '' ), 'No static site: nothing is accepted.' );
    }

    public function test_other_forms_of_the_site_do_not_see_the_fields() {
        $_POST    = [ 'log' => 'admin', 'comment' => "It's me" ];
        $_REQUEST = $_POST;

        Comments::hide_fields();

        $this->assertSame( [ [], [] ], [ $_POST, $_REQUEST ] );

        call_user_func( end( $GLOBALS['flywp_test_actions']['wp_loaded'] ) );

        $this->assertSame( [ 'log' => 'admin', 'comment' => "It\\'s me" ], $_POST );

        $_POST    = [];
        $_REQUEST = [];
    }
}
