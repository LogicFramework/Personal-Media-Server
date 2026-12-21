<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Pms;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Grants\MediaPathResolver;

final class Probe extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:playback:probe';
    protected $description = 'Prepares the start of a media file like a stream would and says whether FFmpeg managed. Reads the file, writes only to the stream cache.';
    protected $usage       = 'pms:playback:probe <absolute path of the file> [--mode remux|audio_transcode] [--seconds 30]';
    protected $arguments   = ['path' => 'The file, inside a media root'];
    protected $options     = [
        '--mode'    => 'remux (default) copies the picture and sound; audio_transcode converts the sound to AAC',
        '--seconds' => 'How long to wait for the first segment (default 30)',
    ];

    public function run(array $params): int
    {
        $path    = (string) ($params[0] ?? '');
        $mode    = (string) (CLI::getOption('mode') ?? 'remux');
        $seconds = (int) (CLI::getOption('seconds') ?? 30);

        if ($path === '' || ! in_array($mode, ['remux', 'audio_transcode'], true) || $seconds < 1 || $seconds > 600) {
            CLI::error(lang('Playback.probe.usage'));

            return EXIT_ERROR;
        }

        $file = (new MediaPathResolver(config(Pms::class)->mediaRoots))->locate($path);

        if ($file === null) {
            CLI::error(lang('Playback.probe.notInRoot'));

            return EXIT_ERROR;
        }

        CLI::write(lang('Playback.probe.start', [$file->relativePath, $mode]));
        $report = Services::remuxProbe()->run($file, $mode, $seconds);

        $audio = [];

        foreach ($report->audioChannels as $index => $channels) {
            $audio[] = '#' . $index . ' (' . $channels . ')';
        }

        CLI::write(lang('Playback.probe.streams', [$report->videoCodec ?? '-', $audio === [] ? '-' : implode(', ', $audio)]));
        CLI::write(
            lang($report->ok ? 'Playback.probe.ok' : 'Playback.probe.failed', [lang('Playback.probe.reason.' . $report->reason), number_format($report->seconds, 1)]),
            $report->ok ? 'green' : 'red',
        );

        if ($report->detail !== '') {
            CLI::write($report->detail);
        }

        return $report->ok ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
