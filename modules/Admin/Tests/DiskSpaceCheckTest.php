<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Health\Checks\DiskSpaceCheck;
use Modules\Admin\Health\FileAccess;
use Modules\Admin\Health\Status;
use Modules\Admin\Health\Text;
use Modules\Admin\Tests\Support\FakeFileAccess;
use Modules\Admin\Tests\Support\HealthTestCase;

/**
 * @internal
 */
final class DiskSpaceCheckTest extends HealthTestCase
{
    private const GIB = 1_073_741_824;

    public function testJudgesTheRoomLeft(): void
    {
        foreach ([[20.0, Status::Ok], [4.5, Status::Warning], [0.5, Status::Failed]] as [$free, $expected]) {
            $files   = new FakeFileAccess(['/cache'], spaces: ['/app/writable' => $free * self::GIB, '/cache' => $free * self::GIB]);
            $results = (new DiskSpaceCheck($files, '/app/writable', '/cache'))->run();

            $this->assertCount(2, $results);
            $this->assertSame($expected, $results[0]->status);
            $this->assertSame(lang('Admin.doctor.disk.free', [number_format($free, 1), '100.0']), $results[1]->detail);
        }
    }

    public function testWarnsWhenTheSpaceCannotBeTold(): void
    {
        $results = (new DiskSpaceCheck(new FakeFileAccess(), '/app/writable', '/missing'))->run();

        // The missing cache directory is reported by the directory check.
        $this->assertCount(1, $results);
        $this->assertSame(Status::Warning, $results[0]->status);
    }

    public function testAsksTheRealFileSystem(): void
    {
        $space = (new FileAccess())->space(sys_get_temp_dir());

        $this->assertNotNull($space);
        $this->assertGreaterThanOrEqual($space['free'], $space['total']);
    }

    public function testARecordedLineIsRenderedInTheLanguageAskedFor(): void
    {
        $text = Text::fromArray(Text::of('Admin.doctor.missing', ["intl\n\e"])->toArray());

        $this->assertSame('missing: intl', $text->render('en'));
        $this->assertSame('lipsesc: intl', $text->render('ro'));
        $this->assertSame('/media', Text::fromArray(Text::raw('/media')->toArray())->render('ro'));
    }
}
