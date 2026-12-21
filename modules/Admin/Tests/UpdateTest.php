<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Services\UpdateBridge;
use Modules\Admin\Services\UpdateChecker;
use Modules\Admin\Tests\Support\AdminTestCase;

/**
 * The daily look at GitHub and the hand-over to the host's update script.
 *
 * @internal
 */
final class UpdateTest extends AdminTestCase
{
    private const OLD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NEW = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function tearDown(): void
    {
        putenv('PMS_COMMIT');
        putenv('PMS_RELEASE');
        parent::tearDown();
    }

    /** @param array<string, mixed> $compare */
    private function github(array $compare = ['status' => 'ahead', 'ahead_by' => 3]): UpdateChecker
    {
        return new UpdateChecker(static function (string $url) use ($compare): array {
            if (str_contains($url, '/compare/')) {
                return ['status' => 200, 'json' => $compare];
            }

            return ['status' => 200, 'json' => ['sha' => self::NEW, 'commit' => ['message' => "Fix the player\n\nBody", 'committer' => ['date' => '2026-12-13T10:00:00Z']]]];
        });
    }

    public function testANewerRevisionIsAvailableAndCountedWithItsSubject(): void
    {
        putenv('PMS_COMMIT=' . self::OLD);

        $result = $this->github()->check();

        $this->assertSame('available', $result['state']);
        $this->assertSame(3, $result['behind']);
        $this->assertSame('Fix the player', $result['subject']);
        $this->assertTrue(service('updateChecker')->isAvailable());
    }

    public function testTheLatestRevisionOrANewerBuildIsCurrent(): void
    {
        putenv('PMS_COMMIT=' . self::NEW);
        $this->assertSame('current', $this->github()->check()['state']);

        putenv('PMS_COMMIT=' . self::OLD);
        $this->assertSame('current', $this->github(['status' => 'behind'])->check()['state']);
    }

    /** @param list<array<string, mixed>> $releases */
    private function releases(array $releases): UpdateChecker
    {
        return new UpdateChecker(static function (string $url) use ($releases): array {
            // A published image asks for releases only, never for main.
            self::assertStringContainsString('/releases?', $url);

            return ['status' => 200, 'json' => $releases];
        });
    }

    public function testAPublishedImageIsComparedWithTheNewestReleaseNotWithMain(): void
    {
        putenv('PMS_COMMIT=' . self::OLD);
        putenv('PMS_RELEASE=0.2.0');
        $list = [
            ['tag_name' => 'v0.4.0', 'draft' => true],
            ['tag_name' => 'v0.2.0', 'draft' => false, 'prerelease' => true, 'published_at' => '2026-12-17T16:09:26Z'],
            ['tag_name' => 'v0.1.0', 'draft' => false, 'prerelease' => true],
        ];

        $result = $this->releases($list)->check();
        $this->assertSame('current', $result['state']);
        $this->assertSame('v0.2.0', $result['latest']);
        $this->assertFalse(service('updateChecker')->isAvailable());
        $this->assertSame(0, $this->db->table('notifications')->countAllResults());

        array_unshift($list, ['tag_name' => 'v0.10.0', 'draft' => false, 'prerelease' => true]);
        $result = $this->releases($list)->check();
        $this->assertSame('available', $result['state']);
        $this->assertSame('v0.10.0', $result['latest']);
        $this->assertTrue(service('updateChecker')->isAvailable());

        // The administrators' bell hears of a version once, however often it is checked.
        $this->releases($list)->check();
        $this->assertSame(['v0.10.0'], array_column($this->db->table('notifications')->get()->getResultArray(), 'version'));
    }

    public function testAPublishedImageWithoutAnyReleaseAnswerKeepsTheLastAnswer(): void
    {
        putenv('PMS_RELEASE=0.2.0');

        $this->assertNull($this->releases([])->check());
        $this->assertSame('unreachable', service('updateChecker')->lastFailure());
    }

    public function testABuildThatDoesNotKnowItsRevisionOnlySaysSo(): void
    {
        putenv('PMS_COMMIT');

        $this->assertSame('unknown', $this->github()->check()['state']);
        $this->assertFalse(service('updateChecker')->isAvailable());
    }

    public function testAnOutageKeepsTheLastAnswerAndNotesTheFailure(): void
    {
        putenv('PMS_COMMIT=' . self::OLD);
        $this->github()->check();

        $down = new UpdateChecker(static fn (): ?array => null);
        $this->assertNull($down->check());
        $this->assertTrue(service('updateChecker')->isAvailable());
        $this->assertSame('unreachable', service('updateChecker')->lastFailure());
    }

    public function testTheDailyCheckCanBeSwitchedOff(): void
    {
        $this->assertTrue(service('updateChecker')->isEnabled());
        service('updateChecker')->setEnabled(false);
        $this->assertFalse(service('updateChecker')->isEnabled());
    }

    public function testTheBridgeNeedsAnAnsweringHostScriptAndAsksOnce(): void
    {
        $dir = sys_get_temp_dir() . '/pms-update-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $bridge = new UpdateBridge(service('auditLog'), $dir);

        $this->assertFalse($bridge->isReady());
        $this->assertFalse($bridge->request((int) $this->admin->id, '10.0.0.1'));

        file_put_contents($dir . '/alive', (string) time());
        $this->assertTrue($bridge->isReady());
        $this->assertTrue($bridge->request((int) $this->admin->id, '10.0.0.1'));
        $this->assertFileExists($dir . '/request');
        $this->assertFalse($bridge->request((int) $this->admin->id, '10.0.0.1'));
        $this->assertSame(1, count($this->audited('server.update_requested')));

        file_put_contents($dir . '/alive', (string) (time() - 600));
        $this->assertFalse($bridge->isReady());

        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }

    public function testOnlyAdministratorsSeeTheUpdatePageAndTheAboutPanel(): void
    {
        $this->watchAs($this->admin);
        $this->assertStringContainsString(lang('Admin.update.checkNow'), $this->body('admin/update'));
        $this->assertStringContainsString(lang('Admin.update.checkNow'), $this->body('about'));

        $this->watchAs($this->ana);
        $this->assertStringNotContainsString(lang('Admin.update.checkNow'), $this->body('about'));
    }
}
