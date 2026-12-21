<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Playback\Config\Subtitles;
use Modules\Playback\Services\Captions\ConvertedSubtitle;
use Modules\Playback\Services\Captions\SubtitleConverter;
use Modules\Playback\Services\Captions\SubtitleException;
use Modules\Playback\Services\Captions\SubtitleMarkup;

/**
 * Proof of concept only: stands in for the subtitle conversion job.
 */
class Subtitle extends BaseCommand
{
    protected $group       = 'PoC';
    protected $name        = 'poc:subtitle';
    protected $description = 'Converts a subtitle file or an embedded text subtitle to WebVTT in the cache.';
    protected $usage       = 'poc:subtitle <file> [--stream <index>] [--language <code>] [--encoding <name>] [--offset <ms>]';
    protected $arguments   = ['file' => 'Subtitle or video file. A video without --stream lists its subtitle streams.'];
    protected $options     = [
        '--stream'   => 'Index of the embedded subtitle stream to extract',
        '--language' => 'Language code used to choose a legacy encoding',
        '--encoding' => 'Source encoding, for example CP1256',
        '--offset'   => 'Print the result moved to an HLS run: its actual_offset_ms (poc:seek)',
    ];

    public function run(array $params): int
    {
        $path     = $params[0] ?? '';
        $stream   = CLI::getOption('stream');
        $language = $this->option('language');
        $encoding = $this->option('encoding');

        $offset = $this->option('offset');

        if ($offset !== null && ! ctype_digit($offset)) {
            CLI::error('--offset needs a position in milliseconds.');

            return EXIT_ERROR;
        }

        $offset = $offset === null ? null : (int) $offset;

        try {
            $converter = $this->converter();

            if ($stream !== null) {
                if (! is_string($stream) || ! ctype_digit($stream)) {
                    throw new SubtitleException('--stream needs a stream index.');
                }

                $this->report(static fn (): ConvertedSubtitle => $converter->extractTrack($path, (int) $stream, $language, $encoding), $offset);
            } elseif (preg_match('/\.(srt|ass|ssa|vtt)$/i', $path) === 1) {
                $this->report(static fn (): ConvertedSubtitle => $converter->convertFile($path, $language, $encoding), $offset);
            } else {
                foreach ($converter->tracks($path) as $track) {
                    CLI::write(sprintf(
                        '%d  %-18s %-4s %s%s%s',
                        $track->index,
                        $track->codec,
                        $track->language ?? '-',
                        $track->isText ? 'text' : 'unsupported',
                        $track->forced ? ', forced' : '',
                        $track->title === null ? '' : '  ' . $track->title,
                    ));
                }
            }
        } catch (SubtitleException|InvalidArgumentException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }

    private function option(string $name): ?string
    {
        $value = CLI::getOption($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function converter(): SubtitleConverter
    {
        $config = config(Subtitles::class);

        return new SubtitleConverter(
            new NativeProcessRunner(),
            $config->cachePath,
            $config->mediaRootPaths(),
            $config->ffmpegPath,
            $config->ffprobePath,
            $config->extractTimeoutSeconds,
        );
    }

    /**
     * @param callable(): ConvertedSubtitle $convert
     */
    private function report(callable $convert, ?int $offset): void
    {
        $start  = hrtime(true);
        $result = $convert();
        $millis = (hrtime(true) - $start) / 1e6;

        if ($offset !== null) {
            CLI::print(SubtitleMarkup::shiftWebVtt((string) file_get_contents($result->path), $offset));

            return;
        }

        CLI::write('file:     ' . $result->path);

        if ($result->cached) {
            CLI::write('source:   already cached');
        } else {
            CLI::write("encoding: {$result->encoding} ({$result->encodingReason})");
            CLI::write('cues:     ' . $result->cues);
        }

        CLI::write(sprintf('time:     %.0f ms', $millis));
    }
}
