<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

use Closure;
use InvalidArgumentException;

/**
 * Chooses the cheapest permitted way to play a file (docs/STREAMING.md §2, §3, §6).
 * Pure: no database, no processes, no clock.
 */
final class PlaybackDecisionEngine
{
    /** Codecs that can be copied into HLS fMP4 segments. */
    private const STREAMABLE_VIDEO = ['h264', 'hevc', 'vp9', 'av1'];

    private const STREAMABLE_AUDIO = ['aac', 'mp3', 'ac3', 'eac3', 'opus', 'flac'];

    /** AAC output keeps at most 5.1. */
    private const MAX_AAC_CHANNELS = 6;

    /**
     * @throws InvalidArgumentException when a requested track is not part of the file
     */
    public function decide(
        MediaInfo $media,
        ClientProfile $client,
        RequestedTracks $requested = new RequestedTracks(),
        ServerPolicy $policy = new ServerPolicy(),
    ): PlaybackDecision {
        $defaultAudio = $this->defaultStream($media->audioStreams);
        $audio        = $this->requestedAudio($media, $requested) ?? $defaultAudio;
        $subtitle     = $this->requestedSubtitle($media, $requested);
        $video        = $this->defaultStream($media->videoStreams);

        if ($video === null) {
            return new PlaybackDecision(PlaybackMode::Unplayable, error: ReasonCode::VideoStreamMissing);
        }

        $containerOk   = $client->playsContainer($media->container, $video->codec);
        $trackOk       = $audio === $defaultAudio || $client->switchesAudioTracks;
        $videoProblems = $this->videoProblems($video, $client);
        $burnIn        = $subtitle !== null && ! $subtitle->isText;

        $transcodeVideo = $videoProblems !== [] || $burnIn;
        $transcodeAudio = $audio !== null && ! $client->playsAudio($audio->codec);
        $useHls         = ! $containerOk || ! $trackOk || $transcodeVideo || $transcodeAudio;

        // A codec the client plays from the file may still not fit into HLS fMP4.
        $audioNotStreamable = false;

        if ($useHls) {
            if (! $transcodeVideo && ! in_array($video->codec, self::STREAMABLE_VIDEO, true)) {
                $videoProblems[] = ReasonCode::VideoCodecNotStreamable;
                $transcodeVideo  = true;
            }

            if (! $transcodeAudio && $audio !== null && ! in_array($audio->codec, self::STREAMABLE_AUDIO, true)) {
                $audioNotStreamable = true;
                $transcodeAudio     = true;
            }
        }

        $reasons = [
            ...($containerOk ? [] : [ReasonCode::ContainerUnsupported]),
            ...($trackOk ? [] : [ReasonCode::AudioTrackNotDefault]),
            ...$videoProblems,
            ...($transcodeAudio ? [$audioNotStreamable ? ReasonCode::AudioCodecNotStreamable : ReasonCode::AudioCodecUnsupported] : []),
            ...($burnIn ? [ReasonCode::ImageSubtitleUnsupported] : []),
        ];

        // Converted video always comes with AAC: audio copied from before the
        // position would not match a run that starts exactly there.
        $encodeAudio = $audio !== null && ($transcodeAudio || $transcodeVideo);

        $error = ($transcodeVideo ? $this->videoTranscodeError($video, $reasons, $videoProblems, $client, $policy) : null)
            ?? ($transcodeAudio ? $this->audioTranscodeError($client, $policy) : null)
            ?? ($encodeAudio && ! $client->playsAudio('aac') ? ReasonCode::TranscodeTargetUnsupported : null);

        if ($error !== null) {
            return new PlaybackDecision(PlaybackMode::Unplayable, $reasons, error: $error);
        }

        $mode = match (true) {
            $transcodeVideo => PlaybackMode::VideoTranscode,
            $transcodeAudio => PlaybackMode::AudioTranscode,
            $useHls         => PlaybackMode::Remux,
            default         => PlaybackMode::Direct,
        };

        return new PlaybackDecision(
            $mode,
            $reasons,
            $transcodeVideo
                ? new VideoOutput($video->index, TrackAction::Transcode, $this->heightCeiling($client, $policy))
                : new VideoOutput($video->index, TrackAction::Copy),
            $audio === null ? null : $this->audioOutput($audio, $encodeAudio, $client),
            $subtitle === null ? null : new SubtitleOutput($subtitle->id, $burnIn ? SubtitleDelivery::BurnIn : SubtitleDelivery::WebVtt),
        );
    }

