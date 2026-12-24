<?php

namespace FlyWP\Tests\StaticSite;

use FlyWP\StaticSite\Comments;
use PHPUnit\Framework\TestCase;

class CommentsTest extends TestCase {

    public function test_only_the_static_domain_is_accepted() {
        $this->assertTrue( Comments::is_static_origin( 'https://static.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( 'https://evil.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( 'https://static.test.evil.test', 'https://static.test' ) );
        $this->assertFalse( Comments::is_static_origin( '', '' ), 'No static site: nothing is accepted.' );
    }
}
