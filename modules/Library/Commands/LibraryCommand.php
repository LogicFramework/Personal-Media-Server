<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Library\Services\LibraryException;

/**
 * Shared handling of the library commands. They are administrator actions:
 * only someone with a shell on the server can run them.
 */
abstract class LibraryCommand extends BaseCommand
{
    protected $group = 'PMS';

    public function run(array $params): int
    {
        try {
            return $this->perform($params);
        } catch (LibraryException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
    }

    /**
     * @param array<int|string, string|null> $params
     *
     * @throws LibraryException
     */
    abstract protected function perform(array $params): int;

    /**
     * @param array<int|string, string|null> $params
     */
    protected function flag(array $params, string $name): bool
    {
        return array_key_exists($name, $params) || CLI::getOption($name) !== null;
    }

    /**
     * @param array<int|string, string|null> $params
     */
    protected function id(array $params): int
    {
        $value = (string) ($params[0] ?? '');

        if (! ctype_digit($value)) {
            throw new LibraryException('id');
        }

        return (int) $value;
    }
}
