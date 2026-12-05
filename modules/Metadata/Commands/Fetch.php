<?php

declare(strict_types=1);

namespace Modules\Metadata\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchRequest;

class Fetch extends BaseCommand
{
    protected $group       = 'Metadata';
    protected $name        = 'metadata:fetch';
    protected $description = 'Queues the lookup of titles waiting for TMDB metadata.';
    protected $usage       = 'metadata:fetch [--retry]';
    protected $options     = ['--retry' => 'Also look up again what was left for review or failed.'];

    public function run(array $params): int
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->tmdbToken === '') {
            CLI::error(lang('Metadata.cli.noToken'));

            return EXIT_ERROR;
        }

        if (array_key_exists('retry', $params) || CLI::getOption('retry') !== null) {
            CLI::write(lang('Metadata.cli.retried', [service('catalogMetadata')->retryUnmatched()]));
        }

        CLI::write(lang(FetchRequest::push() ? 'Metadata.cli.queued' : 'Metadata.cli.alreadyQueued'));

        return EXIT_SUCCESS;
    }
}
