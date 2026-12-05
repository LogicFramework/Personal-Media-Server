<?php

declare(strict_types=1);

namespace Tests\feature;

use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * @internal
 */
final class SkeletonTest extends IdentityTestCase
{
    public function testHomePageShowsApplicationNameAndLocalAssetsOnly(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya');
        $this->actingAs($account);
        $this->submit("profiles/{$profile->id}/select");

        $result = $this->visit('/');

        $result->assertStatus(200);
        $result->assertSee('Personal Media Server');
        $body = (string) $result->response()->getBody();
        $this->assertStringContainsString('/assets/vendor/bootstrap-5.3.9/bootstrap.min.css', $body);
        $this->assertDoesNotMatchRegularExpression('/(?:src|href)="(?:https?:)?\/\//', $body);
    }

    public function testPingReturnsNoContentWithoutStartingASession(): void
    {
        $this->visit('ping')->assertStatus(204);

        $this->assertArrayNotHasKey('csrf_test_name', $this->session);
    }
}
