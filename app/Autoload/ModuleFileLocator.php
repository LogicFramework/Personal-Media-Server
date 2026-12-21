<?php

declare(strict_types=1);

namespace App\Autoload;

use CodeIgniter\Autoloader\FileLocator;

/**
 * The framework asks every namespace for every file it discovers: a helper, a
 * language file or Config/Events.php costs one file system call per module,
 * on every request. Here a module is only asked for what it can hold. Nothing
 * is stored; the app, the framework and the packages are searched as before.
 *
 * The rules are the layout of modules/. ModuleFileLocatorTest fails when a
 * module gains a file they would miss.
 */
final class ModuleFileLocator extends FileLocator
{
    /**
     * Files under Config/ and the modules that have one: those discovery looks
     * for, and configurations not named after their module.
     */
    public const CONFIG_FILES = [
        'Events'    => ['Access', 'Activity', 'Admin', 'Catalog', 'Discovery', 'Metadata', 'Playback'],
        'Filters'   => [],
        'Registrar' => ['Admin', 'Catalog', 'Discovery', 'Library', 'Metadata', 'Playback', 'Subtitles'],
        'Routes'    => ['Access', 'Activity', 'Admin', 'Browse', 'Catalog', 'Discovery', 'Identity', 'Library', 'Metadata', 'Playback', 'Subtitles'],
        'Services'  => ['Access', 'Activity', 'Admin', 'Browse', 'Catalog', 'Discovery', 'Identity', 'Jobs', 'Library', 'Metadata', 'Playback', 'Subtitles'],
        'Streams'   => ['Playback'],
        'Subtitles' => ['Playback', 'Subtitles'],
    ];

    private const MODULE_PREFIX = 'Modules\\';

    /** The modules worth asking during a search; null outside one, and when unknown. */
    private ?array $modules = null;

    public function search(string $path, string $ext = 'php', bool $prioritizeApp = true): array
    {
        $this->modules = $this->modulesThatMayHold($path);

        try {
            return parent::search($path, $ext, $prioritizeApp);
        } finally {
            $this->modules = null;
        }
    }

    protected function getNamespaces()
    {
        $namespaces = parent::getNamespaces();

        if ($this->modules === null) {
            return $namespaces;
        }

        return array_values(array_filter(
            $namespaces,
            fn (array $namespace): bool => ! str_starts_with($namespace['prefix'], self::MODULE_PREFIX)
                || in_array(substr($namespace['prefix'], strlen(self::MODULE_PREFIX)), $this->modules, true),
        ));
    }

    /**
     * @return list<string>|null null to ask every module
     */
    private function modulesThatMayHold(string $path): ?array
    {
        $parts = explode('/', str_replace('\\', '/', $path));
        $name  = basename((string) end($parts), '.php');

        return match ($parts[0]) {
            // Modules have no helpers.
            'Helpers' => [],
            // Language/<locale>/<Module>.php; Access also has files named after its pages (AccessAdmin.php).
            'Language' => [$name, 'Access'],
            // Otherwise a module's own settings, Config/<Module>.php.
            'Config' => self::CONFIG_FILES[$name] ?? [$name],
            default => null,
        };
    }
}
