<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use LogicException;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Library\Process\ProcessException;
use RuntimeException;

/**
 * @internal
 */
final class NativeProcessRunnerTest extends CIUnitTestCase
{
    public function testArgumentsAreNeverInterpretedByAShell(): void
    {
        $argument = '$(id); rm -rf / && echo "x" | cat > y \'z\'';
        $result   = (new NativeProcessRunner())->run([PHP_BINARY, '-r', 'echo $argv[1];', '--', $argument]);

        $this->assertTrue($result->succeeded());
        $this->assertSame($argument, $result->stdout);
    }

    public function testLargeInputAndOutputDoNotDeadlock(): void
    {
        $input  = str_repeat("a line of input\n", 100_000);
        $result = (new NativeProcessRunner())->run(
            [PHP_BINARY, '-r', 'while (! feof(STDIN)) { $c = fread(STDIN, 4096); echo $c; fwrite(STDERR, $c); }'],
            $input,
        );

        $this->assertSame(0, $result->exitCode);
        $this->assertSame($input, $result->stdout);
        $this->assertLessThanOrEqual(65536, strlen($result->stderr));
    }

    public function testChildThatIgnoresItsInputIsNotAnError(): void
    {
        $result = (new NativeProcessRunner())->run([PHP_BINARY, '-r', 'exit(3);'], str_repeat('x', 1_000_000));

        $this->assertSame(3, $result->exitCode);
        $this->assertFalse($result->succeeded());
    }

    public function testSlowProcessIsKilled(): void
    {
        $started = microtime(true);
        $result  = (new NativeProcessRunner())->run([PHP_BINARY, '-r', 'sleep(30);'], timeoutSeconds: 0.5);

        $this->assertTrue($result->timedOut);
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function testOutputIsCapped(): void
    {
        $result = (new NativeProcessRunner())->run(
            [PHP_BINARY, '-r', 'while (true) { echo str_repeat("x", 8192); }'],
            timeoutSeconds: 20,
            maxOutputBytes: 100_000,
        );

        $this->assertTrue($result->outputExceeded);
    }

    public function testMissingBinaryIsReported(): void
    {
        try {
            $result = (new NativeProcessRunner())->run(['/nonexistent/binary']);
        } catch (ProcessException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertSame(127, $result->exitCode);
    }

    /**
     * A worker told to stop gets a signal while it waits for FFprobe.
     */
    public function testASignalDoesNotBreakTheWait(): void
    {
        if (! function_exists('pcntl_alarm')) {
            $this->markTestSkipped('Needs the pcntl extension.');
        }

        $signalled = false;
        $async     = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use (&$signalled): void {
            $signalled = true;
        }, false);

        try {
            pcntl_alarm(1);
            $result = (new NativeProcessRunner())->run([PHP_BINARY, '-r', 'usleep(1500000); echo "done";']);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }

        $this->assertTrue($signalled);
        $this->assertSame('done', $result->stdout);
    }

    public function testTheWaitCanBeCalledOffAndTheProgramIsKilled(): void
    {
        $calls   = 0;
        $started = microtime(true);
        $runner  = new NativeProcessRunner(whileWaiting: static function () use (&$calls): void {
            if (++$calls === 3) {
                throw new RuntimeException('The job was cancelled.');
            }
        });

        try {
            $runner->run([PHP_BINARY, '-r', 'sleep(30);'], timeoutSeconds: 20);
            $this->fail('The callback must stop the wait.');
        } catch (RuntimeException $e) {
            $this->assertSame('The job was cancelled.', $e->getMessage());
        }

        $this->assertSame(3, $calls);
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function testRefusesToRunOutsideTheCommandLine(): void
    {
        $this->expectException(LogicException::class);

        (new NativeProcessRunner('fpm-fcgi'))->run([PHP_BINARY, '-v']);
    }
}
