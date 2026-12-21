<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Binaries and scan settings of the Library module. Set them with the pms.* variables of
 * docs/DEPLOYMENT.md (or pms_* where dots are not allowed).
 */
class Library extends BaseConfig
{
    public string $ffprobePath = 'ffprobe';

    /** Python with GuessIt installed, normally the one of a virtualenv. */
    public string $pythonPath = 'python3';

    public string $guessitScript = ROOTPATH . 'tools/guessit_batch.py';

    /** Seconds FFprobe may spend on one file. */
    public int $probeTimeoutSeconds = 60;

    /**
     * Shell wildcards a scan leaves out in addition to hidden files and samples
     * (LIB-03), matched ignoring case against a name or, with a "/", against the
     * path below the library folder. Set as a comma separated pms.scanIgnore.
     *
     * @var list<string>
     */
    public array $ignorePatterns = [];

    /** Larger files are never taken for samples. */
    public int $sampleMaxBytes = 314_572_800;

    /**
     * Whether scans read the NFO files Kodi, Jellyfin, Emby and tinyMediaManager leave next to
     * media, and recognition uses them (REC-08). Server-wide, like the other scan settings; set
     * pms.readNfo = false to turn it off: the next scan forgets what was read.
     */
    public bool $readNfo = true;

    /** Files read and recognized together; one GuessIt run per batch. */
    public int $scanBatchSize = 100;

    /**
     * Class implementing Modules\Library\Services\FileGate, which says which files an age limit
     * leaves playable; Catalog fills it in through its Registrar. Empty: a limited account plays nothing.
     */
    public string $fileGate = '';

    public function __construct()
    {
        parent::__construct();

        foreach (['ffprobePath', 'pythonPath'] as $property) {
            $value = env('pms.' . $property) ?? env('pms_' . $property);

            if (is_string($value) && $value !== '') {
                $this->{$property} = $value;
            }
        }

        $nfo = env('pms.readNfo') ?? env('pms_readNfo');

        if (is_bool($nfo) || (is_string($nfo) && $nfo !== '')) {
            $this->readNfo = filter_var($nfo, FILTER_VALIDATE_BOOL);
        }

        $ignore = env('pms.scanIgnore') ?? env('pms_scanIgnore');

        if (is_string($ignore) && $ignore !== '') {
            $this->ignorePatterns = array_values(array_filter(array_map(trim(...), explode(',', $ignore))));
        }
    }
}
