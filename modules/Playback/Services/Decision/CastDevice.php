<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/**
 * Cast reference profiles from the table in docs/STREAMING.md §3.
 *
 * AC-3 and E-AC-3 are left out because passthrough needs a runtime check, and
 * HDR because it depends on the connected display.
 */
enum CastDevice: string
{
    case ChromecastWithGoogleTv = 'chromecast_google_tv';
    case GoogleTvStreamer       = 'google_tv_streamer';

    public function profile(): ClientProfile
    {
        $video = [
            new VideoCapability('h264', 'high', $this === self::GoogleTvStreamer ? 52 : 51),
            new VideoCapability('hevc', 'main10', 51),
            new VideoCapability('vp9', 'profile2'),
        ];

        if ($this === self::GoogleTvStreamer) {
            $video[] = new VideoCapability('av1', 'main', 51);
        }

        return new ClientProfile(
            containers: ['mp4', 'webm', 'mpegts', 'mp3', 'ogg', 'wav'],
            video: $video,
            audioCodecs: ['aac', 'mp3', 'opus', 'vorbis', 'flac', 'pcm_s16le', 'pcm_s24le'],
            maxHeight: 2160,
            containerExclusions: ['mpegts' => ['hevc']],
        );
    }
}
