<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

use InvalidArgumentException;

/**
 * One video format a client decodes, written "codec[:profile[:max level]]".
 * Without a profile only the ordinary profiles of the codec are covered.
 */
final readonly class VideoCapability
{
    /** Profiles a decoder of the keyed profile also handles. */
    private const IMPLIED_PROFILES = [
        'h264' => [
            'high' => ['main', 'baseline', 'constrainedbaseline'],
            'main' => ['constrainedbaseline'],
        ],
        'hevc' => ['main10' => ['main']],
    ];

    private const ORDINARY_PROFILES = [
        'h264' => ['high', 'main', 'baseline', 'constrainedbaseline'],
        'hevc' => ['main'],
        'vp9'  => ['profile0'],
        'av1'  => ['main'],
    ];

    /** Profiles that include more than 8 bits per sample. */
    private const HIGH_BIT_DEPTH_PROFILES = [
        'h264' => ['high10', 'high422', 'high444predictive'],
        'hevc' => ['main10'],
        'vp9'  => ['profile2', 'profile3'],
        'av1'  => ['main', 'high', 'professional'],
    ];

    public string $codec;
    public ?string $profile;

    public function __construct(string $codec, ?string $profile = null, public ?int $maxLevel = null)
    {
        $this->codec   = CodecName::codec($codec);
        $this->profile = CodecName::profile($profile);
    }

    public static function parse(string $capability): self
    {
        if (preg_match('/^([a-z0-9]+)(?::([a-z0-9 _-]+)(?::(\d)(?:\.(\d))?)?)?$/i', trim($capability), $m) !== 1) {
            throw new InvalidArgumentException('Invalid video capability.');
        }

        $level = isset($m[3]) ? (int) $m[3] * 10 + (int) ($m[4] ?? 0) : null;

        return new self($m[1], $m[2] ?? null, $level);
    }

    public function coversProfile(VideoStream $stream): bool
    {
        if ($stream->codec !== $this->codec) {
            return false;
        }

        $highBitDepth = ($stream->bitDepth ?? 8) > 8;

        // A codec without a profile list (VP8, for example) is covered when 8-bit.
        if ($this->profile === null && ! isset(self::ORDINARY_PROFILES[$this->codec])) {
            return ! $highBitDepth;
        }

        $covered = $this->profile === null
            ? self::ORDINARY_PROFILES[$this->codec]
            : [$this->profile, ...(self::IMPLIED_PROFILES[$this->codec][$this->profile] ?? [])];

        if (! in_array($stream->profile, $covered, true)) {
            return false;
        }

        return ! $highBitDepth || in_array($stream->profile, self::HIGH_BIT_DEPTH_PROFILES[$this->codec] ?? [], true);
    }

    /** An unknown stream level does not satisfy a declared limit. */
    public function coversLevel(VideoStream $stream): bool
    {
        return $this->maxLevel === null || ($stream->level !== null && $stream->level <= $this->maxLevel);
    }
}
