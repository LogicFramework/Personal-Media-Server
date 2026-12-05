<?php

declare(strict_types=1);

namespace Modules\Library\Tests\Support;

use Closure;
use Modules\Library\Probe\MediaInfo;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Probe\ProbeException;
use Modules\Library\Probe\StreamInfo;
use Modules\Library\Probe\StreamKind;
use Modules\Library\Process\ProcessException;

/**
 * Pretends to be FFprobe. A file starting with "corrupt" cannot be read.
 */
final class FakeProber implements MediaProber
{
    /** @var list<string> */
    public array $probed = [];

    public bool $unusable = false;

    /** @var Closure(string): void|null Runs before a file is read. */
    public ?Closure $before = null;

    public function probe(string $path): MediaInfo
    {
        if ($this->unusable) {
            throw new ProcessException('FFprobe could not be executed: ffprobe');
        }

        if ($this->before !== null) {
            ($this->before)($path);
        }

        clearstatcache(true, $path);

        if (! is_file($path)) {
            throw new ProbeException('The file does not exist or cannot be read.');
        }

        $this->probed[] = $path;
        $content        = (string) file_get_contents($path);

        if (str_starts_with($content, 'corrupt')) {
            throw new ProbeException('FFprobe: invalid data');
        }

        return new MediaInfo('matroska,webm', 60_000, 1000, [
            new StreamInfo(0, StreamKind::Video, 'h264', width: 1920, height: 1080, frameRate: 25.0),
            new StreamInfo(1, StreamKind::Audio, 'aac', channels: 2, language: 'en', isDefault: true),
            new StreamInfo(2, StreamKind::Subtitle, 'subrip', language: 'fr', isHearingImpaired: true, isTextSubtitle: true),
        ]);
    }
}
