<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use DateTimeImmutable;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Library\Probe\MediaInfo;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Probe\StreamInfo;
use Modules\Library\Probe\StreamKind;
use Modules\Sources\Downloads\DownloadPolicy;
use Modules\Sources\Downloads\DownloadRepository;
use Modules\Sources\Downloads\DownloadWorker;
use Modules\Sources\Downloads\ImportNames;
use Modules\Sources\Downloads\ImportRoot;
use Modules\Sources\Downloads\MediaSniffer;
use Modules\Sources\Downloads\Refusal;
use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Tests\Support\FakeNetwork;
use Modules\Sources\Tracking\SeriesTracking;
use Modules\Sources\Tracking\TrackingRepository;

/**
 * Authorized downloads and import (EXT-13, T9.10): every condition of EXTERNAL-SOURCES §10,
 * no overwrite and no write outside the import root.
 *
 * @internal
 */
final class DownloadsTest extends ActivityTestCase
{
    private const URL = 'https://cdn.example.org/ember-s01e02.mp4';

    private FakeNetwork $net;
    private SourceRepository $sources;
    private DownloadRepository $tasks;
    private int $source;
    private int $item;
    private string $import;
    private string $staging;
    private string $mp4;
    private bool $moduleOn     = true;
    private bool $downloadsOn  = true;
    private int $free          = 1_000_000_000;
    private int $quota         = 1_000_000_000;
    private int $maxFile       = 10_000_000;
    private ?string $probeFails = null;
    private bool $probeHasVideo = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->import  = $this->media->path . '/import';
        $this->staging = $this->media->path . '/staging';
        mkdir($this->import);
        $this->mp4 = "\x00\x00\x00\x18ftypmp42" . str_repeat('v', 4000);

        $this->net                         = new FakeNetwork();
        $this->net->names['cdn.example.org'] = ['93.184.216.34'];
        $this->net->page('cdn.example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $this->net->page('cdn.example.org/ember-s01e02.mp4', $this->mp4, ['content-type' => 'video/mp4']);

        $this->sources = new SourceRepository($this->db);
        $this->tasks   = new DownloadRepository($this->db);

        $this->db->table('external_sources')->insert(['name' => 'Example', 'base_url' => 'https://example.org/', 'enabled' => 'true']);
        $this->source = (int) $this->db->insertID();
        $this->sources->authorizeDownload($this->source, (int) $this->admin->id, 'own_server', ['cdn.example.org']);
        $this->item = $this->recordItem('feed', self::URL);
    }

    private function recordItem(string $method, string $url, int $episode = 2): int
    {
        (new ItemRepository($this->db))->record($this->source, [new ExternalItem(ExternalItem::EPISODE, 'Ember', "https://example.org/ember/1/{$episode}", 1, $episode, new DateTimeImmutable('2026-12-01'), $url)], $method);

        return (int) $this->db->table('external_items')->where('episode_number', $episode)->get()->getRowArray()['id'];
    }

    private function worker(?string $staging = null, ?string $importPath = null, array $mediaRoots = []): DownloadWorker
    {
        $now     = 1_800_000_000;
        $fetcher = new Fetcher(new UrlPolicy(), $this->net, new AddressGuard(), $this->net, new MemoryHostLedger(), 'PersonalMediaServer', static fn (): bool => true, static function () use (&$now): int {
            return $now;
        }, static function (int $s) use (&$now): void {
            $now += $s;
        });
        $prober = new class ($this->probeFails, $this->probeHasVideo) implements MediaProber {
            public function __construct(private readonly ?string $fails, private readonly bool $video)
            {
            }

            public function probe(string $path): MediaInfo
            {
                if ($this->fails !== null) {
                    throw new ProbeException($this->fails);
                }

                return new MediaInfo('mov,mp4', 60_000, 1000, $this->video ? [new StreamInfo(0, StreamKind::Video, 'h264')] : [new StreamInfo(0, StreamKind::Audio, 'aac')]);
            }
        };

        return new DownloadWorker(
            $this->tasks,
            $this->sources,
            new DownloadPolicy(fn (): bool => $this->moduleOn, fn (): bool => $this->downloadsOn),
            $fetcher,
            $prober,
            new ImportRoot($importPath ?? $this->import, $mediaRoots),
            $staging ?? $this->staging,
            $mediaRoots,
            $this->maxFile,
            $this->quota,
            0,
            fn (string $path): int => $this->free,
        );
    }

