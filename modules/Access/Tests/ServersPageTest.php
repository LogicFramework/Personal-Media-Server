<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use Modules\Access\Tests\Support\AccessTestCase;

/**
 * The page of this browser's server list: found for a signed-in person, not for a visitor, and it
 * keeps no list of servers on the server itself (the list lives in the browser).
 *
 * @internal
 */
final class ServersPageTest extends AccessTestCase
{
    public function testASignedInMemberOpensIt(): void
    {
        $this->actingAs($this->member());

        $response = $this->send('GET', 'servers');

        $response->assertStatus(200);
        $this->assertStringContainsString('data-servers', (string) $response->getBody());
    }

    public function testAVisitorIsSentToSignIn(): void
    {
        $response = $this->send('GET', 'servers');

        $this->assertSame(302, $response->response()->getStatusCode());
        $this->assertStringContainsString('login', $response->response()->getHeaderLine('Location'));
    }
}
