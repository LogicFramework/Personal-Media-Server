<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Decision;

use InvalidArgumentException;
use Modules\Playback\Services\Decision\AudioStream;
use Modules\Playback\Services\Decision\CastDevice;
use Modules\Playback\Services\Decision\ClientProfile;
use Modules\Playback\Services\Decision\MediaInfo;
use Modules\Playback\Services\Decision\PlaybackDecision;
use Modules\Playback\Services\Decision\PlaybackDecisionEngine;
use Modules\Playback\Services\Decision\PlaybackMode as Mode;
use Modules\Playback\Services\Decision\ReasonCode as Reason;
use Modules\Playback\Services\Decision\RequestedTracks;
use Modules\Playback\Services\Decision\ServerPolicy;
use Modules\Playback\Services\Decision\SubtitleDelivery;
use Modules\Playback\Services\Decision\SubtitleTrack;
use Modules\Playback\Services\Decision\TrackAction;
use Modules\Playback\Services\Decision\VideoCapability;
use Modules\Playback\Services\Decision\VideoStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PlaybackDecisionEngineTest extends TestCase
{
    private const TEXT_SUBTITLE  = 1;
    private const IMAGE_SUBTITLE = 2;

    /**
     * @param list<Reason> $reasons
     */
    #[DataProvider('decisions')]
    public function testDecision(
        MediaInfo $media,
        ClientProfile $client,
        Mode $mode,
        array $reasons = [],
        ?Reason $error = null,
        RequestedTracks $requested = new RequestedTracks(),
        ServerPolicy $policy = new ServerPolicy(),
    ): void {
        $decision = (new PlaybackDecisionEngine())->decide($media, $client, $requested, $policy);

        $this->assertSame($mode, $decision->mode);
        $this->assertSame($reasons, $decision->reasons);
        $this->assertSame($error, $decision->error);

        if ($mode === Mode::Unplayable) {
            $this->assertNull($decision->video);
            $this->assertNull($decision->audio);
            $this->assertNull($decision->subtitle);
        } else {
            $this->assertNotNull($decision->video);
            $this->assertSame(
                $mode === Mode::VideoTranscode ? TrackAction::Transcode : TrackAction::Copy,
                $decision->video->action,
            );
        }
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function decisions(): iterable
    {
        $browser = self::browser();
        $video   = new ServerPolicy(videoTranscodeEnabled: true);
        $noAudio = new ServerPolicy(audioTranscodeEnabled: false);
        $image   = new RequestedTracks(subtitleId: self::IMAGE_SUBTITLE);
        $second  = new RequestedTracks(audioStreamIndex: 2);
        $two     = [self::audio(isDefault: true), self::audio(index: 2)];

        // Direct Play
        yield 'supported mp4' => self::row(self::media(), $browser, Mode::Direct);

        yield 'text subtitle is side-loaded' => self::row(
            self::media(), $browser, Mode::Direct, requested: new RequestedTracks(subtitleId: self::TEXT_SUBTITLE),
        );

        yield 'lower profile of a declared one' => self::row(self::media(video: self::video(profile: 'Constrained Baseline')), $browser, Mode::Direct);

        yield 'file without audio' => self::row(self::media(audio: []), $browser, Mode::Direct);

        yield 'default audio requested explicitly' => self::row(
            self::media(audio: $two), $browser, Mode::Direct, requested: new RequestedTracks(audioStreamIndex: 1),
        );

        yield 'client switches to another track' => self::row(
            self::media(audio: $two), self::browser(switchesAudioTracks: true), Mode::Direct, requested: $second,
        );

        yield 'vp8 and vorbis in webm need no HLS' => self::row(
            self::media('webm', self::video('vp8', null, null), [self::audio('vorbis')]), $browser, Mode::Direct,
        );

        yield 'HDR to an HDR client' => self::row(self::media(video: self::hdr()), self::browser(hdr: true), Mode::Direct);

        yield 'direct play ignores a restrictive policy' => self::row(self::media(), $browser, Mode::Direct, policy: $noAudio);

        // Remux
        yield 'mkv container' => self::row(self::media('matroska'), $browser, Mode::Remux, [Reason::ContainerUnsupported]);

        yield 'non-default audio track' => self::row(
            self::media(audio: $two), $browser, Mode::Remux, [Reason::AudioTrackNotDefault], requested: $second,
        );

        yield 'without a flag the first track is the default' => self::row(
            self::media(audio: [self::audio(), self::audio(index: 2)]), $browser, Mode::Remux,
            [Reason::AudioTrackNotDefault], requested: $second,
        );

        yield 'remux needs no transcode permission' => self::row(
            self::media('mkv'), $browser, Mode::Remux, [Reason::ContainerUnsupported], policy: $noAudio,
        );

        yield 'HEVC in MPEG-TS on Cast' => self::row(
            self::media('mpegts', self::video('hevc', 'Main', 51)), CastDevice::ChromecastWithGoogleTv->profile(),
            Mode::Remux, [Reason::ContainerUnsupported],
        );

        // Audio transcode
        yield 'unsupported audio codec' => self::row(
            self::media(audio: [self::audio('dts')]), $browser, Mode::AudioTranscode, [Reason::AudioCodecUnsupported],
        );

        yield 'unsupported audio in mkv' => self::row(
            self::media('mkv', audio: [self::audio('ac3')]), $browser, Mode::AudioTranscode,
            [Reason::ContainerUnsupported, Reason::AudioCodecUnsupported],
        );

        yield 'audio that does not fit into fMP4' => self::row(
            self::media('mkv', audio: [self::audio('vorbis')]), $browser, Mode::AudioTranscode,
            [Reason::ContainerUnsupported, Reason::AudioCodecNotStreamable],
        );

        yield 'unsupported non-default track' => self::row(
            self::media(audio: [self::audio(isDefault: true), self::audio('dts', index: 2)]), $browser,
            Mode::AudioTranscode, [Reason::AudioTrackNotDefault, Reason::AudioCodecUnsupported], requested: $second,
        );

        yield 'audio transcode disabled' => self::row(
            self::media(audio: [self::audio('dts')]), $browser, Mode::Unplayable,
            [Reason::AudioCodecUnsupported], Reason::AudioTranscodeDisabled, policy: $noAudio,
        );

        yield 'client without AAC' => self::row(
            self::media(audio: [self::audio('dts')]), self::browser(audio: ['opus']), Mode::Unplayable,
            [Reason::AudioCodecUnsupported], Reason::TranscodeTargetUnsupported,
        );

        // Video transcode and its refusals
        $unsupported = [
            'codec' => [self::video('mpeg2video', 'Main', 8), Reason::VideoCodecUnsupported],
            'profile' => [self::video(profile: 'High 10', bitDepth: 10), Reason::VideoProfileUnsupported],
            'bit depth beyond the profile' => [self::video(bitDepth: 10), Reason::VideoProfileUnsupported],
            'unknown profile' => [self::video(profile: null), Reason::VideoProfileUnsupported],
            'level' => [self::video(level: 52), Reason::VideoLevelUnsupported],
            'unknown level' => [self::video(level: null), Reason::VideoLevelUnsupported],
            'resolution' => [self::video(width: 2560, height: 1440), Reason::VideoResolutionTooHigh],
        ];

        foreach ($unsupported as $name => [$stream, $reason]) {
            yield "video {$name}, transcode disabled" => self::row(
                self::media(video: $stream), $browser, Mode::Unplayable, [$reason], Reason::VideoTranscodeDisabled,
            );

            yield "video {$name}, transcode enabled" => self::row(
                self::media(video: $stream), $browser, Mode::VideoTranscode, [$reason], policy: $video,
            );
        }

        yield 'video that does not fit into fMP4' => self::row(
            self::media('mkv', self::video('vp8', null, null)), $browser, Mode::Unplayable,
            [Reason::ContainerUnsupported, Reason::VideoCodecNotStreamable], Reason::VideoTranscodeDisabled,
        );

        yield 'image subtitle, transcode disabled' => self::row(
            self::media(), $browser, Mode::Unplayable,
            [Reason::ImageSubtitleUnsupported], Reason::ImageSubtitleUnsupported, requested: $image,
        );

        yield 'image subtitle, transcode enabled' => self::row(
            self::media(), $browser, Mode::VideoTranscode,
            [Reason::ImageSubtitleUnsupported], requested: $image, policy: $video,
        );

        yield 'image subtitle and unsupported video' => self::row(
            self::media(video: self::video('mpeg2video')), $browser, Mode::Unplayable,
            [Reason::VideoCodecUnsupported, Reason::ImageSubtitleUnsupported], Reason::VideoTranscodeDisabled,
            requested: $image,
        );

        yield 'HDR to an SDR client, even with transcode enabled' => self::row(
            self::media(video: self::hdr()), $browser, Mode::Unplayable,
            [Reason::HdrUnsupported], Reason::HdrUnsupported, policy: $video,
        );

        yield 'HDR is never re-encoded' => self::row(
            self::media(video: self::hdr()), self::browser(hdr: true), Mode::Unplayable,
            [Reason::ImageSubtitleUnsupported], Reason::HdrTranscodeUnsupported, requested: $image, policy: $video,
        );

        $uhd = self::media(video: self::video(level: 51, width: 3840, height: 1600));

        yield '4K source refused' => self::row(
            $uhd, $browser, Mode::Unplayable, [Reason::VideoResolutionTooHigh], Reason::Video4kTranscodeRefused,
            policy: $video,
        );

        yield '4K source allowed by the benchmark' => self::row(
            $uhd, $browser, Mode::VideoTranscode, [Reason::VideoResolutionTooHigh],
            policy: new ServerPolicy(videoTranscodeEnabled: true, allow4kTranscode: true),
        );

        yield 'client without H.264' => self::row(
            self::media(video: self::video('mpeg2video')),
            new ClientProfile(['mp4'], [new VideoCapability('av1')], ['aac']),
            Mode::Unplayable, [Reason::VideoCodecUnsupported], Reason::TranscodeTargetUnsupported, policy: $video,
        );

        yield 'video and audio transcode' => self::row(
            self::media('avi', self::video('mpeg4'), [self::audio('dts')]), $browser, Mode::VideoTranscode,
            [Reason::ContainerUnsupported, Reason::VideoCodecUnsupported, Reason::AudioCodecUnsupported],
            policy: $video,
        );

        yield 'video transcode for a client without AAC' => self::row(
            self::media(video: self::video('mpeg2video'), audio: [self::audio('mp3')]), self::browser(audio: ['mp3']),
            Mode::Unplayable, [Reason::VideoCodecUnsupported], Reason::TranscodeTargetUnsupported, policy: $video,
        );

        yield 'video transcode with audio transcode disabled' => self::row(
            self::media(video: self::video('mpeg2video'), audio: [self::audio('dts')]), $browser, Mode::Unplayable,
            [Reason::VideoCodecUnsupported, Reason::AudioCodecUnsupported], Reason::AudioTranscodeDisabled,
            policy: new ServerPolicy(audioTranscodeEnabled: false, videoTranscodeEnabled: true),
        );

        yield 'no video stream' => self::row(
            new MediaInfo('mp4', audioStreams: [self::audio()]), $browser, Mode::Unplayable, [], Reason::VideoStreamMissing,
        );

        // Cast reference profiles
        $ccgtv    = CastDevice::ChromecastWithGoogleTv->profile();
        $streamer = CastDevice::GoogleTvStreamer->profile();
        $uhd60    = self::media(video: self::video('h264', 'High', 52, 3840, 2160));
        $av1      = self::media(video: self::video('av1', 'Main', 51, 3840, 2160, 10));

        yield 'Cast: H.264 level 5.2 on Chromecast' => self::row(
            $uhd60, $ccgtv, Mode::Unplayable, [Reason::VideoLevelUnsupported], Reason::VideoTranscodeDisabled,
        );
        yield 'Cast: H.264 level 5.2 on Streamer' => self::row($uhd60, $streamer, Mode::Direct);
        yield 'Cast: AV1 on Chromecast' => self::row(
            $av1, $ccgtv, Mode::Unplayable, [Reason::VideoCodecUnsupported], Reason::VideoTranscodeDisabled,
        );
        yield 'Cast: AV1 on Streamer' => self::row($av1, $streamer, Mode::Direct);
        yield 'Cast: HEVC Main 10 SDR' => self::row(self::media(video: self::video('hevc', 'Main 10', 51, 3840, 2160, 10)), $ccgtv, Mode::Direct);
        yield 'Cast: VP9 Profile 2' => self::row(self::media('webm', self::video('vp9', 'Profile 2', null, bitDepth: 10), [self::audio('opus')]), $ccgtv, Mode::Direct);
        yield 'Cast: MKV' => self::row(self::media('mkv'), $ccgtv, Mode::Remux, [Reason::ContainerUnsupported]);
        yield 'Cast: AVI' => self::row(self::media('avi'), $streamer, Mode::Remux, [Reason::ContainerUnsupported]);
        yield 'Cast: AC-3 without passthrough' => self::row(
            self::media(audio: [self::audio('ac3')]), $streamer, Mode::AudioTranscode, [Reason::AudioCodecUnsupported],
        );
        yield 'Cast: non-default audio' => self::row(
            self::media(audio: $two), $streamer, Mode::Remux, [Reason::AudioTrackNotDefault], requested: $second,
        );
    }

    /**
     * One table row in the argument order of testDecision().
     *
     * @param list<Reason> $reasons
     *
     * @return array{MediaInfo, ClientProfile, Mode, list<Reason>, ?Reason, RequestedTracks, ServerPolicy}
     */
    private static function row(
        MediaInfo $media,
        ClientProfile $client,
        Mode $mode,
        array $reasons = [],
        ?Reason $error = null,
        RequestedTracks $requested = new RequestedTracks(),
        ServerPolicy $policy = new ServerPolicy(),
    ): array {
        return [$media, $client, $mode, $reasons, $error, $requested, $policy];
    }

    public function testTableCoversEveryModeAndReason(): void
    {
        $modes = $codes = [];

        foreach (self::decisions() as $row) {
            $modes[] = $row[2]->value;

            foreach ([...$row[3], ...array_filter([$row[4]])] as $code) {
                $codes[] = $code->value;
            }
        }

        $this->assertEqualsCanonicalizing(array_column(Mode::cases(), 'value'), array_values(array_unique($modes)));
        $this->assertEqualsCanonicalizing(array_column(Reason::cases(), 'value'), array_values(array_unique($codes)));
    }

    public function testReasonCodesAreListedInTheApiDocument(): void
    {
        $api = (string) file_get_contents(ROOTPATH . 'docs/API.md');

        foreach (Reason::cases() as $reason) {
            $this->assertStringContainsString("`{$reason->value}`", $api);
        }
    }

    public function testRemuxCopiesTheSelectedTracks(): void
    {
        $decision = $this->decide(
            self::media('mkv', audio: [self::audio(isDefault: true), self::audio(index: 2)]),
            self::browser(),
            new RequestedTracks(2, self::TEXT_SUBTITLE),
        );

        $this->assertSame(0, $decision->video?->streamIndex);
        $this->assertSame(2, $decision->audio?->streamIndex);
        $this->assertSame(TrackAction::Copy, $decision->audio->action);
        $this->assertNull($decision->audio->codec);
        $this->assertSame(self::TEXT_SUBTITLE, $decision->subtitle?->subtitleId);
        $this->assertSame(SubtitleDelivery::WebVtt, $decision->subtitle->delivery);
    }

    public function testDefaultStreamsAreTheFlaggedOnes(): void
    {
        $decision = $this->decide(
            self::media(audio: [self::audio(index: 1), self::audio(index: 2, isDefault: true)]),
            self::browser(),
        );

        $this->assertSame(Mode::Direct, $decision->mode);
        $this->assertSame(2, $decision->audio?->streamIndex);
        $this->assertNull($decision->subtitle);
    }

    #[DataProvider('channelLayouts')]
    public function testAacChannels(int $source, int $clientMax, int $expected): void
    {
        $decision = $this->decide(
            self::media(audio: [self::audio('dts', channels: $source)]),
            self::browser(maxAudioChannels: $clientMax),
        );

        $this->assertSame('aac', $decision->audio?->codec);
        $this->assertSame($expected, $decision->audio->channels);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function channelLayouts(): iterable
    {
        yield '5.1 kept' => [6, 6, 6];
        yield '7.1 reduced to 5.1' => [8, 8, 6];
        yield '5.1 downmixed for stereo' => [6, 2, 2];
        yield '5.1 downmixed below six' => [6, 4, 2];
        yield 'mono stays mono' => [1, 6, 1];
    }

    #[DataProvider('outputHeights')]
    public function testVideoTranscodeOutput(?int $clientMax, int $ceiling, int $source, int $expected): void
    {
        $decision = $this->decide(
            self::media(video: self::video('mpeg2video', width: 1920, height: $source)),
            self::browser(maxHeight: $clientMax),
            new RequestedTracks(subtitleId: self::IMAGE_SUBTITLE),
            new ServerPolicy(videoTranscodeEnabled: true, videoTranscodeMaxHeight: $ceiling),
        );

        $this->assertSame($expected, $decision->video?->maxHeight);
        $this->assertSame(SubtitleDelivery::BurnIn, $decision->subtitle?->delivery);
        // Converted video always comes with converted audio.
        $this->assertSame(TrackAction::Transcode, $decision->audio?->action);
        $this->assertSame('aac', $decision->audio->codec);
    }

    /** @return iterable<string, array{?int, int, int, int}> */
    public static function outputHeights(): iterable
    {
        yield 'server ceiling' => [null, 720, 1080, 720];
        yield 'client limit' => [480, 1080, 1080, 480];
        // A smaller source keeps its size: FFmpeg only shrinks (VideoTranscodePipelineTest).
        yield 'small source' => [1080, 1080, 576, 1080];
    }

    #[DataProvider('unknownTracks')]
    public function testUnknownTrackIsRejected(RequestedTracks $requested): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->decide(self::media(), self::browser(), $requested);
    }

    /** @return iterable<string, array{RequestedTracks}> */
    public static function unknownTracks(): iterable
    {
        yield 'audio' => [new RequestedTracks(audioStreamIndex: 9)];
        yield 'video index as audio' => [new RequestedTracks(audioStreamIndex: 0)];
        yield 'subtitle' => [new RequestedTracks(subtitleId: 9)];
    }

    private function decide(
        MediaInfo $media,
        ClientProfile $client,
        RequestedTracks $requested = new RequestedTracks(),
        ServerPolicy $policy = new ServerPolicy(),
    ): PlaybackDecision {
        return (new PlaybackDecisionEngine())->decide($media, $client, $requested, $policy);
    }

    /** @param list<AudioStream>|null $audio */
    private static function media(string $container = 'mp4', ?VideoStream $video = null, ?array $audio = null): MediaInfo
    {
        return new MediaInfo(
            $container,
            [$video ?? self::video()],
            $audio ?? [self::audio()],
            [new SubtitleTrack(self::TEXT_SUBTITLE, true), new SubtitleTrack(self::IMAGE_SUBTITLE, false)],
        );
    }

    private static function video(
        string $codec = 'h264',
        ?string $profile = 'High',
        ?int $level = 41,
        int $width = 1920,
        int $height = 1080,
        int $bitDepth = 8,
    ): VideoStream {
        return new VideoStream(0, $codec, $profile, $level, $width, $height, $bitDepth);
    }

    private static function hdr(): VideoStream
    {
        return new VideoStream(0, 'hevc', 'Main 10', 41, 1920, 1080, 10, 'hdr10');
    }

    private static function audio(string $codec = 'aac', int $index = 1, int $channels = 2, bool $isDefault = false): AudioStream
    {
        return new AudioStream($index, $codec, $channels, $isDefault);
    }

    /** @param list<string> $audio */
    private static function browser(
        array $audio = ['aac', 'mp3', 'opus', 'vorbis'],
        ?int $maxHeight = 1080,
        bool $hdr = false,
        bool $switchesAudioTracks = false,
        int $maxAudioChannels = 2,
    ): ClientProfile {
        return new ClientProfile(
            ['mp4', 'webm'],
            [
                new VideoCapability('h264', 'high', 51),
                new VideoCapability('hevc', 'main10', 51),
                new VideoCapability('vp8'),
            ],
            $audio,
            $maxHeight,
            $hdr,
            $switchesAudioTracks,
            $maxAudioChannels,
        );
    }
}
