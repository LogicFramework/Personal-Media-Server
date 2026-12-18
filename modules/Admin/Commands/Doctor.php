<?php

declare(strict_types=1);

namespace Modules\Admin\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Admin\Health\Status;

final class Doctor extends BaseCommand
{
    private const COLORS = [
        'ok'      => 'green',
        'warning' => 'yellow',
        'failed'  => 'red',
        'skipped' => 'dark_gray',
    ];

    protected $group       = 'PMS';
    protected $name        = 'pms:doctor';
    protected $description = 'Checks that this installation can run. Changes nothing unless --fix; exits with an error on any failure.';
    protected $usage       = 'pms:doctor [--fix] [--brief]';
    protected $options     = [
        '--fix'   => 'Create the missing directories PMS writes to (never inside a media root) before checking',
        '--brief' => 'Print only the warnings, the failures and the summary',
    ];

    private function fix(): void
    {
        $done = service('directoryFixer')->fix();

        foreach ($done as $item) {
            CLI::write(lang($item['created'] ? 'Admin.doctor.fix.created' : 'Admin.doctor.fix.refused', [$item['path']]), $item['created'] ? 'green' : 'yellow');
        }

        if ($done === []) {
            CLI::write(lang('Admin.doctor.fix.nothing'));
        }

        CLI::newLine();
    }

    public function run(array $params): int
    {
        if (array_key_exists('fix', $params) || CLI::getOption('fix') !== null) {
            $this->fix();
        }

        $count = array_fill_keys(array_keys(self::COLORS), 0);
        $brief = array_key_exists('brief', $params) || CLI::getOption('brief') !== null;

        foreach (service('doctor')->examine() as $result) {
            $status = $result->status->value;
            $count[$status]++;

            if ($brief && in_array($result->status, [Status::Ok, Status::Skipped], true)) {
                continue;
            }

            CLI::write(sprintf(
                '%s %s: %s',
                CLI::color(str_pad('[' . lang('Admin.doctor.status.' . $status) . ']', 6), self::COLORS[$status]),
                $result->name,
                $result->detail,
            ));
        }

        if (! $brief) {
            CLI::newLine();
        }

        CLI::write(lang('Admin.doctor.summary', array_map(strval(...), array_values($count))));

        return $count[Status::Failed->value] === 0 ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
