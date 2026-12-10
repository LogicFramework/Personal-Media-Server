<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\StreamFilterTrait;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * @internal
 */
final class LibraryCommandsTest extends LibraryTestCase
{
    use StreamFilterTrait;

    public function testManagesALibraryFromTheCommandLine(): void
    {
        mkdir($this->root . '/My Movies');

        command('library:create "Home films" movies --every 60');
        $library = $this->libraries->all()[0];
        command('library:add-folder ' . $library->id . ' main "My Movies"');
        command('library:scan ' . $library->id . ' --full --accept-empty');
        command('library:list');

        $this->assertSame(['Home films', 60], [$library->name, $library->scanIntervalMinutes]);
        $this->assertStringContainsString('main:My Movies', $this->getStreamFilterBuffer());

        $payload = json_decode($this->db->table('jobs')->get()->getRowArray()['payload'], true);
        $this->assertSame([$library->id, 'full', [$this->libraries->folders($library->id)[0]->id]], [$payload['library_id'], $payload['kind'], $payload['accept_empty']]);

        command('library:remove-folder ' . $this->libraries->folders($library->id)[0]->id);
        $this->assertSame([], $this->libraries->folders($library->id));
        command('library:purge-missing ' . $library->id);
        command('library:delete ' . $library->id);

        $this->assertSame([], $this->libraries->all());
    }

    public function testReportsRefusals(): void
    {
        command('library:create Films cartoons');
        command('library:add-folder 999 main ..');
        command('library:delete abc');

        $output = $this->getStreamFilterBuffer();
        $this->assertStringContainsString(lang('Library.error.kind'), $output);
        $this->assertStringContainsString(lang('Library.error.unknownLibrary'), $output);
        $this->assertStringContainsString(lang('Library.error.id'), $output);
        $this->assertSame([], $this->libraries->all());
    }

    public function testWithSeveralFoldersTheEmptiedOneHasToBeNamed(): void
    {
        mkdir($this->root . '/one');
        mkdir($this->root . '/two');
        $library = $this->library('one');
        $second  = $this->libraries->addFolder($library->id, 'main', 'two');

        command('library:scan ' . $library->id . ' --accept-empty');
        command('library:scan ' . $library->id . ' --accept-empty 99999');

        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
        $output = $this->getStreamFilterBuffer();
        $this->assertStringContainsString(lang('Library.error.nameEmptyFolder'), $output);
        $this->assertStringContainsString(lang('Library.error.unknownFolder'), $output);

        command('library:scan ' . $library->id . ' --accept-empty ' . $second->id);

        $payload = json_decode($this->db->table('jobs')->get()->getRowArray()['payload'], true);
        $this->assertSame([$second->id], $payload['accept_empty']);
    }
}