    /**
     * The flagged default, otherwise the first stream.
     *
     * @template T of VideoStream|AudioStream
     *
     * @param list<T> $streams
     *
     * @return T|null
     */
    private function defaultStream(array $streams): VideoStream|AudioStream|null
    {
        return $this->first($streams, static fn (VideoStream|AudioStream $s): bool => $s->isDefault)
            ?? $streams[0]
            ?? null;
    }

    private function requestedAudio(MediaInfo $media, RequestedTracks $requested): ?AudioStream
    {
        if ($requested->audioStreamIndex === null) {
            return null;
        }

        return $this->first($media->audioStreams, static fn (AudioStream $s): bool => $s->index === $requested->audioStreamIndex)
            ?? throw new InvalidArgumentException('Unknown audio stream.');
    }

    private function requestedSubtitle(MediaInfo $media, RequestedTracks $requested): ?SubtitleTrack
    {
        if ($requested->subtitleId === null) {
            return null;
        }

        return $this->first($media->subtitles, static fn (SubtitleTrack $s): bool => $s->id === $requested->subtitleId)
            ?? throw new InvalidArgumentException('Unknown subtitle.');
    }

    /**
     * array_find() needs PHP 8.4; this project also runs on 8.3.
     *
     * @template T
     *
     * @param list<T>          $items
     * @param Closure(T): bool $matches
     *
     * @return T|null
     */
    private function first(array $items, Closure $matches): mixed
    {
        foreach ($items as $item) {
            if ($matches($item)) {
                return $item;
            }
        }

        return null;
    }

    /** @return list<ReasonCode> */
    private function videoProblems(VideoStream $video, ClientProfile $client): array
    {
        $problems = [];
        $matching = array_filter($client->video, static fn (VideoCapability $c): bool => $c->coversProfile($video));

        if (! $client->decodesVideoCodec($video->codec)) {
            $problems[] = ReasonCode::VideoCodecUnsupported;
        } elseif ($matching === []) {
            $problems[] = ReasonCode::VideoProfileUnsupported;
        } elseif (array_filter($matching, static fn (VideoCapability $c): bool => $c->coversLevel($video)) === []) {
            $problems[] = ReasonCode::VideoLevelUnsupported;
        }

        if ($client->maxHeight !== null && $video->height !== null && $video->height > $client->maxHeight) {
            $problems[] = ReasonCode::VideoResolutionTooHigh;
        }

        if ($video->isHdr() && ! $client->hdr) {
            $problems[] = ReasonCode::HdrUnsupported;
        }

        return $problems;
    }

    /**
     * @param list<ReasonCode> $reasons
     * @param list<ReasonCode> $videoProblems
     */
    private function videoTranscodeError(
        VideoStream $video,
        array $reasons,
        array $videoProblems,
        ClientProfile $client,
        ServerPolicy $policy,
    ): ?ReasonCode {
        // There is no tone mapping, so HDR video is never re-encoded, whatever the policy.
        if ($video->isHdr()) {
            return in_array(ReasonCode::HdrUnsupported, $reasons, true)
                ? ReasonCode::HdrUnsupported
                : ReasonCode::HdrTranscodeUnsupported;
        }

        if (! $policy->videoTranscodeEnabled) {
            // Without other video problems, choosing another subtitle solves it.
            return $videoProblems === [] ? ReasonCode::ImageSubtitleUnsupported : ReasonCode::VideoTranscodeDisabled;
        }

        if (! $policy->allow4kTranscode && ($video->width > 2560 || $video->height > 1440)) {
            return ReasonCode::Video4kTranscodeRefused;
        }

        return $client->decodesVideoCodec('h264') ? null : ReasonCode::TranscodeTargetUnsupported;
    }

    private function audioTranscodeError(ClientProfile $client, ServerPolicy $policy): ?ReasonCode
    {
        if (! $policy->audioTranscodeEnabled) {
            return ReasonCode::AudioTranscodeDisabled;
        }

        return $client->playsAudio('aac') ? null : ReasonCode::TranscodeTargetUnsupported;
    }

    /** A smaller source is not enlarged: the conversion only ever shrinks. */
    private function heightCeiling(ClientProfile $client, ServerPolicy $policy): int
    {
        return min($policy->videoTranscodeMaxHeight, $client->maxHeight ?? $policy->videoTranscodeMaxHeight);
    }

    private function audioOutput(AudioStream $audio, bool $transcode, ClientProfile $client): AudioOutput
    {
        if (! $transcode) {
            return new AudioOutput($audio->index, TrackAction::Copy);
        }

        // Up to 5.1 where the client supports it, otherwise stereo.
        $ceiling = $client->maxAudioChannels >= self::MAX_AAC_CHANNELS ? self::MAX_AAC_CHANNELS : 2;

        return new AudioOutput($audio->index, TrackAction::Transcode, 'aac', min($audio->channels, $ceiling));
    }
}
