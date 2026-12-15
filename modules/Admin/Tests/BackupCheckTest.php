<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Health\Checks\BackupCheck;
use Modules\Admin\Health\Status;
use Modules\Admin\Tests\Support\FakeFileAccess;
use Modules\Admin\Tests\Support\HealthTestCase;

/**
 * @internal
 */
final class BackupCheckTest extends HealthTestCase
{
    private const NOW = 1_800_000_000;

    public function testARecentSuccessIsFine(): void
    {
        $result = $this->check($this->word(self::NOW - 5 * 3600, 'ok'))[0];

        $this->assertSame(Status::Ok, $result->status);
        $this->assertSame(lang('Admin.doctor.backup.recent', ['5']), $result->detail);
    }

    public function testAFailedTryAfterARecentSuccessOnlyWarns(): void
    {
        $result = $this->check($this->word(self::NOW - 30 * 3600, 'failed'))[0];

        $this->assertSame(Status::Warning, $result->status);
    }

    public function testABackupOlderThanADayAndAHalfFailsSoThatTheAdministratorsAreTold(): void
    {
        $result = $this->check($this->word(self::NOW - 40 * 3600, 'failed'))[0];

        $this->assertSame(Status::Failed, $result->status);
        $this->assertSame(lang('Admin.doctor.backup.stale', ['40']), $result->detail);
    }

    public function testNoBackupAtAllFails(): void
    {
        $this->assertSame(Status::Failed, $this->check($this->word(0, 'failed'))[0]->status);
    }

    public function testMissingWordIsAWarningAndAnInstallationWithoutRecordIsSkipped(): void
    {
        $this->assertSame(Status::Warning, (new BackupCheck(new FakeFileAccess(), '/status/backup', static fn (): int => self::NOW))->run()[0]->status);
        $this->assertSame(Status::Skipped, (new BackupCheck(new FakeFileAccess(), '', static fn (): int => self::NOW))->run()[0]->status);
    }

    public function testTheWeeklyTestRestoreIsJudgedAlongside(): void
    {
        $recent = self::NOW - 3600;
        $cases  = [
            ['', Status::Warning],
            ['last_trial=' . (self::NOW - 2 * 86_400) . "\nlast_trial_result=ok\n", Status::Ok],
            ['last_trial=' . (self::NOW - 11 * 86_400) . "\nlast_trial_result=ok\n", Status::Warning],
            ['last_trial=' . (self::NOW - 2 * 86_400) . "\nlast_trial_result=failed\n", Status::Failed],
        ];

        foreach ($cases as [$trial, $expected]) {
            $results = $this->check($this->word($recent, 'ok', $trial));

            $this->assertCount(2, $results);
            $this->assertSame($expected, $results[1]->status, $trial);
        }
    }

    public function testAnythingButTheThreeKnownLinesIsIgnored(): void
    {
        $content = "last_success=" . (self::NOW - 3600) . "\nlast_result=ok\nsurprise=<script>\nlast_attempt=never!\n";

        $this->assertSame(Status::Ok, $this->check($content)[0]->status);
    }

    private function word(int $success, string $result, string $trial = ''): string
    {
        return "last_success={$success}\nlast_attempt=" . self::NOW . "\nlast_result={$result}\n" . $trial;
    }

    /** @return list<\Modules\Admin\Health\CheckResult> */
    private function check(string $content): array
    {
        $files = new FakeFileAccess(contents: ['/status/backup' => $content]);

        return (new BackupCheck($files, '/status/backup', static fn (): int => self::NOW))->run();
    }
}
