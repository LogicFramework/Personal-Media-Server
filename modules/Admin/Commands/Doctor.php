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
    protected $description = 'Checks that this installation can run. Changes nothing; exits with an error on any failure.';
    protected $usage       = 'pms:doctor';

    public function run(array $params): int
    {
        $count = array_fill_keys(array_keys(self::COLORS), 0);

        foreach (service('doctor')->examine() as $result) {
            $status = $result->status->value;
            $count[$status]++;

            CLI::write(sprintf(
                '%s %s: %s',
                CLI::color(str_pad('[' . lang('Admin.doctor.status.' . $status) . ']', 6), self::COLORS[$status]),
                $result->name,
                $result->detail,
            ));
        }

        CLI::newLine();
        CLI::write(lang('Admin.doctor.summary', array_map(strval(...), array_values($count))));

        return $count[Status::Failed->value] === 0 ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
