<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use InvalidArgumentException;
use Modules\Playback\Config\Services;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class GrantServiceTest extends PlaybackTestCase
{
    public function testValidTokenResolvesToItsOwnFileOnly(): void
    {
        $a = Services::grants()->issue('main', 'a.mp4');
        $b = Services::grants()->issue('main', 'Show/b #1 100% é?.mkv');

        $this->assertSame('a.mp4', Services::grants()->resolve($a->token)?->relativePath);
        $this->assertSame('Show/b #1 100% é?.mkv', Services::grants()->resolve($b->token)?->relativePath);
    }

    public function testOnlyTheHashOfTheTokenIsStored(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        $row = $this->db->table('playback_sessions')->get()->getRowArray();

        $this->assertSame(hash('sha256', $grant->token), $row['token_hash']);
        $this->assertStringNotContainsString($grant->token, implode(' ', array_map('strval', $row)));
    }

    public function testUnknownAndMalformedTokensAreRefused(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        $this->assertNull(Services::grants()->resolve('pmsg_' . str_repeat('A', 43)));
        $this->assertNull(Services::grants()->resolve($grant->token . "\n"));
        $this->assertNull(Services::grants()->resolve("' OR 1=1 --"));
        $this->assertNull(Services::grants()->resolve(''));
    }

    public function testExpiresAfterInactivity(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        $this->advance('4 hours');

        $this->assertNull(Services::grants()->resolve($grant->token));
    }

    public function testUseExtendsTheIdleWindowButNotTheLifetime(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        for ($hours = 3; $hours < 24; $hours += 3) {
            $this->advance('3 hours');
            $this->assertNotNull(Services::grants()->resolve($grant->token), "refused after {$hours} hours");
        }

        $this->advance('3 hours');
        $this->assertNull(Services::grants()->resolve($grant->token));
    }

    public function testRevokedTokenIsRefusedAndOthersKeepWorking(): void
    {
        $revoked = Services::grants()->issue('main', 'a.mp4');
        $other   = Services::grants()->issue('main', 'a.mp4');

        $this->assertTrue(Services::grants()->revoke($revoked->id));
        $this->assertFalse(Services::grants()->revoke($revoked->id));
        $this->assertFalse(Services::grants()->revoke('not-a-uuid'));
        $this->assertNull(Services::grants()->resolve($revoked->token));
        $this->assertNotNull(Services::grants()->resolve($other->token));
    }

    #[DataProvider('forbiddenPaths')]
    public function testCannotGrantAnythingOutsideTheMediaRoot(string $root, string $path): void
    {
        symlink($this->base . '/secret.txt', $this->root . '/escape.mp4');

        $this->expectException(InvalidArgumentException::class);

        Services::grants()->issue($root, $path);
    }

    public static function forbiddenPaths(): iterable
    {
        yield 'traversal' => ['main', '../secret.txt'];

        yield 'nested traversal' => ['main', 'Show/../../secret.txt'];

        yield 'absolute' => ['main', '/etc/passwd'];

        yield 'symlink leaving the root' => ['main', 'escape.mp4'];

        yield 'directory' => ['main', 'Show'];

        yield 'missing file' => ['main', 'nope.mp4'];

        yield 'unknown root' => ['other', 'a.mp4'];
    }

    public function testFileSwappedForAnEscapingLinkAfterIssueIsRefused(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');
        unlink($this->root . '/a.mp4');
        symlink($this->base . '/secret.txt', $this->root . '/a.mp4');

        $this->assertNull(Services::grants()->resolve($grant->token));
    }
}
