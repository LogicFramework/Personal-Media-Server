<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Decision;

use InvalidArgumentException;
use Modules\Playback\Services\Decision\ClientProfile;
use Modules\Playback\Services\Decision\CodecLevel;
use Modules\Playback\Services\Decision\VideoCapability;
use Modules\Playback\Services\Decision\VideoStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ClientCapabilityTest extends TestCase
{
    public function testProfileFromTheApiPayload(): void
    {
        $profile = ClientProfile::fromArray([
            'containers' => ['mp4', 'webm'],
            'video'      => ['h264:high:5.1'],
            'audio'      => ['aac', 'opus'],
            'max_height' => 1080,
            'hdr'        => false,
            'native_hls' => false,
        ]);

        $this->assertTrue($profile->playsContainer('webm'));
        $this->assertFalse($profile->playsContainer('mkv'));
        $this->assertTrue($profile->playsAudio('opus'));
        $this->assertSame(1080, $profile->maxHeight);
        $this->assertSame(51, $profile->video[0]->maxLevel);
        $this->assertFalse($profile->hdr);
        $this->assertFalse($profile->switchesAudioTracks);
        $this->assertSame(2, $profile->maxAudioChannels);
    }

    public function testOptionalCapabilities(): void
    {
        $profile = ClientProfile::fromArray(['hdr' => true, 'audio_track_switching' => true, 'max_audio_channels' => 6]);

        $this->assertTrue($profile->hdr);
        $this->assertTrue($profile->switchesAudioTracks);
        $this->assertSame(6, $profile->maxAudioChannels);
        $this->assertNull($profile->maxHeight);
        $this->assertSame([], $profile->video);
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('malformedPayloads')]
    public function testMalformedPayloadIsRejected(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClientProfile::fromArray($data);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedPayloads(): iterable
    {
        yield 'containers not a list' => [['containers' => 'mp4']];
        yield 'audio entry not a string' => [['audio' => [1]]];
        yield 'bad video string' => [['video' => ['h264:high:five']]];
        yield 'height as text' => [['max_height' => '1080']];
        yield 'zero channels' => [['max_audio_channels' => 0]];
        yield 'flag as text' => [['hdr' => 'false']];
    }

    #[DataProvider('capabilityStrings')]
    public function testCapabilityString(string $text, string $codec, ?string $profile, ?int $level): void
    {
        $capability = VideoCapability::parse($text);

        $this->assertSame($codec, $capability->codec);
        $this->assertSame($profile, $capability->profile);
        $this->assertSame($level, $capability->maxLevel);
    }

    /** @return iterable<string, array{string, string, ?string, ?int}> */
    public static function capabilityStrings(): iterable
    {
        yield 'full' => ['h264:high:5.1', 'h264', 'high', 51];
        yield 'whole level' => ['hevc:main10:5', 'hevc', 'main10', 50];
        yield 'profile only' => ['VP9:Profile 2', 'vp9', 'profile2', null];
        yield 'alias only' => ['h265', 'hevc', null, null];
    }

    #[DataProvider('bareCoverage')]
    public function testCodecWithoutProfileCoversOrdinaryProfiles(string $codec, ?string $profile, int $bitDepth, bool $covered): void
    {
        $stream = new VideoStream(0, $codec, $profile, bitDepth: $bitDepth);

        $this->assertSame($covered, (new VideoCapability($codec))->coversProfile($stream));
    }

    /** @return iterable<string, array{string, ?string, int, bool}> */
    public static function bareCoverage(): iterable
    {
        yield 'H.264 High' => ['h264', 'High', 8, true];
        yield 'H.264 High 10' => ['h264', 'High 10', 10, false];
        yield 'H.264 4:4:4' => ['h264', 'High 4:4:4 Predictive', 8, false];
        yield 'HEVC Main 10' => ['hevc', 'Main 10', 10, false];
        yield 'AV1 Main 10-bit' => ['av1', 'Main', 10, true];
        yield 'VP8' => ['vp8', null, 8, true];
        yield 'unlisted codec above 8 bits' => ['mpeg4', null, 10, false];
    }

    #[DataProvider('probeLevels')]
    public function testLevelFromProbe(string $codec, ?int $raw, ?int $expected): void
    {
        $this->assertSame($expected, CodecLevel::fromProbe($codec, $raw));
    }

    /** @return iterable<string, array{string, ?int, ?int}> */
    public static function probeLevels(): iterable
    {
        yield 'H.264 5.1' => ['h264', 51, 51];
        yield 'HEVC 5.1' => ['hevc', 153, 51];
        yield 'AV1 5.1' => ['av1', 13, 51];
        yield 'unknown' => ['vp9', -99, null];
        yield 'missing' => ['h264', null, null];
    }
}
