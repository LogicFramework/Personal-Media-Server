<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use App\Controllers\BaseController;
use App\Support\Demo;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\LibraryException;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Cast\CastSupport;
use Modules\Playback\Services\Sessions\PlaybackAccess;
use Modules\Playback\Services\Sessions\PlaybackException;
use Modules\Playback\Services\Decision\PreferredTracks;
use Modules\Playback\Services\Remote\WatchParties;
use Modules\Playback\Services\Sessions\WebSession;

/**
 * The web player page of one scanned file. The page itself holds no grant: its
 * scripts create the session through /api/v1/playback.
 */
class PlayerController extends BaseController
{
    public function show(string $id): string
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();
        // Longer numbers than any id would overflow, in PHP and in SQLite.
        $fileId = strlen($id) <= 18 ? (int) $id : 0;

        try {
            $file = service('playableFiles')->find(PlaybackAccess::actor($account), $fileId);
        } catch (LibraryException) {
            // Unknown, not shared with this account or disabled: the same answer.
            throw PageNotFoundException::forPageNotFound();
        }

        // A file that is missing or not read yet gets a page too: the player says why.
        $name = basename($file->relativePath);
        // The route filter guarantees a selected profile.
        $profile = service('activeProfile')->current($account);
        $opening = service('viewing')->opening($profile->id, $file->id);
        $around  = service('nextUp')->neighbours(PlaybackAccess::actor($account), $profile->id, $file->id);
        $page    = $this->titlePage($account, $opening['title_id']);
        $details = service('mediaDetails');
        $streams = $details->streams($file->id);
        $cache   = Services::subtitleCache();
        $audio   = PreferredTracks::audio($profile, $streams);
        $cast = $this->cast();
        $party = $this->party($account, $profile, $file->id);
        // Styled ASS/SSA subtitles: JASSUB checks for WebAssembly on this page before its worker
        // compiles libass. Only this page, and never 'unsafe-eval' (docs/SECURITY.md).
        $this->response->getCSP()->addScriptSrc('wasm-unsafe-eval');
        // So that two sessions opened at once already carry the same one (WebSession).
        WebSession::remember($this->request, $this->response);

        return view('Modules\Playback\Views\player', [
            'title'   => $page['heading'] ?? $name,
            'name'    => $page['heading'] ?? $name,
            'fileId'  => $file->id,
            'back'    => $page === null
                ? ['url' => '/libraries/' . (int) $details->file($file->id)['library_id'], 'label' => lang('Playback.player.back')]
                : ['url' => $page['url'], 'label' => lang('Playback.player.backToTitle')],
            // The tracks the profile prefers; null leaves the file as it is.
            'audioIndex' => $audio,
            'subtitleId' => PreferredTracks::subtitle(
                $profile,
                $streams,
                $details->subtitles($file->id),
                static fn (array $row): bool => $cache->isDeliverable($row, $file->relativePath),
                $audio,
            ),
            'startMs' => $opening['position_ms'],
            // What the player asks about when the file ends (docs/API.md, Activity).
            'titleId'        => $opening['title_id'],
            'cover'          => service('playerCover')->urlOf(PlaybackAccess::actor($account), $opening['title_id']),
            'cast'           => $cast,
            'nextPartFileId' => $opening['next_part_file_id'],
            // The episodes either side, when the file plays an episode of a show.
            'previous'       => $this->episodeLink($around['previous']),
            'next'           => $this->episodeLink($around['next']),
            // The watch party this page plays in, when it was opened from one; null otherwise.
            'party'          => $party,
            // The person listens with night mode; the player turns it on with the first click.
            'nightAudio'     => $profile->nightAudio,
        ]);
    }

    /**
     * What the page needs for casting; null when it is switched off. Only when a
     * television could reach this server does the page's policy allow Google's script.
     *
     * @return array{problem: string|null, baseUrl: string}|null
     */
    private function cast(): ?array
    {
        $support = Services::castSupport();

        if (! $support->enabled()) {
            return null;
        }

        $problem = $support->problem();

        if ($problem === null) {
            $support->allow($this->response->getCSP());
        }

        return ['problem' => $problem, 'baseUrl' => $support->baseUrl()];
    }

    /** The code of the party asked for, once the account is in it and it plays this file. */
    private function party(User $account, Profile $profile, int $fileId): ?string
    {
        $code = $this->request->getGet('party');

        // There are no watch parties in the public demo.
        if (Demo::on() || ! is_string($code) || ! WatchParties::isCode($code)) {
            return null;
        }

        try {
            return service('watchParties')->join($account, $profile, $code) === $fileId ? $code : null;
        } catch (PlaybackException) {
            return null;
        }
    }

    /**
     * The movie or show page the file belongs to, and what is being watched.
     *
     * @return array{url: string, heading: string}|null null for a file without a title
     */
    private function titlePage(User $account, ?int $titleId): ?array
    {
        $found = $titleId === null
            ? null
            : (service('catalog')->contexts(PlaybackAccess::actor($account), [$titleId])[$titleId] ?? null);

        if ($found === null || trim($found->top->name) === '') {
            return null;
        }

        $title = $found->title;
        $url   = '/titles/' . $found->top->id;

        if ($title->id === $found->top->id) {
            return ['url' => $url, 'heading' => $found->top->name];
        }

        $episode = lang('Playback.player.episodeLabel', [(string) $title->seasonNumber, (string) $title->episodeNumber]);

        return [
            'url'     => $url . '?season=' . (int) $title->seasonNumber . '#episode-' . $title->id,
            'heading' => implode(' · ', array_filter([$found->top->name, $episode, trim($title->name)])),
        ];
    }

    /**
     * @param array<string, mixed>|null $entry
     *
     * @return array{fileId: int, label: string}|null null when there is no such episode or no file to play
     */
    private function episodeLink(?array $entry): ?array
    {
        if ($entry === null || $entry['media_file_id'] === null) {
            return null;
        }

        $title = $entry['title'];
        $name  = trim((string) $title['name']);
        $label = lang('Playback.player.episodeLabel', [(string) $title['season_number'], (string) $title['episode_number']]);

        return ['fileId' => (int) $entry['media_file_id'], 'label' => $name === '' ? $label : $label . ' · ' . $name];
    }
}
