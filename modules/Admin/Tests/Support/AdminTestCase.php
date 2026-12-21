<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * An administrator ("keeper"), two members with libraries, and the
 * administration pages as a browser uses them.
 */
abstract class AdminTestCase extends SessionTestCase
{
    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['settings', 'serverSettings', 'healthReports', 'setupChecklist', 'streamMonitor', 'jobMonitor', 'scanHistory', 'overview', 'jobControl', 'activity', 'accountAdministration', 'integrationKey', 'scanTrigger'] as $name) {
            Services::resetSingle($name);
        }
    }

    /**
     * Posts a form, with the account password unless told otherwise.
     *
     * @param array<string, mixed> $fields
     */
    protected function confirmed(string $path, array $fields = []): TestResponse
    {
        return $this->submit($path, $fields + ['password' => self::PASSWORD]);
    }

    protected function body(string $path): string
    {
        $response = $this->visit($path);
        $response->assertStatus(200);

        return (string) $response->response()->getBody();
    }

    /** The message flashed for the next page. */
    protected function flashed(string $key): string
    {
        return (string) ($this->session[$key] ?? '');
    }

    protected function account(int $id): ?User
    {
        return auth()->getProvider()->findById($id);
    }

    /** @return list<array<string, mixed>> */
    protected function audited(string $event): array
    {
        return $this->db->table('audit_events')->where('event', $event)->orderBy('id')->get()->getResultArray();
    }
}
