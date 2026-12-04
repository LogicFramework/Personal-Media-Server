<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Binaries used by the Library module. Set them with the pms.* variables of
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

    public function __construct()
    {
        parent::__construct();

        foreach (['ffprobePath', 'pythonPath'] as $property) {
            $value = env('pms.' . $property) ?? env('pms_' . $property);

            if (is_string($value) && $value !== '') {
                $this->{$property} = $value;
            }
        }
    }
}