    private function task(): array
    {
        return $this->db->table('download_tasks')->get()->getRowArray() ?? [];
    }

    private function queue(?int $item = null): int
    {
        $id = $this->tasks->request($item ?? $this->item);
        $this->assertNotNull($id);

        return $id;
    }

    /** @return list<string> every file below a folder, relative */
    private function filesIn(string $folder): array
    {
        $out = [];

        if (! is_dir($folder)) {
            return $out;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $out[] = substr($file->getPathname(), strlen($folder) + 1);
        }

        sort($out);

        return $out;
    }

    private function nothingRequested(): void
    {
        $this->assertSame([], array_filter($this->net->urls(), static fn (string $u): bool => str_contains($u, 'ember-s01e02')), 'the file was not requested');
    }

    public function testAnAuthorizedDownloadEndsInTheImportRootUnderANewName(): void
    {
        $id = $this->queue();

        $this->assertSame(DownloadWorker::COMPLETED, $this->worker()->run($id));

        $this->assertSame(['Ember/Season 01/Ember - S01E02.mp4'], $this->filesIn($this->import));
        $this->assertSame($this->mp4, file_get_contents($this->import . '/Ember/Season 01/Ember - S01E02.mp4'));
        $this->assertSame([], $this->filesIn($this->staging), 'nothing is left in staging');
        $task = $this->task();
        $this->assertSame(['completed', strlen($this->mp4), hash('sha256', $this->mp4), 'Ember/Season 01/Ember - S01E02.mp4'], [$task['status'], (int) $task['size_bytes'], $task['sha256'], $task['destination_path']]);
    }

    public function testNothingRunsWhileTheModuleOrDownloadsAreOff(): void
    {
        $id             = $this->queue();
        $this->moduleOn = false;
        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::MODULE_OFF, $this->task()['error']);

