<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Closure;
use Modules\Admin\Health\Checks\BinariesCheck;
use Modules\Admin\Health\Checks\GuessItCheck;
use Modules\Admin\Health\Checks\PhpCheck;
use Modules\Admin\Health\Status;
use Modules\Admin\Tests\Support\FakePhpRuntime;
use Modules\Admin\Tests\Support\HealthTestCase;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Tests\Support\FakeProcessRunner;

/**
 * PHP, binaries and GuessIt, all faked.
 *
 * @internal
 */
final class RuntimeChecksTest extends HealthTestCase
{
    public function testACompletePhpPasses(): void
    {
        $results = (new PhpCheck(new FakePhpRuntime()))->run();

        $this->assertSame([Status::Ok], array_values(array_unique($this->statuses($results), SORT_REGULAR)));
    }

    public function testAcceptsTheOldestSupportedPhp(): void
    {
        $php          = new FakePhpRuntime();
        $php->version = '8.3.0';

        $this->assertSame(Status::Ok, $this->statuses((new PhpCheck($php))->run())[lang('Admin.doctor.php.version')]);
    }

    public function testReportsWhatPhpLacks(): void
    {
        $php          = new FakePhpRuntime();
        $php->version = '8.2.29';
        $php->without = ['gd', 'pcntl', 'proc_open', 'argon2id', 'zend.exception_ignore_args'];

        $results  = (new PhpCheck($php))->run();
        $statuses = $this->statuses($results);

        $this->assertSame(Status::Failed, $statuses[lang('Admin.doctor.php.version')]);
        $this->assertSame(Status::Failed, $statuses[lang('Admin.doctor.php.extensions')]);
        $this->assertSame(Status::Failed, $statuses[lang('Admin.doctor.php.functions')]);
        $this->assertSame(Status::Failed, $statuses['Argon2id']);
        $this->assertSame(Status::Warning, $statuses['zend.exception_ignore_args']);
        $this->assertStringContainsString(lang('Admin.doctor.missing', ['gd, pcntl']), $this->text($results));
    }

    public function testAsksEveryBinaryForItsVersionWithArgumentArrays(): void
    {
        $processes = $this->programs();

        $results = $this->binaries($processes)->run();

        $this->assertSame(
            ['FFmpeg' => Status::Ok, 'FFprobe' => Status::Ok, 'Python' => Status::Ok, 'setpriv' => Status::Ok],
            $this->statuses($results),
        );
        $this->assertSame([
            ['/opt/ffmpeg', '-version'],
            ['/opt/ffprobe', '-version'],
            ['/opt/python', '--version'],
            ['/opt/setpriv', '--pdeathsig', 'KILL', '--', 'true'],
        ], array_column($processes->calls, 'command'));
    }

    public function testOldVersionsWarnForFfmpegAndFailForPython(): void
    {
        $results = $this->binaries($this->programs([
            '/opt/ffmpeg'  => new ProcessResult(0, "ffmpeg version 4.4.2-0ubuntu0.22.04.1 Copyright\n"),
            '/opt/ffprobe' => new ProcessResult(0, "ffprobe version N-113224-g1234abc Copyright\n"),
            '/opt/python'  => new ProcessResult(0, "Python 3.9.18\n"),
        ]))->run();

        $statuses = $this->statuses($results);
        $this->assertSame(Status::Warning, $statuses['FFmpeg']);
        $this->assertSame(Status::Warning, $statuses['FFprobe']);
        $this->assertSame(Status::Failed, $statuses['Python']);
    }

    public function testAcceptsAStaticBuildVersion(): void
    {
        $results = $this->binaries($this->programs([
            '/opt/ffmpeg' => new ProcessResult(0, "ffmpeg version n7.1 Copyright\n"),
        ]))->run();

        $this->assertSame(Status::Ok, $this->statuses($results)['FFmpeg']);
    }

    public function testAProgramThatCannotRunFailsAndABrokenSetprivOnlyWarns(): void
    {
        $processes = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === '/opt/ffmpeg') {
                throw new ProcessException('Could not start.');
            }

            return new ProcessResult(-1, '', '', timedOut: true);
        });

        $statuses = $this->statuses($this->binaries($processes)->run());

        $this->assertSame(
            ['FFmpeg' => Status::Failed, 'FFprobe' => Status::Failed, 'Python' => Status::Failed, 'setpriv' => Status::Warning],
            $statuses,
        );
    }

    public function testGuessItIsImportedByTheConfiguredPython(): void
    {
        $processes = FakeProcessRunner::returning(new ProcessResult(0, "4.5.5\n"));

        $results = (new GuessItCheck($processes, '/opt/python', ROOTPATH . 'tools/guessit_batch.py'))->run();

        $this->assertSame(
            ['GuessIt' => Status::Ok, (string) lang('Admin.doctor.guessit.script') => Status::Ok],
            $this->statuses($results),
        );
        $this->assertSame(['/opt/python', '-I', '-B', '-c'], array_slice($processes->calls[0]['command'], 0, 4));
        $this->assertStringContainsString('GuessIt: 4.5.5', $this->text($results));
    }

    public function testAFailedImportShowsTheLastLineOfTheTraceback(): void
    {
        $processes = FakeProcessRunner::returning(new ProcessResult(
            1,
            '',
            "Traceback (most recent call last):\n  File \"<string>\", line 1\nModuleNotFoundError: No module named 'guessit'\n",
        ));

        $results = (new GuessItCheck($processes, '/opt/python', '/nowhere/guessit_batch.py'))->run();

        $this->assertSame(
            ['GuessIt' => Status::Failed, (string) lang('Admin.doctor.guessit.script') => Status::Failed],
            $this->statuses($results),
        );
        $this->assertStringContainsString("No module named 'guessit'", $this->text($results));
        $this->assertStringNotContainsString('Traceback', $this->text($results));
    }

    private function binaries(FakeProcessRunner $processes): BinariesCheck
    {
        return new BinariesCheck($processes, '/opt/ffmpeg', '/opt/ffprobe', '/opt/python', '/opt/setpriv');
    }

    /**
     * @param array<string, ProcessResult> $answers replacing the healthy ones
     */
    private function programs(array $answers = []): FakeProcessRunner
    {
        $answers += [
            '/opt/ffmpeg'  => new ProcessResult(0, "ffmpeg version 7.1.5-0+deb13u1 Copyright\n"),
            '/opt/ffprobe' => new ProcessResult(0, "ffprobe version 6.1 Copyright\n"),
            '/opt/python'  => new ProcessResult(0, "Python 3.13.5\n"),
            '/opt/setpriv' => new ProcessResult(0, ''),
        ];

        return new FakeProcessRunner(Closure::fromCallable(
            static fn (array $command): ProcessResult => $answers[$command[0]],
        ));
    }
}
