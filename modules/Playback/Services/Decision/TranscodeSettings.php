<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

use Config\Pms;
use Modules\Playback\Services\Hls\VideoEncoder;

/**
 * Video conversion as it is in force: what an administrator saved on the
 * Settings page, otherwise Config\Pms (and so .env).
 */
final readonly class TranscodeSettings
{
    /** The Config\Pms properties an administrator may override. */
    public const NAMES = ['videoTranscodeEnabled', 'videoTranscodeMaxHeight', 'videoEncoder'];

    /** Picture heights an administrator can choose from. */
    public const HEIGHTS = [720, 1080];

    public function __construct(
        public bool $enabled = false,
        public int $maxHeight = 1080,
        public VideoEncoder $encoder = VideoEncoder::Software,
        public int $maxStreams = 1,
    ) {
    }

    public static function current(): self
    {
        $settings = service('settings');
        $height   = (int) $settings->get(Pms::class . '.videoTranscodeMaxHeight');

        return new self(
            (bool) $settings->get(Pms::class . '.videoTranscodeEnabled'),
            in_array($height, self::HEIGHTS, true) ? $height : 1080,
            VideoEncoder::tryFrom((string) $settings->get(Pms::class . '.videoEncoder')) ?? VideoEncoder::Software,
            max(1, config(Pms::class)->maxVideoTranscodes),
        );
    }
}