        $this->db->table('download_tasks')->update(['status' => 'queued']);
        $this->moduleOn    = true;
        $this->downloadsOn = false;
        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::DOWNLOADS_OFF, $this->task()['error']);
        $this->nothingRequested();
        $this->assertSame([], $this->filesIn($this->import));
    }

    public function testASourceWithoutTheAdministratorsDecisionIsRefused(): void
    {
        $id = $this->queue();
        $this->sources->revokeDownload($this->source);

        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::NOT_AUTHORIZED, $this->task()['error']);

        // A flag without a recorded basis does not count either.
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->db->table('external_sources')->where('id', $this->source)->update(['download_authorized' => 'true', 'authorization_basis' => null]);
        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::NO_BASIS, $this->task()['error']);
        $this->nothingRequested();
    }

    public function testAuthorizingNeedsABasisAndRealHosts(): void
    {
        foreach ([['gift', ['cdn.example.org']], ['own_server', []], ['own_server', ['localhost']], ['own_server', ['https://cdn.example.org/x']], ['own_server', ['10.0.0.1']]] as [$basis, $hosts]) {
            try {
                $this->sources->authorizeDownload($this->source, (int) $this->admin->id, $basis, $hosts);
                $this->fail('accepted ' . $basis . ' ' . implode(',', $hosts));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(['cdn.example.org'], $this->sources->downloadTerms($this->source)['hosts']);
    }

    public function testAnAddressFromHtmlRulesNeedsApprovalEachTime(): void
    {
        $rules = $this->recordItem('rules', self::URL, 3);
        $id    = $this->queue($rules);
        $this->assertSame('awaiting_approval', $this->task()['status']);
        $this->assertSame(DownloadWorker::SKIPPED, $this->worker()->run($id), 'it waits');

        // Forced into the queue without approval, the policy still refuses.
        $this->db->table('download_tasks')->where('id', $id)->update(['status' => 'queued']);
        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::NOT_APPROVED, $this->db->table('download_tasks')->where('id', $id)->get()->getRowArray()['error']);

        $other = $this->recordItem('rules', self::URL, 4);
        $again = $this->queue($other);
        $this->tasks->approve($again, (int) $this->admin->id);
        $this->assertSame(DownloadWorker::COMPLETED, $this->worker()->run($again));

        // Addresses from the source's own interface need none.
        $this->assertFalse(DownloadPolicy::needsApproval('feed'));
        $this->assertFalse(DownloadPolicy::needsApproval('api'));
        $this->assertFalse(DownloadPolicy::needsApproval('wordpress'));
        $this->assertTrue(DownloadPolicy::needsApproval('structured'));
        $this->assertTrue(DownloadPolicy::needsApproval(null));
    }

    public function testTheHostMustBeOnTheDownloadListAndPassTheFetcherChecks(): void
    {
        $other = $this->recordItem('feed', 'https://elsewhere.example.net/ember.mp4', 5);
        $id    = $this->queue($other);

        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::HOST_NOT_ALLOWED, $this->db->table('download_tasks')->where('id', $id)->get()->getRowArray()['error']);
        $this->assertSame([], $this->net->requests, 'no request at all');

        // A listed host that resolves to a private address is stopped by the fetcher.
        $this->net->names['cdn.example.org'] = ['10.0.0.5'];
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($this->queue()));
        $this->assertSame('address_refused', $this->db->table('download_tasks')->where('external_item_id', $this->item)->get()->getRowArray()['error']);
        $this->assertSame([], $this->filesIn($this->import));
    }

    public function testSizeQuotaAndFreeSpaceAreChecked(): void
    {
        $id = $this->queue();

        $this->quota = 100;
        $this->db->table('download_tasks')->update(['status' => 'queued']);
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id), 'the file is larger than what the quota leaves');
        $this->assertSame('too_large', $this->task()['error']);

        $this->quota = 1_000_000;
        $this->free  = 0;
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->assertSame(DownloadWorker::REFUSED, $this->worker()->run($id));
        $this->assertSame(Refusal::NO_ROOM, $this->task()['error']);

        $this->free    = 1_000_000_000;
        $this->maxFile = 1000;
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id), 'the single file limit');

        $this->assertSame([], $this->filesIn($this->import));
        $this->assertSame([], $this->filesIn($this->staging));
    }

    public function testWhatIsNotMediaNeverReachesTheImportRoot(): void
    {
        // A web page served as a video.
        $this->net->page('cdn.example.org/ember-s01e02.mp4', '<html><body>Please sign in</body></html>', ['content-type' => 'video/mp4']);
        $id = $this->queue();
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id));
        $this->assertSame('not_media', $this->task()['error']);

        // Media bytes that FFprobe does not accept.
        $this->net->page('cdn.example.org/ember-s01e02.mp4', $this->mp4, ['content-type' => 'video/mp4']);
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->probeFails = 'invalid data';
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id));

        // A file without a video stream.
        $this->probeFails    = null;
        $this->probeHasVideo = false;
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id));
        $this->assertSame('not_media', $this->task()['error']);

        // A published checksum that does not match.
        $this->probeHasVideo = true;
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null, 'expected_sha256' => str_repeat('a', 64)]);
        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($id));
        $this->assertSame('checksum', $this->task()['error']);

        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null, 'expected_sha256' => hash('sha256', $this->mp4)]);
        $this->assertSame(DownloadWorker::COMPLETED, $this->worker()->run($id));

        $this->assertSame(['Ember/Season 01/Ember - S01E02.mp4'], $this->filesIn($this->import));
        $this->assertSame([], $this->filesIn($this->staging));
    }

    public function testAnImportedFileIsNeverOverwritten(): void
    {
        mkdir($this->import . '/Ember/Season 01', 0775, true);
        file_put_contents($this->import . '/Ember/Season 01/Ember - S01E02.mp4', 'precious');

        $this->assertSame(DownloadWorker::COMPLETED, $this->worker()->run($this->queue()));

        $this->assertSame('precious', file_get_contents($this->import . '/Ember/Season 01/Ember - S01E02.mp4'));
        $this->assertSame($this->mp4, file_get_contents($this->import . '/Ember/Season 01/Ember - S01E02 (1).mp4'));
        $this->assertSame('Ember/Season 01/Ember - S01E02 (1).mp4', $this->task()['destination_path']);
    }

    public function testNothingIsWrittenOutsideTheImportRoot(): void
    {
        // Names cannot climb out: separators and dots are removed from every part.
        $this->assertSame('Evil', ImportNames::clean('../../Evil'));
        $this->assertSame(['folder' => 'etc passwd/Season 01', 'base' => 'etc passwd - S01E02'], ImportNames::of('episode', '/etc/passwd', 1, 2));
        $this->assertSame('item', ImportNames::clean('..'));

        // A link inside the root that points outside is not followed.
        $outside = $this->media->path . '/outside';
        mkdir($outside);
        symlink($outside, $this->import . '/Ember');

        $this->assertSame(DownloadWorker::FAILED, $this->worker()->run($this->queue()));
        $this->assertSame([], $this->filesIn($outside), 'nothing was created behind the link');
        $this->assertSame([], $this->filesIn($this->staging));

        // Neither can the media roots or anything else be touched: only new files below the import root exist.
        $this->assertSame([], $this->filesIn($this->root . '/ana/films'));
    }

    public function testTheImportRootAndStagingMustNotTouchAMediaRoot(): void
    {
        $id = $this->queue();

        // Staging inside a media root.
        $inside = $this->root . '/ana/films/staging';
        $this->assertSame(DownloadWorker::REFUSED, $this->worker($inside, null, [$this->root . '/ana/films'])->run($id));
        $this->assertSame(Refusal::IMPORT_ROOT, $this->task()['error']);

        // An import root that holds another media root.
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->assertSame(DownloadWorker::REFUSED, $this->worker(null, $this->root, [$this->root . '/ana/films'])->run($id));
        $this->assertSame(Refusal::IMPORT_ROOT, $this->task()['error']);

        // No import root set.
        $this->db->table('download_tasks')->update(['status' => 'queued', 'error' => null]);
        $this->assertSame(DownloadWorker::REFUSED, $this->worker(null, '')->run($id));
        $this->assertSame([], $this->filesIn($this->root . '/ana/films'));
        $this->nothingRequested();
    }

    public function testTheImportRootMayItselfBeAMediaRoot(): void
    {
        $this->assertSame(DownloadWorker::COMPLETED, $this->worker(null, null, [$this->import])->run($this->queue()));
    }

    public function testOnlyFollowedMissingEpisodesOfAuthorizedSourcesAreQueuedAutomatically(): void
    {
        $tracking = new SeriesTracking(new TrackingRepository($this->db));
        $profile  = $this->profiles[(int) $this->ana->id]->id;
        $tracking->follow($profile, null, 'Ember');
        $tracking->refreshAll();

        $this->assertSame(1, $this->tasks->queueWanted());
        $this->assertSame('queued', $this->task()['status'], 'a feed address needs no approval');
        $this->assertSame(0, $this->tasks->queueWanted(), 'one task per item');

        // Not authorized: nothing new.
        $this->db->table('download_tasks')->where('id >', 0)->delete();
        $this->sources->revokeDownload($this->source);
        $this->assertSame(0, $this->tasks->queueWanted());

        // Authorized again, but the episode is in the library already: nothing.
        $this->sources->authorizeDownload($this->source, (int) $this->admin->id, 'own_server', ['cdn.example.org']);
        $show = $this->show('Ember', ['1x2']);
        $tracking->follow($profile, $show['id']);
        $tracking->refreshAll();
        $this->assertSame(0, $this->tasks->queueWanted());
    }

    public function testTheSnifferReadsTheContentNotTheName(): void
    {
        $sniffer = new MediaSniffer();
        $write   = fn (string $bytes): string => $this->media->file('s/' . bin2hex(random_bytes(4)) . '.mp4', $bytes);

        $this->assertSame('mp4', $sniffer->extension($write("\x00\x00\x00\x18ftypisom" . str_repeat('x', 20))));
        $this->assertSame('mkv', $sniffer->extension($write("\x1A\x45\xDF\xA3" . str_repeat("\x00", 60) . 'matroska')));
        $this->assertSame('webm', $sniffer->extension($write("\x1A\x45\xDF\xA3\x42\x82\x84webm")));
        $this->assertSame('avi', $sniffer->extension($write('RIFF' . "\x00\x00\x00\x00" . 'AVI LIST')));
        $this->assertNull($sniffer->extension($write('<html>video.mp4</html>')));
        $this->assertNull($sniffer->extension($write('')));
    }
}
