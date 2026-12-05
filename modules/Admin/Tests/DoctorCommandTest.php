<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;
use Config\Services as AppServices;
use Modules\Admin\Commands\Doctor as DoctorCommand;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Doctor;
use Modules\Admin\Tests\Support\FakeCheck;
use Modules\Admin\Tests\Support\HealthTestCase;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Tests\Support\FakeProcessRunner;
use RuntimeException;

/**
 * @internal
 */
final class DoctorCommandTest extends HealthTestCase
{
    use StreamFilterTrait;

    protected function tearDown(): void
    {
        // Injected fakes must not reach the tests that follow.
        $this->resetServices();

        parent::tearDown();
    }

    public function testSucceedsWhenNothingFailed(): void
    {
        $exit = $this->runWith(new Doctor([new FakeCheck([
            CheckResult::ok('First', 'fine'),
            CheckResult::warning('Second', 'look here'),
            CheckResult::skipped('Third', 'not used'),
        ])]));

        $output = $this->getStreamFilterBuffer();
        $this->assertSame(EXIT_SUCCESS, $exit);
        $this->assertStringContainsString('First: fine', $output);
        $this->assertStringContainsString('Second: look here', $output);
        $this->assertStringContainsString(lang('Admin.doctor.summary', ['1', '1', '0', '1']), $output);
    }

    public function testFailsWhenAnyCheckFailed(): void
    {
        $exit = $this->runWith(new Doctor([
            new FakeCheck([CheckResult::ok('First', 'fine')]),
            new FakeCheck([CheckResult::failed('Second', 'broken')]),
        ]));

        $this->assertSame(EXIT_ERROR, $exit);
        $this->assertStringContainsString('Second: broken', $this->getStreamFilterBuffer());
    }

    public function testABrokenCheckFailsWithoutStoppingTheOthersOrShowingItsMessage(): void
    {
        $exit = $this->runWith(new Doctor([
            new FakeCheck(failure: new RuntimeException('password=hunter2-secret')),
            new FakeCheck([CheckResult::ok('After', 'still ran')]),
        ]));

        $output = $this->getStreamFilterBuffer();
        $this->assertSame(EXIT_ERROR, $exit);
        $this->assertStringContainsString('Fake area: ' . lang('Admin.doctor.checkBroke', [RuntimeException::class]), $output);
        $this->assertStringContainsString('After: still ran', $output);
        $this->assertStringNotContainsString('hunter2', $output);
    }

    public function testSecretsAndControlCharactersNeverReachTheOutput(): void
    {
        $doctor = new Doctor(
            [new FakeCheck([CheckResult::failed('Program', "said \e[31mtoken-0123456789\nand more " . str_repeat('x', 500))])],
            ['token-0123456789', ''],
        );

        $detail = $doctor->examine()[0]->detail;

        $this->assertStringStartsWith('said [31m[redacted] and more x', $detail);
        $this->assertStringNotContainsString("\e", $detail);
        $this->assertLessThanOrEqual(300, mb_strlen($detail));
    }

    public function testTheAssembledDoctorRunsProgramsOnlyThroughTheProcessRunner(): void
    {
        $processes = FakeProcessRunner::returning(new ProcessResult(1, '', 'not here'));
        AppServices::injectMock('processRunner', $processes);

        $results = Services::doctor(false)->examine();

        $this->assertNotEmpty($processes->calls);

        foreach ($processes->calls as $call) {
            $this->assertTrue(array_is_list($call['command']));
            $this->assertSame('', $call['input']);
        }

        $password = (string) config(Database::class)->tests['password'];

        if ($password !== '') {
            $this->assertStringNotContainsString($password, $this->text($results));
        }
    }

    private function runWith(Doctor $doctor): int
    {
        AppServices::injectMock('doctor', $doctor);

        return (new DoctorCommand(service('logger'), service('commands')))->run([]);
    }
}
