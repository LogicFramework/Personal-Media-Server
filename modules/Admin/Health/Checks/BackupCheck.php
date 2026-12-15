<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Closure;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;

/**
 * Whether the daily backup keeps working. The backup loop of the Docker image leaves word of its
 * last run in a small file; this reads it. A backup older than a day and a half is a failure (the
 * administrators get an email); a failed last try after a recent success is a warning.
 */
final class BackupCheck implements HealthCheck
{
    /** The loop makes one a day and retries hourly: this much older means it has not worked. */
    public const STALE_SECONDS = 129_600;

    /** A test restore is made weekly: this much older means it has not been done. */
    public const TRIAL_STALE_SECONDS = 864_000;

    private readonly Closure $clock;

    public function __construct(
        private readonly FileAccess $files,
        private readonly string $statusPath,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function label(): Text
    {
        return Text::of('Admin.doctor.backup.label');
    }

    public function run(): array
    {
        if ($this->statusPath === '') {
            return [CheckResult::skipped($this->label(), Text::of('Admin.doctor.backup.notKept'))];
        }

        $content = $this->files->read($this->statusPath);

        if ($content === null) {
            return [CheckResult::warning($this->label(), Text::of('Admin.doctor.backup.noWord'))];
        }

        $values = [];

        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^(last_success|last_attempt|last_result|last_trial|last_trial_result)=([A-Za-z0-9]+)$/D', trim($line), $match) === 1) {
                $values[$match[1]] = $match[2];
            }
        }

        $success = (int) ($values['last_success'] ?? 0);
        $now     = ($this->clock)();

        return [$this->backup($values, $success, $now), $this->trial($values, $now)];
    }

    /** @param array<string, string> $values */
    private function backup(array $values, int $success, int $now): CheckResult
    {
        if ($success <= 0) {
            return CheckResult::failed($this->label(), Text::of('Admin.doctor.backup.none'));
        }

        $hours = max(0, intdiv($now - $success, 3600));

        if ($now - $success > self::STALE_SECONDS) {
            return CheckResult::failed($this->label(), Text::of('Admin.doctor.backup.stale', [(string) $hours]));
        }

        if (($values['last_result'] ?? 'ok') !== 'ok') {
            return CheckResult::warning($this->label(), Text::of('Admin.doctor.backup.lastFailed', [(string) $hours]));
        }

        return CheckResult::ok($this->label(), Text::of('Admin.doctor.backup.recent', [(string) $hours]));
    }

    /**
     * The weekly test: the newest backup restored into a scratch folder and opened. A backup that
     * cannot be restored is no backup, so a failed test is a failure.
     *
     * @param array<string, string> $values
     */
    private function trial(array $values, int $now): CheckResult
    {
        $name  = Text::of('Admin.doctor.backup.trialLabel');
        $trial = (int) ($values['last_trial'] ?? 0);

        if ($trial <= 0) {
            return CheckResult::warning($name, Text::of('Admin.doctor.backup.trialNone'));
        }

        $days = max(0, intdiv($now - $trial, 86_400));

        if (($values['last_trial_result'] ?? 'failed') !== 'ok') {
            return CheckResult::failed($name, Text::of('Admin.doctor.backup.trialFailed', [(string) $days]));
        }

        if ($now - $trial > self::TRIAL_STALE_SECONDS) {
            return CheckResult::warning($name, Text::of('Admin.doctor.backup.trialStale', [(string) $days]));
        }

        return CheckResult::ok($name, Text::of('Admin.doctor.backup.trialOk', [(string) $days]));
    }
}
