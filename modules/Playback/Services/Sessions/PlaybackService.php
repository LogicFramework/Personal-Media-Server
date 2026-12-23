<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

use App\Support\Demo;
use CodeIgniter\Shield\Entities\User;
use InvalidArgumentException;
use Modules\Access\Services\Members;
use Modules\Identity\Services\AuditLog;
use Modules\Identity\Services\Profile;
use Modules\Library\Markers\MediaMarkers;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\MediaDetails;
use Modules\Library\Services\PlayableFile;
use Modules\Library\Services\PlayableFiles;
use Modules\Playback\Services\Captions\ImageSubtitles;
use Modules\Playback\Services\Captions\SubtitleCache;
use Modules\Playback\Services\Cast\CastMetadata;
use Modules\Playback\Services\Cast\CastSupport;
use Modules\Playback\Services\Decision\CastDevice;
use Modules\Playback\Services\Decision\ClientProfile;
use Modules\Playback\Services\Decision\MediaInfo;
use Modules\Playback\Services\Decision\MediaInfoMapper;
use Modules\Playback\Services\Decision\PlaybackDecision;
use Modules\Playback\Services\Decision\PlaybackDecisionEngine;
use Modules\Playback\Services\Decision\PlaybackMode;
use Modules\Playback\Services\Decision\ReasonCode;
use Modules\Playback\Services\Decision\RequestedTracks;
use Modules\Playback\Services\Decision\ServerPolicy;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Grants\GrantService;
use Modules\Playback\Services\Grants\IssuedGrant;
use Modules\Playback\Services\Grants\MediaFile;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Playback\Services\Thumbnails\MediaThumbnails;

/**
 * Playback sessions of a signed-in profile: decide, grant, report, seek, stop
 * (docs/API.md, Playback). Writes rows only; FFmpeg belongs to the CLI processes.
 */
class PlaybackService
{
    public function __construct(
        private readonly GrantService $grants,
        private readonly PlaybackAccess $access,
        private readonly PlayableFiles $files,
        private readonly MediaDetails $details,
        private readonly MediaInfoMapper $mapper,
        private readonly PlaybackDecisionEngine $engine,
        private readonly SubtitleCache $subtitles,
        private readonly MediaPathResolver $paths,
        private readonly AuditLog $audit,
        private readonly int $maxStreams,
        private readonly int $streamIdleSeconds,
        private readonly int $maxStreamsPerAccount,
        private readonly CastSupport $cast,
        private readonly CastMetadata $castMetadata,
        private readonly Members $members,
        private readonly ?MediaMarkers $markers = null,
        private readonly ?MediaThumbnails $thumbnails = null,
    ) {
    }

