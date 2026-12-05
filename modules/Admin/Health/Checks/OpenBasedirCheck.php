<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\PhpRuntime;
use Modules\Admin\Health\Text;
use Modules\Library\Support\OpenBasedir;

/**
 * An open_basedir that keeps PHP from the application, the cache or a media
 * root. This process sees the command line PHP and the site's .user.ini files;
 * a restriction set for PHP-FPM or in Nginx cannot be seen from here.
 */
final class OpenBasedirCheck implements HealthCheck
{
    /**
     * @param array<string, string> $needed     absolute paths PHP must reach, by name
     * @param string                $publicIni  the .user.ini PHP-FPM reads for the front controller
     * @param string                $projectIni one above the document root, which aaPanel may write
     */
    public function __construct(
        private readonly FileAccess $files,
        private readonly PhpRuntime $php,
        private readonly array $needed,
        private readonly string $publicIni,
        private readonly string $projectIni,
    ) {
    }

    public function label(): string
    {
        return 'open_basedir';
    }

    public function run(): array
    {
        $results = [];
        $command = $this->php->openBasedir();

        if ($command !== '') {
            $results[] = $this->judge(Text::of('Admin.doctor.basedir.commandName'), $command, false);
        }

        foreach ([$this->publicIni, $this->projectIni] as $file) {
            $setting = $this->setting($file);

            // PHP does not read the one above the document root by itself.
            if ($setting !== '') {
                $results[] = $this->judge(Text::of('Admin.doctor.basedir.name', [$file]), $setting, $file !== $this->publicIni);
            }
        }

        return $results === []
            ? [CheckResult::ok($this->label(), Text::of('Admin.doctor.basedir.none'))]
            : $results;
    }

    private function setting(string $file): string
    {
        $content = $this->files->read($file);
        $values  = $content === null ? false : @parse_ini_string($content, false, INI_SCANNER_RAW);

        return $values === false ? '' : trim((string) ($values['open_basedir'] ?? ''), " \t\"'");
    }

    private function judge(Text $name, string $setting, bool $uncertain): CheckResult
    {
        // PHP compares paths with their links resolved.
        $entries = implode(PATH_SEPARATOR, array_map(
            fn (string $entry): string => $this->files->realPath($entry) ?? $entry,
            explode(PATH_SEPARATOR, $setting),
        ));
        $blocked = [];

        foreach ($this->needed as $what => $path) {
            if (! OpenBasedir::allows($entries, $this->files->realPath($path) ?? $path)) {
                $blocked[] = "{$what} ({$path})";
            }
        }

        if ($blocked === []) {
            return CheckResult::ok($name, Text::of('Admin.doctor.basedir.allows'));
        }

        $detail = Text::of('Admin.doctor.basedir.blocks', [implode(', ', $blocked)]);

        return $uncertain ? CheckResult::warning($name, $detail) : CheckResult::failed($name, $detail);
    }
}
