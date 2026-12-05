<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

use InvalidArgumentException;

/** What a playback target can play: detected by a browser or taken from a device profile. */
final readonly class ClientProfile
{
    /** @var list<string> */
    public array $containers;

    /** @var list<string> */
    public array $audioCodecs;

    /**
     * @param list<string>                $containers
     * @param list<VideoCapability>       $video
     * @param list<string>                $audioCodecs
     * @param array<string, list<string>> $containerExclusions Video codecs not playable inside a container
     */
    public function __construct(
        array $containers,
        public array $video,
        array $audioCodecs,
        public ?int $maxHeight = null,
        public bool $hdr = false,
        public bool $switchesAudioTracks = false,
        public int $maxAudioChannels = 2,
        public array $containerExclusions = [],
    ) {
        $this->containers  = array_values(array_map(CodecName::container(...), $containers));
        $this->audioCodecs = array_values(array_map(CodecName::codec(...), $audioCodecs));
    }

    /**
     * Builds a profile from the `capabilities` object of POST /api/v1/playback.
     * `native_hls` concerns only the player and does not affect the decision.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidArgumentException when a value has the wrong shape
     */
    public static function fromArray(array $data): self
    {
        $maxHeight = $data['max_height'] ?? null;
        $channels  = $data['max_audio_channels'] ?? 2;

        if (($maxHeight !== null && (! is_int($maxHeight) || $maxHeight < 1)) || ! is_int($channels) || $channels < 1) {
            throw new InvalidArgumentException('Invalid capability limit.');
        }

        return new self(
            self::strings($data, 'containers'),
            array_map(VideoCapability::parse(...), self::strings($data, 'video')),
            self::strings($data, 'audio'),
            $maxHeight,
            self::flag($data, 'hdr'),
            self::flag($data, 'audio_track_switching'),
            $channels,
        );
    }

    public function playsContainer(string $container, ?string $videoCodec = null): bool
    {
        return in_array($container, $this->containers, true)
            && ! in_array($videoCodec, $this->containerExclusions[$container] ?? [], true);
    }

    public function playsAudio(string $codec): bool
    {
        return in_array($codec, $this->audioCodecs, true);
    }

    public function decodesVideoCodec(string $codec): bool
    {
        return array_filter($this->video, static fn (VideoCapability $c): bool => $c->codec === $codec) !== [];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private static function strings(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        if (! is_array($value) || count(array_filter($value, is_string(...))) !== count($value)) {
            throw new InvalidArgumentException("Capability \"{$key}\" must be a list of strings.");
        }

        return array_values($value);
    }

    /** @param array<array-key, mixed> $data */
    private static function flag(array $data, string $key): bool
    {
        $value = $data[$key] ?? false;

        if (! is_bool($value)) {
            throw new InvalidArgumentException("Capability \"{$key}\" must be a boolean.");
        }

        return $value;
    }
}
