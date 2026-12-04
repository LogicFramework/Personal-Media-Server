<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** Normalizes the codec, profile and container spellings of FFprobe and clients. */
final class CodecName
{
    private const CODEC_ALIASES = ['h265' => 'hevc', 'avc' => 'h264', 'ec3' => 'eac3'];

    private const CONTAINER_ALIASES = ['matroska' => 'mkv', 'mp2t' => 'mpegts', 'ts' => 'mpegts', 'm4v' => 'mp4'];

    public static function codec(string $codec): string
    {
        $codec = strtolower(trim($codec));

        return self::CODEC_ALIASES[$codec] ?? $codec;
    }

    /** "Main 10" and "main10" are the same profile. */
    public static function profile(?string $profile): ?string
    {
        $profile = preg_replace('/[^a-z0-9]/', '', strtolower($profile ?? ''));

        return $profile === '' ? null : $profile;
    }

    public static function container(string $container): string
    {
        $container = strtolower(trim($container));

        return self::CONTAINER_ALIASES[$container] ?? $container;
    }
}
