<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Access\Services\MailFailure;
use Modules\Access\Services\MailSettings;
use Modules\Access\Services\MailTransport;
use Modules\Access\Services\Members;
use Modules\Identity\Services\AccountService;
use Modules\Jobs\Services\JobMonitor;

/**
 * Tells the administrators by email when something needs them: a disk that is nearly full, jobs
 * that failed in the last week, a failed health check, a newer version. Each problem is reported once, and again
 * after three days while it lasts. Nothing is sent when mail is not set up or alerts are off.
 */
class AdminAlerts
{
    private const REPEAT_SECONDS = 259_200;

    /** A failed job counts for a week; the Jobs page keeps listing it. */
    private const FAILURE_WINDOW_SECONDS = 604_800;

    public function __construct(
        private readonly ServerResources $resources,
        private readonly JobMonitor $jobs,
        private readonly HealthReports $health,
        private readonly UpdateChecker $updates,
        private readonly MailTransport $mail,
        private readonly MailSettings $settings,
        private readonly AccountService $accounts,
        private readonly Members $members,
    ) {
    }

    public function isEnabled(): bool
    {
        return service('settings')->get('Alerts.enabled') !== false;
    }

    public function setEnabled(bool $on): void
    {
        service('settings')->set('Alerts.enabled', $on);
    }

    /** @return array<string, array{key: string, args: list<string>}> what is wrong now, by a stable name */
    public function problems(?int $now = null): array
    {
        $found = [];

        foreach ($this->resources->disks() as $disk) {
            if ($disk['low']) {
                $found['disk:' . $disk['label']] = ['key' => 'Admin.alerts.disk', 'args' => [$disk['label'], number_format($disk['free'] / 1_073_741_824, 1, '.', ''), (string) $disk['percent']]];
            }
        }

        $failed = $this->jobs->failedSince(($now ?? time()) - self::FAILURE_WINDOW_SECONDS);

        if ($failed > 0) {
            $found['jobs'] = ['key' => 'Admin.alerts.jobs', 'args' => [(string) $failed]];
        }

        $report = $this->health->latest();
        $broken = $report === null ? 0 : count(array_filter($report['results'], static fn ($r): bool => $r->status->value === 'failed'));

        if ($broken > 0) {
            $found['health'] = ['key' => 'Admin.alerts.health', 'args' => [(string) $broken]];
        }

        if ($this->updates->isAvailable()) {
            $found['update'] = ['key' => 'Admin.alerts.update', 'args' => []];
        }

        return $found;
    }

    /** @return int how many problems were mailed (0 when nothing was due) */
    public function run(int $now): int
    {
        if (! $this->isEnabled() || ! $this->settings->isConfigured()) {
            return 0;
        }

        $problems = $this->problems($now);
        $sent     = json_decode((string) service('settings')->get('Alerts.sent'), true);
        $sent     = is_array($sent) ? array_intersect_key($sent, $problems) : [];
        $due      = array_filter($problems, static fn (string $key): bool => ! isset($sent[$key]) || $now - (int) $sent[$key] >= self::REPEAT_SECONDS, ARRAY_FILTER_USE_KEY);

        if ($due === []) {
            service('settings')->set('Alerts.sent', json_encode($sent));

            return 0;
        }

        $lines = array_map(static fn (array $p): string => '- ' . lang($p['key'], $p['args']), array_values($due));
        $text  = lang('Admin.alerts.intro') . "\n\n" . implode("\n", $lines) . "\n\n" . lang('Admin.alerts.outro') . "\n";
        $html  = '<p>' . esc(lang('Admin.alerts.intro')) . '</p><ul>' . implode('', array_map(static fn (string $l): string => '<li>' . esc(substr($l, 2)) . '</li>', $lines)) . '</ul><p>' . esc(lang('Admin.alerts.outro')) . '</p>';
        $ok    = false;

        foreach ($this->accounts->all() as $account) {
            $to = $account['isAdmin'] && ! $account['isDisabled'] ? $this->members->realEmail($account['id']) : null;

            if ($to === null) {
                continue;
            }

            try {
                $this->mail->send($to, lang('Admin.alerts.subject'), $text, $html);
                $ok = true;
            } catch (MailFailure) {
                // The mail page shows the last failure; the next run tries again.
            }
        }

        if ($ok) {
            foreach (array_keys($due) as $key) {
                $sent[$key] = $now;
            }
        }

        service('settings')->set('Alerts.sent', json_encode($sent));

        return $ok ? count($due) : 0;
    }
}
