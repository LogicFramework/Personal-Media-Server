<?php

declare(strict_types=1);

namespace Modules\Playback\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;
use Modules\Playback\Config\Services;

/**
 * Proof of concept only: stands in for POST /api/v1/playback until accounts exist.
 */
class Grant extends BaseCommand
{
    private const MODES = ['direct' => 'direct', 'remux' => 'remux', 'audio' => 'audio_transcode'];

    protected $group       = 'PoC';
    protected $name        = 'poc:grant';
    protected $description = 'Creates a playback grant for a file inside a media root.';
    protected $usage       = 'poc:grant <relative path> [--root main] [--mode direct|remux|audio] [--audio <stream index>]';
    protected $arguments   = ['relative path' => 'File path relative to the media root'];
    protected $options     = [
        '--root'  => 'Media root key (default: main)',
        '--mode'  => 'direct (default), remux, or audio (copy video, convert audio to AAC)',
        '--audio' => 'FFprobe stream index of the audio track (default: first)',
    ];

    public function run(array $params): int
    {
        $mode  = self::MODES[(string) (CLI::getOption('mode') ?? 'direct')] ?? null;
        $audio = CLI::getOption('audio');

        if ($mode === null || ($audio !== null && ! ctype_digit((string) $audio))) {
            CLI::error('Invalid --mode or --audio.');

            return EXIT_ERROR;
        }

        try {
            $grant = Services::grants()->issue(
                (string) (CLI::getOption('root') ?? 'main'),
                $params[0] ?? '',
                mode: $mode,
                audioStream: $audio === null ? null : (int) $audio,
            );
        } catch (InvalidArgumentException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        helper('url');
        $suffix = $mode === 'direct' ? '/file' : '/hls/index.m3u8';
        CLI::write('id:  ' . $grant->id);
        CLI::write('url: ' . site_url('stream/' . $grant->token . $suffix));

        return EXIT_SUCCESS;
    }
}