    /**
     * @param array<string, mixed> $input      the request body
     * @param string|null          $webSession see WebSession
     *
     * @return array<string, mixed> the response body; the only place the token ever appears
     *
     * @throws PlaybackException
     */
    public function create(User $account, Profile $profile, array $input, ?string $webSession = null): array
    {
        $fileId     = $this->integer($input, 'media_file_id', 1) ?? throw PlaybackException::invalid('media_file_id');
        $startMs    = $this->integer($input, 'start_ms', 0) ?? 0;
        $audio      = $this->integer($input, 'audio_stream_index', 0);
        $subtitleId = $this->integer($input, 'subtitle_id', 1);
        $target     = $input['target'] ?? 'browser';

        if (! in_array($target, ['browser', 'cast'], true)) {
            throw PlaybackException::invalid('target');
        }

        if ($target === 'cast') {
            $this->assertCastAvailable();
        }

        $client = $target === 'cast' ? $this->castProfile($input) : $this->browserProfile($input);
        $file   = $this->playable($account, $fileId);

        if ($file->durationMs !== null && $startMs >= $file->durationMs) {
            throw PlaybackException::invalid('start_ms');
        }

        $streams = $this->details->streams($file->id);
        $rows    = array_column($this->details->subtitles($file->id), null, 'id');

        if ($audio !== null && array_filter($streams, static fn (array $s): bool => $s['kind'] === 'audio' && (int) $s['stream_index'] === $audio) === []) {
            throw PlaybackException::invalid('audio_stream_index');
        }

        $chosen = $subtitleId === null ? null : ($rows[$subtitleId] ?? throw PlaybackException::invalid('subtitle_id'));

        // Image subtitles are left to the engine; text from an unsupported place cannot be converted.
        if ($chosen !== null && MediaInfoMapper::flag($chosen['is_text']) && ! $this->subtitles->isDeliverable($chosen, $file->relativePath)) {
            throw new PlaybackException('subtitle_unavailable');
        }

        $limits      = $this->members->limitsOf((int) $account->id);
        $transcoding = TranscodeSettings::current();
        // A member's picture size cap lowers what a conversion may produce; without the right to
        // transcode, a file above the cap cannot be played at all.
        $maxHeight = $limits['max_height'] === null ? $transcoding->maxHeight : min($transcoding->maxHeight, $limits['max_height']);
        $policy    = new ServerPolicy(
            videoTranscodeEnabled: $transcoding->enabled && $limits['allow_transcoding'],
            videoTranscodeMaxHeight: $maxHeight,
        );
        $media       = $this->mapper->map($file, $streams, array_values($rows));

        // A picture subtitle in a form FFmpeg cannot draw into the video.
        if ($transcoding->enabled && $chosen !== null && ! MediaInfoMapper::flag($chosen['is_text']) && ! ImageSubtitles::accepts($chosen)) {
            throw new PlaybackException('subtitle_unavailable');
        }

        $decision = $this->engine->decide($media, $client, new RequestedTracks($audio, $subtitleId), $policy);

        $this->assertMemberAllows((int) $account->id, $limits, $media, $decision, $file->id);

        if ($decision->mode === PlaybackMode::Unplayable) {
            throw new PlaybackException(($decision->error ?? ReasonCode::VideoStreamMissing)->value);
        }

        $this->assertDirectInDemo($decision->mode->value);

        if ($decision->mode !== PlaybackMode::Direct) {
            $this->assertStreamSlot((int) $account->id, video: $decision->mode === PlaybackMode::VideoTranscode);
        }

        try {
            $grant = $this->grants->issue(
                $file->rootKey,
                $file->relativePath,
                $target,
                $decision->mode->value,
                $decision->audio?->streamIndex,
                new SessionOwner((int) $account->id, $profile->id, $file->id, $this->access->mark($account, $profile), $webSession),
                $startMs,
                $decision->audio?->channels,
                $subtitleId,
                $decision->video?->maxHeight,
            );
        } catch (InvalidArgumentException) {
            throw new PlaybackException('file_missing');
        }

        // In the demo a conversion that is done or has failed is left at that: every start would queue
        // a job. One whose file is gone is queued when the player asks for it.
        if ($chosen !== null && ! (Demo::on() && in_array($chosen['cache_status'], ['ready', 'failed'], true))) {
            $this->subtitles->request($chosen);
        }

        // Drawing a subtitle into the video converts it, which the demo refuses.
        $burnable = Demo::on() ? [] : $this->burnable($media, $client, $decision, $rows, $policy);
        $session  = $this->describe($grant, $file, $decision, $startMs, $streams, $rows, $subtitleId, $burnable);

        if ($target === 'cast') {
            $session['cast'] = $this->castDetails($account, $profile, $file, $grant->token);
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PlaybackException
     */
    public function status(User $account, Profile $profile, string $id): array
    {
        $row = $this->owned($account, $profile, $id);

        return [
            'id'            => $row->id,
            'media_file_id' => (int) $row->media_file_id,
            'target'        => $row->target,
            'mode'          => $row->mode,
            // Direct Play needs no process and is ready as soon as it exists.
            'status'           => $row->mode === 'direct' ? 'ready' : $row->status,
            'start_offset_ms'  => (int) $row->start_offset_ms,
            'actual_offset_ms' => $row->actual_offset_ms === null ? null : (int) $row->actual_offset_ms,
            // The stored message can quote paths and FFmpeg output: for operators only.
            'error'      => $row->status === 'failed' ? 'stream_failed' : null,
            'expires_at' => $this->iso(strtotime($row->expires_at)),
        ];
    }

    /**
     * Restarts an HLS session at another position. The URL stays the same.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed> as status()
     *
     * @throws PlaybackException
     */
    public function seek(User $account, Profile $profile, string $id, array $input): array
    {
        $row      = $this->owned($account, $profile, $id);
        $position = $this->integer($input, 'position_ms', 0) ?? throw PlaybackException::invalid('position_ms');

        if ($row->mode === 'direct') {
            throw new PlaybackException('not_streaming');
        }

        // A stream left from before the demo was switched on.
        $this->assertDirectInDemo($row->mode);

        $duration = $this->details->file((int) $row->media_file_id)['duration_ms'] ?? null;

        if ($duration !== null && $position >= (int) $duration) {
            throw PlaybackException::invalid('position_ms');
        }

        if (! $this->grants->canStream($row)) {
            throw new PlaybackException('file_missing');
        }

        $this->assertStreamSlot((int) $account->id, $row->id, $row->mode === PlaybackMode::VideoTranscode->value);

        if (! $this->grants->seek($row->id, $position)) {
            throw PlaybackException::notFound();
        }

        return $this->status($account, $profile, $id);
    }

    /**
     * @throws PlaybackException
     */
    public function stop(User $account, Profile $profile, string $id, string $address): void
    {
        $row = $this->owned($account, $profile, $id);

        if ($this->grants->revoke($row->id)) {
            $this->audit->record('playback.revoked', (int) $account->id, address: $address, context: [
                'reason'  => 'stopped',
                'session' => $row->id,
            ]);
        }
    }

    /**
     * The file, when this account may play it and it can be played at this moment.
     *
     * @throws PlaybackException
     */
    private function playable(User $account, int $fileId): PlayableFile
    {
        try {
            $file = $this->files->find(PlaybackAccess::actor($account), $fileId);
        } catch (LibraryException) {
            throw PlaybackException::notFound();
        }

        if ($file->status === 'missing') {
            throw new PlaybackException('file_missing');
        }

        if ($file->status !== 'present' || ! $file->isProbed) {
            throw new PlaybackException('file_not_ready');
        }

        return $this->paths->resolve($file->rootKey, $file->relativePath) === null
            ? throw new PlaybackException('file_missing')
            : $file;
    }

    private function owned(User $account, Profile $profile, string $id): object
    {
        return $this->grants->owned($id, (int) $account->id, $profile->id) ?? throw PlaybackException::notFound();
    }

    /**
     * The per-member limits (contract v2). What counts as a stream: a session of the account seen
     * within the idle window, in any mode (Direct Play too), with several sessions of one file
     * counted once so that a retry, a reload or a seek never costs a second slot. A session that
     * was abandoned without stopping frees its slot when the idle window has passed.
     *
     * @param array{max_streams: int|null, max_devices: int|null, max_height: int|null, allow_transcoding: bool, allow_download: bool} $limits
     *
     * @throws PlaybackException
     */
    private function assertMemberAllows(int $userId, array $limits, MediaInfo $media, PlaybackDecision $decision, int $fileId): void
    {
        if ($limits['max_streams'] !== null) {
            $others = array_diff($this->grants->watching($userId, $this->streamIdleSeconds), [$fileId]);

            if (count($others) >= $limits['max_streams']) {
                throw new PlaybackException('stream_limit_reached', 409);
            }
        }

        if (! $limits['allow_transcoding'] && $decision->mode === PlaybackMode::VideoTranscode) {
            throw new PlaybackException('transcoding_not_allowed', 403);
        }

        $height = $media->videoStreams[0]->height ?? null;

        if ($limits['max_height'] !== null && $height !== null && $height > $limits['max_height'] && $decision->mode !== PlaybackMode::VideoTranscode) {
            throw new PlaybackException('quality_not_allowed', 403);
        }
    }

    /**
     * The public demo plays files as they are: a stream would need FFmpeg and
     * room in the HLS cache, and a visitor must not be able to ask for either.
     *
     * @throws PlaybackException
     */
    private function assertDirectInDemo(string $mode): void
    {
        if (Demo::on() && $mode !== PlaybackMode::Direct->value) {
            throw new PlaybackException('demo_mode', 403);
        }
    }

    /**
     * Refuses early what the supervisor would only keep waiting. The supervisor
     * enforces the limit itself, so two requests passing at once do no harm.
     */
    private function assertStreamSlot(int $userId, ?string $exceptId = null, bool $video = false): void
    {
        if ($video && $this->grants->busyStreams($this->streamIdleSeconds, $exceptId, mode: PlaybackMode::VideoTranscode->value) >= TranscodeSettings::current()->maxStreams) {
            throw new PlaybackException('transcode_limit_reached');
        }

        if (
            $this->grants->busyStreams($this->streamIdleSeconds, $exceptId) >= $this->maxStreams
            // One account does not take every slot of the others.
            || $this->grants->busyStreams($this->streamIdleSeconds, $exceptId, $userId) >= $this->maxStreamsPerAccount
        ) {
            throw new PlaybackException('stream_limit_reached');
        }
    }

    /**
     * Picture subtitles this client could have drawn into the video: choosing one
     * needs a new session.
     *
     * @param array<int, array<string, mixed>> $subtitles rows by id
     *
     * @return list<int>
     */
    private function burnable(MediaInfo $media, ClientProfile $client, PlaybackDecision $decision, array $subtitles, ServerPolicy $policy): array
    {
        if (! $policy->videoTranscodeEnabled) {
            return [];
        }

        $found = [];

        foreach ($subtitles as $id => $row) {
            $tracks = new RequestedTracks($decision->audio?->streamIndex, (int) $id);

            if (ImageSubtitles::accepts($row) && $this->engine->decide($media, $client, $tracks, $policy)->mode !== PlaybackMode::Unplayable) {
                $found[] = (int) $id;
            }
        }

        return $found;
    }

    /** @throws PlaybackException */
    private function assertCastAvailable(): void
    {
        if (! $this->cast->enabled()) {
            throw new PlaybackException('cast_disabled', 403);
        }

        if ($this->cast->problem() !== null) {
            throw new PlaybackException('cast_unreachable');
        }
    }

    /**
     * What the sender passes on to the television, which has no cookie: the
     * address it can reach and a picture the grant alone opens.
     *
     * @return array<string, string|null>
     */
    private function castDetails(User $account, Profile $profile, PlayableFile $file, string $token): array
    {
        $base  = $this->cast->baseUrl();
        $about = $this->castMetadata->of(PlaybackAccess::actor($account), $profile->id, $file->id, basename($file->relativePath));

        return [
            'base_url'  => $base,
            'title'     => $about['title'],
            'subtitle'  => $about['subtitle'],
            'image_url' => $about['picture'] === null ? null : "{$base}stream/{$token}/poster",
        ];
    }

    /** @param array<string, mixed> $input */
    private function browserProfile(array $input): ClientProfile
    {
        if (! is_array($input['capabilities'] ?? null)) {
            throw PlaybackException::invalid('capabilities');
        }

        try {
            return ClientProfile::fromArray($input['capabilities']);
        } catch (InvalidArgumentException) {
            throw PlaybackException::invalid('capabilities');
        }
    }

    /**
     * Cast devices are described by server-side profiles, not by what the sender claims.
     *
     * @param array<string, mixed> $input
     */
    private function castProfile(array $input): ClientProfile
    {
        $device = $input['cast_device'] ?? $this->cast->device()->value;

        return (is_string($device) ? CastDevice::tryFrom($device) : null)?->profile()
            ?? throw PlaybackException::invalid('cast_device');
    }

    /**
     * An optional whole number; null when absent.
     *
     * @param array<string, mixed> $input
     */
    private function integer(array $input, string $key, int $minimum): ?int
    {
        $value = $input[$key] ?? null;

        if ($value !== null && (! is_int($value) || $value < $minimum)) {
            throw PlaybackException::invalid($key);
        }

        return $value;
    }

    /**
     * @param list<array<string, mixed>>       $streams
     * @param array<int, array<string, mixed>> $subtitles rows by id
     * @param list<int>                        $burnable  ids of subtitles that can be drawn into the video
     *
     * @return array<string, mixed>
     */
    private function describe(
        IssuedGrant $grant,
        PlayableFile $file,
        PlaybackDecision $decision,
        int $startMs,
        array $streams,
        array $subtitles,
        ?int $subtitleId,
        array $burnable,
    ): array {
        $base   = '/stream/' . $grant->token;
        $direct = $decision->mode === PlaybackMode::Direct;
        $audio  = [];

        foreach ($streams as $stream) {
            if ($stream['kind'] === 'audio') {
                $audio[] = [
                    'index'    => (int) $stream['stream_index'],
                    'codec'    => $stream['codec'],
                    'channels' => $stream['channels'] === null ? null : (int) $stream['channels'],
                    'language' => $stream['language'],
                    'label'    => $stream['label'],
                    'default'  => MediaInfoMapper::flag($stream['is_default']),
                    'selected' => (int) $stream['stream_index'] === $decision->audio?->streamIndex,
                ];
            }
        }

        $tracks = [];

        foreach ($subtitles as $id => $row) {
            $tracks[] = [
                'id'       => (int) $id,
                'language' => $row['language'],
                'forced'   => MediaInfoMapper::flag($row['is_forced']),
                'sdh'      => MediaInfoMapper::flag($row['is_sdh']),
                'format'   => $row['format'],
                // Null: an image subtitle, or text that cannot be converted.
                'url'      => $this->subtitles->isDeliverable($row, $file->relativePath) ? "{$base}/subtitles/{$id}.vtt" : null,
                // ASS/SSA also as ASS, which the web player draws with its styles.
                'styled_url' => $this->subtitles->isStyled($row, $file->relativePath) ? "{$base}/subtitles/{$id}.ass" : null,
                'burn_in'  => in_array((int) $id, $burnable, true),
                'selected' => (int) $id === $subtitleId,
            ];
        }

        return [
            'id'           => $grant->id,
            'mode'         => $decision->mode->value,
            'reasons'      => array_map(static fn (ReasonCode $r): string => $r->value, $decision->reasons),
            'url'          => $base . ($direct ? '/file' : '/hls/index.m3u8'),
            'content_type' => $direct
                ? (new MediaFile($file->rootKey, $file->relativePath, ''))->contentType()
                : 'application/vnd.apple.mpegurl',
            'start_offset_ms' => $startMs,
            'duration_ms'     => $file->durationMs,
            'audio_tracks'    => $audio,
            'subtitles'       => $tracks,
            // The intro and credits found by comparing the episodes of the season; null when none was.
            'markers'         => $this->markers?->of($file->id) ?? ['intro' => null, 'credits' => null],
            // Small frames to show above the seek bar, in sheets; null until they are made.
            'thumbnails'      => $this->thumbnailsOf($file->id, $base),
            'expires_at'      => $this->iso($grant->expiresAt),
        ];
    }

    /**
     * @return array{urls: list<string>, interval_ms: int, width: int, height: int, columns: int, rows: int, count: int}|null
     */
    private function thumbnailsOf(int $mediaFileId, string $base): ?array
    {
        $found = $this->thumbnails?->of($mediaFileId);

        if ($found === null) {
            return null;
        }

        $urls = [];

        for ($sheet = 1; $sheet <= $found['sheets']; $sheet++) {
            $urls[] = sprintf('%s/thumbnails/sheet-%03d.jpg', $base, $sheet);
        }

        unset($found['sheets']);

        return ['urls' => $urls] + $found;
    }

    private function iso(int $unixTime): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $unixTime);
    }
}
