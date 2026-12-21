<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Pms;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Tests\Support\TemporaryDirectory;
use Modules\Playback\Services\Sessions\WebSession;

/**
 * Accounts with libraries of scanned files in a throwaway media root, and the
 * playback endpoints as a browser and a player use them. The catalog rows are
 * written directly, with the values FFprobe reports.
 */
abstract class SessionTestCase extends IdentityTestCase
{
    /** A browser that plays MP4 and WebM with H.264 and AAC. */
    protected const BROWSER = [
        'containers' => ['mp4', 'webm'],
        'video'      => ['h264:high:5.1'],
        'audio'      => ['aac', 'opus'],
    ];

    protected TemporaryDirectory $media;
    protected string $root;
    protected string $cache;
    protected User $admin;
    protected User $ana;
    protected User $bob;
    protected Library $films;

    /** @var array<int, Profile> main profile by account id */
    protected array $profiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->media = new TemporaryDirectory();
        $this->root  = $this->media->path . '/root';
        $this->cache = $this->media->path . '/cache';

        foreach (['ana/films', 'bob/films'] as $folder) {
            mkdir($this->root . '/' . $folder, recursive: true);
        }

        mkdir($this->cache);
        $this->media->file('secret.txt', 'outside the root');

        $config             = config(Pms::class);
        $config->mediaRoots = 'main:' . $this->root;
        $config->cachePath  = $this->cache;
        $this->freshServices();

        $this->admin = $this->createAccount('keeper', AccountService::ROLE_ADMIN);
        $this->ana   = $this->createAccount('anamaria');
        $this->bob   = $this->createAccount('bogdan');

        foreach ([$this->admin, $this->ana, $this->bob] as $account) {
            $this->profiles[(int) $account->id] = $this->createProfile($account, 'Main');
        }

        // A member sees only what a grant gives: Bob starts without any, Ana gets her library below.
        $this->restrictTo($this->bob);
        $this->films = $this->libraryOf($this->ana, 'ana', 'ana/films');
    }

    protected function tearDown(): void
    {
        $this->useAnotherBrowser();
        $this->media->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['libraries', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing', 'playableFiles', 'mediaDetails', 'jobQueue', 'accounts', 'auditLog', 'grants', 'playback', 'playbackAccess', 'subtitleCache', 'hlsCache', 'watchParties'] as $name) {
            Services::resetSingle($name);
        }
    }

    protected function actorOf(User $account): Actor
    {
        return Actor::of($account);
    }

    protected function libraryOf(User $owner, string $granted, string $folder): Library
    {
        service('folderGrants')->grant($this->actorOf($this->admin), (int) $owner->id, 'main', $granted);

        $library = service('libraryAccess')->create($this->actorOf($owner), 'Films of ' . $owner->username, LibraryKind::Movies, null, 'main', $folder);

        // Ownership does not widen access (contract revision 2): a member sees a library through a grant.
        // Each member of these fixtures sees their own library only, unless a test grants more.
        if (! $owner->inGroup(AccountService::ROLE_ADMIN)) {
            $this->db->table('access_grants')->where(['user_id' => (int) $owner->id, 'scope' => 'all', 'revoked_at' => null])->update(['revoked_at' => time()]);
            service('accessGrants')->add((int) $owner->id, [['scope' => 'library', 'scope_id' => $library->id]], null, null, 'test');
        }

        return $library;
    }

    /**
     * A scanned file: the file itself, its row and its streams.
     *
     * @param list<array<string, mixed>>|null $streams null for H.264 video and stereo AAC
     */
    protected function mediaFile(string $name, ?array $streams = null, ?Library $library = null, bool $write = true): int
    {
        $library ??= $this->films;
        $folder = service('libraries')->folders($library->id)[0];

        if ($write) {
            $this->media->file('root/' . $folder->relativePath . '/' . $name, 'content of ' . $name);
        }

        $this->db->table('media_files')->insert([
            'library_folder_id' => $folder->id,
            'relative_path'     => $name,
            'size_bytes'        => 100,
            'modified_at'       => '2026-12-01 10:00:00+00',
            'container'         => str_ends_with($name, '.mkv') ? 'matroska,webm' : 'mov,mp4,m4a,3gp,3g2,mj2',
            'duration_ms'       => 600_000,
            'probed_at'         => '2026-12-01 10:00:00+00',
        ]);
        $id = (int) $this->db->insertID();

        foreach ($streams ?? [$this->video(), $this->audio(1)] as $stream) {
            $this->db->table('media_streams')->insert(['media_file_id' => $id] + $stream);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    protected function video(string $codec = 'h264', string $profile = 'High'): array
    {
        return ['stream_index' => 0, 'kind' => 'video', 'codec' => $codec, 'profile' => $profile, 'level' => 40, 'width' => 1920, 'height' => 1080, 'bit_depth' => 8, 'is_default' => true];
    }

    /** @return array<string, mixed> */
    protected function audio(int $index, string $codec = 'aac', int $channels = 2): array
    {
        return ['stream_index' => $index, 'kind' => 'audio', 'codec' => $codec, 'channels' => $channels, 'language' => 'en', 'is_default' => $index === 1];
    }

    /** @param array<string, mixed> $values */
    protected function subtitle(int $fileId, array $values): int
    {
        $this->db->table('subtitles')->insert($values + [
            'media_file_id' => $fileId,
            'source'        => 'external',
            'format'        => 'srt',
            'is_text'       => true,
            'language'      => 'en',
        ]);

        return (int) $this->db->insertID();
    }

    /** Signs in and selects the account's main profile. */
    protected function watchAs(User $account): void
    {
        $this->actingAs($account);
    }

    /** @param array<string, mixed> $body */
    protected function play(int $fileId, array $body = []): TestResponse
    {
        $response = $this->api('POST', 'api/v1/playback', $body + ['media_file_id' => $fileId, 'capabilities' => self::BROWSER]);
        $cookie   = $response->response()->getCookie(WebSession::COOKIE);

        // Kept as a browser keeps it, for the requests that follow.
        if ($cookie !== null) {
            service('superglobals')->setCookie(WebSession::COOKIE, $cookie->getValue());
        }

        return $response;
    }

    /** What follows comes from a browser without cookies of its own. */
    protected function useAnotherBrowser(): void
    {
        service('superglobals')->unsetCookie(WebSession::COOKIE);
    }

    /**
     * A session that must be created.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    protected function started(int $fileId, array $body = []): array
    {
        $response = $this->play($fileId, $body);
        $response->assertStatus(201);

        return $this->json($response);
    }

    /** A request of a player or Cast device: no cookie, no sign-in. */
    protected function fetch(string $url, string $method = 'GET'): TestResponse
    {
        $session       = $this->session;
        $this->session = [];

        try {
            return $this->send($method, ltrim($url, '/'));
        } finally {
            $this->session = $session;
        }
    }

    protected function assertServed(string $url): TestResponse
    {
        $response = $this->fetch($url);
        $response->assertStatus(200);

        return $response;
    }

    protected function assertRefused(string $url): void
    {
        $response = $this->fetch($url);
        $response->assertStatus(404);
        $response->assertHeaderMissing('X-Accel-Redirect');
    }

    protected function assertProblem(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $this->json($response)['code']);
    }

    /** @return array<string, mixed> */
    protected function sessionRow(string $id): array
    {
        return $this->db->table('playback_sessions')->where('id', $id)->get()->getRowArray();
    }
}
