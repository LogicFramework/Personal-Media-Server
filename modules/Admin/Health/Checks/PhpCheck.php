<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\PhpRuntime;
use Modules\Admin\Health\Text;

/**
 * The PHP that runs this command. PHP-FPM has its own configuration, which a
 * command line process cannot see.
 */
final class PhpCheck implements HealthCheck
{
    public const MINIMUM_VERSION = '8.3.0';

    private const EXTENSIONS = [
        'intl', 'mbstring', 'iconv', 'sqlite3', 'curl', 'fileinfo', 'gd', 'Zend OPcache', 'pcntl', 'posix',
    ];

    /** Used by the worker and the stream supervisor; panels like to disable them. */
    private const FUNCTIONS = [
        'proc_open', 'proc_get_status', 'proc_terminate', 'proc_close',
        'pcntl_signal', 'pcntl_async_signals', 'posix_kill',
    ];

    public function __construct(private readonly PhpRuntime $php)
    {
    }

    public function label(): string
    {
        return 'PHP';
    }

    public function run(): array
    {
        $version = $this->php->version();
        $name    = Text::of('Admin.doctor.php.version');

        return [
            version_compare($version, self::MINIMUM_VERSION, '>=')
                ? CheckResult::ok($name, $version)
                : CheckResult::failed($name, Text::of('Admin.doctor.tooOld', [$version, self::MINIMUM_VERSION])),
            $this->all(
                Text::of('Admin.doctor.php.extensions'),
                self::EXTENSIONS,
                $this->php->hasExtension(...),
                'Admin.doctor.missing',
            ),
            $this->all(
                Text::of('Admin.doctor.php.functions'),
                self::FUNCTIONS,
                $this->php->hasFunction(...),
                'Admin.doctor.php.disabled',
            ),
            $this->php->hasPasswordAlgorithm('argon2id')
                ? CheckResult::ok('Argon2id', Text::of('Admin.doctor.available'))
                : CheckResult::failed('Argon2id', Text::of('Admin.doctor.php.noArgon')),
            $this->php->isEnabled('zend.exception_ignore_args')
                ? CheckResult::ok('zend.exception_ignore_args', 'On')
                : CheckResult::warning('zend.exception_ignore_args', Text::of('Admin.doctor.php.argsInTraces')),
        ];
    }

    /**
     * @param list<string>           $wanted
     * @param callable(string): bool $present
     */
    private function all(Text|string $name, array $wanted, callable $present, string $problem): CheckResult
    {
        $missing = array_values(array_filter($wanted, static fn (string $item): bool => ! $present($item)));

        return $missing === []
            ? CheckResult::ok($name, implode(', ', $wanted))
            : CheckResult::failed($name, Text::of($problem, [implode(', ', $missing)]));
    }
}
