<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;
use Modules\Playback\Config\Subtitles;
use Modules\Playback\Services\ConvertedSubtitle;
use Modules\Playback\Services\ProcessRunner;
use Modules\Playback\Services\SubtitleConverter;
use Modules\Playback\Services\SubtitleException;

/**
 * Proof of concept only: stands in for the subtitle conversion job.
 */
class Subtitle extends BaseCommand
{
    protected $group       = 'PoC';
    protected $name        = 'poc:subtitle';
    protected $description = 'Converts a subtitle file or an embedded text subtitle to WebVTT in the cache.';
    protected $usage       = 'poc:subtitle <file> [--stream <index>] [--language <code>] [--encoding <name>]';
    protected $arguments   = ['file' => 'Subtitle or video file. A video without --stream lists its subtitle streams.'];
    protected $options     = [
        '--stream'   => 'Index of the embedded subtitle stream to extract',
        '--language' => 'Language code used to choose a legacy encoding',
        '--encoding' => 'Source encoding, for example CP1256',
    ];

    public function run(array $params): int
    {
        $path     = $params[0] ?? '';
        $stream   = CLI::getOption('stream');
        $language = $this->option('language');
        $encoding = $this->option('encoding');

        try {
            $converter = $this->converter();

            if ($stream !== null) {
                if (! is_string($stream) || ! ctype_digit($stream)) {
                    throw new SubtitleException('--stream needs a stream index.');
                }

                $this->report(static fn (): ConvertedSubtitle => $converter->extractTrack($path, (int) $stream, $language, $encoding));
            } elseif (preg_match('/\.(srt|ass|ssa|vtt)$/i', $path) === 1) {
                $this->report(static fn (): ConvertedSubtitle => $converter->convertFile($path, $language, $encoding));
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
            new ProcessRunner(),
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
    private function report(callable $convert): void
    {
        $start  = hrtime(true);
        $result = $convert();
        $millis = (hrtime(true) - $start) / 1e6;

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
