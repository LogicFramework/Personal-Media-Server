<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Modules depend on each other only in the direction ARCHITECTURE §3 lists.
 *
 * Every PHP file of a module (classes and views, comments and tests left out)
 * is read for the names `Modules\<Other>\…`. A name the table does not allow
 * fails the test, unless it is one of the places listed in KNOWN.
 *
 * @internal
 */
final class ModuleDependenciesTest extends CIUnitTestCase
{
    /**
     * The table of ARCHITECTURE §3: module => the modules it may depend on.
     * Change both together.
     */
    private const ALLOWED = [
        'Identity'  => [],
        'Access'    => ['Identity', 'Catalog'],
        'Jobs'      => [],
        'Library'   => ['Identity', 'Jobs'],
        'Catalog'   => ['Library', 'Jobs'],
        'Metadata'  => ['Catalog', 'Jobs'],
        'Activity'  => ['Identity', 'Library', 'Catalog'],
        'Browse'    => ['Identity', 'Library', 'Catalog', 'Metadata', 'Activity'],
        'Playback'  => ['Identity', 'Jobs', 'Library', 'Catalog', 'Activity'],
        'Subtitles' => ['Identity', 'Jobs', 'Library', 'Catalog', 'Playback'],
        'Admin'     => ['Identity', 'Access', 'Jobs', 'Library', 'Catalog', 'Metadata', 'Activity', 'Browse', 'Playback', 'Subtitles'],
    ];

    /**
     * Places that go against the table today, as "From -> To: file". Nothing
     * may be added; an entry goes when its file no longer needs the other
     * module, and the test says so.
     */
    private const KNOWN = [
        // Kept on purpose (ARCHITECTURE §3, Subtitles): the "Find subtitles" panel is included as a view.
        'Browse -> Subtitles: modules/Browse/Views/files.php',
        'Playback -> Subtitles: modules/Playback/Views/player.php',

        // The administration's navigation and base controller live in Admin, above the modules that use them.
        'Access -> Admin: modules/Access/Controllers/Admin/AccessAdminController.php',
        'Access -> Admin: modules/Access/Views/admin/invitation_created.php',
        'Access -> Admin: modules/Access/Views/admin/invitation_review.php',
        'Access -> Admin: modules/Access/Views/admin/invitations.php',
        'Access -> Admin: modules/Access/Views/admin/mail.php',
        'Access -> Admin: modules/Access/Views/admin/member.php',
        'Access -> Admin: modules/Access/Views/admin/members.php',
        'Catalog -> Admin: modules/Catalog/Views/admin/file.php',
        'Catalog -> Admin: modules/Catalog/Views/admin/files.php',
        'Library -> Admin: modules/Library/Views/admin/folders.php',
        'Metadata -> Admin: modules/Metadata/Views/review.php',
        'Metadata -> Admin: modules/Metadata/Views/title.php',

        // Library's password field, used as a shared component.
        'Access -> Library: modules/Access/Views/admin/invitation_review.php',
        'Access -> Library: modules/Access/Views/admin/invitations.php',
        'Access -> Library: modules/Access/Views/admin/mail.php',
        'Access -> Library: modules/Access/Views/admin/member.php',

        // Classes of a module the table does not list.
        'Catalog -> Identity: modules/Catalog/Controllers/CorrectionController.php',
        'Catalog -> Identity: modules/Catalog/Services/FileCorrections.php',
        'Identity -> Access: modules/Identity/Controllers/AccountController.php',
        'Identity -> Access: modules/Identity/Controllers/Api/ApiController.php',
        'Metadata -> Identity: modules/Metadata/Controllers/ImageController.php',
        'Metadata -> Identity: modules/Metadata/Controllers/ReviewController.php',
        'Metadata -> Identity: modules/Metadata/Services/Artwork/ArtworkAccess.php',
        'Metadata -> Identity: modules/Metadata/Services/Review/TitleReview.php',
        'Metadata -> Library: modules/Metadata/Controllers/ImageController.php',
        'Metadata -> Library: modules/Metadata/Controllers/ReviewController.php',
        'Metadata -> Library: modules/Metadata/Services/Artwork/ArtworkAccess.php',
        'Metadata -> Library: modules/Metadata/Services/Review/TitleReview.php',
        'Playback -> Access: modules/Playback/Services/PlaybackService.php',
    ];

    public function testEveryModuleIsInTheTable(): void
    {
        $this->assertSame($this->sorted(array_keys(self::ALLOWED)), $this->modules());
    }

    public function testTheTableHasNoCycles(): void
    {
        // Admin may use every module, so nothing may use Admin; the rest must sort into layers.
        $left = self::ALLOWED;
        unset($left['Admin']);

        while ($left !== []) {
            $free = array_keys(array_filter(
                $left,
                static fn (array $needs): bool => array_intersect($needs, array_keys($left)) === [],
            ));

            $this->assertNotSame([], $free, 'A cycle among: ' . implode(', ', array_keys($left)));

            foreach ($free as $module) {
                unset($left[$module]);
            }
        }
    }

    public function testNoModuleUsesOneTheTableDoesNotAllow(): void
    {
        $new = array_values(array_diff($this->found(), self::KNOWN));

        $this->assertSame(
            [],
            $new,
            "Not allowed by ARCHITECTURE §3 (move the code, or change the table there and in this test):\n"
            . implode("\n", $new),
        );
    }

    public function testTheKnownPlacesStillExist(): void
    {
        $gone = array_values(array_diff(self::KNOWN, $this->found()));

        $this->assertSame([], $gone, "Fixed, so remove from KNOWN:\n" . implode("\n", $gone));
    }

    /** @return list<string> "From -> To: file" for every use the table does not allow */
    private function found(): array
    {
        static $found = null;

        if ($found !== null) {
            return $found;
        }

        $found = [];

        foreach ($this->modules() as $module) {
            $allowed = [$module, ...(self::ALLOWED[$module] ?? [])];

            foreach ($this->files(ROOTPATH . 'modules/' . $module) as $file) {
                foreach ($this->modulesNamedIn($file) as $other) {
                    if (! in_array($other, $allowed, true)) {
                        $path    = str_replace('\\', '/', substr($file, strlen(ROOTPATH)));
                        $found[] = $module . ' -> ' . $other . ': ' . $path;
                    }
                }
            }
        }

        return $found = $this->sorted($found);
    }

    /** @return list<string> */
    private function modules(): array
    {
        return $this->sorted(array_map('basename', glob(ROOTPATH . 'modules/*', GLOB_ONLYDIR) ?: []));
    }

    /** @return list<string> the module's PHP files, its tests left out */
    private function files(string $directory): array
    {
        $files = [];

        foreach (scandir($directory) ?: [] as $entry) {
            $path = $directory . '/' . $entry;

            if ($entry === '.' || $entry === '..' || $entry === 'Tests') {
                continue;
            }

            if (is_dir($path)) {
                $files = [...$files, ...$this->files($path)];
            } elseif (str_ends_with($entry, '.php')) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /** @return list<string> the modules a file names outside its comments */
    private function modulesNamedIn(string $file): array
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        preg_match_all('/(?<![A-Za-z0-9_])Modules\\\\+([A-Z][A-Za-z0-9]*)\\\\/', $code, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
