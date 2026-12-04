<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use CodeIgniter\Config\BaseService;
use Modules\Library\Probe\FfprobeProber;
use Modules\Library\Probe\MediaProber;
use Modules\Library\Process\NativeProcessRunner;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Recognition\FilenameParser;
use Modules\Library\Recognition\GuessItFilenameParser;
use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Subtitles\ExternalSubtitleFinder;

class Services extends BaseService
{
    public static function processRunner(bool $getShared = true): ProcessRunner
    {
        if ($getShared) {
            return static::getSharedInstance('processRunner');
        }

        return new NativeProcessRunner();
    }

    public static function mediaProber(bool $getShared = true): MediaProber
    {
        if ($getShared) {
            return static::getSharedInstance('mediaProber');
        }

        $config = config(Library::class);

        return new FfprobeProber(static::processRunner(), $config->ffprobePath, $config->probeTimeoutSeconds);
    }

    public static function filenameParser(bool $getShared = true): FilenameParser
    {
        if ($getShared) {
            return static::getSharedInstance('filenameParser');
        }

        $config = config(Library::class);

        return new GuessItFilenameParser(
            static::processRunner(),
            new GuessItResultMapper(),
            $config->pythonPath,
            $config->guessitScript,
        );
    }

    public static function externalSubtitleFinder(bool $getShared = true): ExternalSubtitleFinder
    {
        if ($getShared) {
            return static::getSharedInstance('externalSubtitleFinder');
        }

        return new ExternalSubtitleFinder();
    }
}
