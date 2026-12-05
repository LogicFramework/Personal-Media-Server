<?php

declare(strict_types=1);

namespace Modules\Metadata\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class Review extends BaseCommand
{
    protected $group       = 'Metadata';
    protected $name        = 'metadata:review';
    protected $description = 'Lists the titles whose TMDB match waits for a decision.';
    protected $usage       = 'metadata:review [--page N]';
    protected $options     = ['--page' => 'Page of 20 titles, from 1.'];

    private const PAGE = 20;

    private const SHOWN_CANDIDATES = 3;

    public function run(array $params): int
    {
        $page  = max(1, (int) ($params['page'] ?? CLI::getOption('page') ?? 1));
        $queue = service('reviewQueue');

        CLI::write(lang('Metadata.cli.waiting', [$queue->count()]));

        foreach ($queue->items(self::PAGE, ($page - 1) * self::PAGE) as $item) {
            $reason = lang('Metadata.reasons.' . ($item->reason ?? 'none'));
            CLI::write("#{$item->title->id} " . $this->printable($item->title->name) . " ({$item->title->year}) - {$reason}");

            foreach (array_slice($item->candidates, 0, self::SHOWN_CANDIDATES) as $candidate) {
                CLI::write(sprintf(
                    '    %.2f  tmdb %d  %s (%s)',
                    $candidate['score'],
                    $candidate['tmdb_id'],
                    $this->printable((string) $candidate['name']),
                    $candidate['year'],
                ));
            }
        }

        return EXIT_SUCCESS;
    }

    /** Names come from files and from TMDB: no control characters reach the terminal. */
    private function printable(string $text): string
    {
        return (string) preg_replace('/\p{C}+/u', ' ', $text);
    }
}
