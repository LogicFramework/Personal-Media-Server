<?php

declare(strict_types=1);

namespace App\Database\Sqlite;

/**
 * Lets the SQL written for PostgreSQL run on SQLite while both databases are supported (ADR-18).
 *
 * Only the few idioms the application uses are translated; everything else is left alone and
 * fails loudly in SQLite. Quoted text is never touched. T10.9 removes this class together with
 * PostgreSQL, after the SQL in the code has been written for SQLite only.
 *
 *   x::int, x::text, ...                         CAST(x AS INTEGER), CAST(x AS TEXT), ...
 *   x::jsonb, x::timestamptz                     x
 *   now() - make_interval(days => 3), now() - interval '3 days'             datetime(now(), '-' || (3) || ' days')
 *   extract(epoch FROM a - b)                    (CAST(strftime('%s', a) AS INTEGER) - CAST(strftime('%s', b) AS INTEGER))
 *   extract(epoch|year FROM x)                   CAST(strftime('%s'|'%Y', x) AS INTEGER)
 *   make_date(y, m, d)                           printf('%04d-%02d-%02d', y, m, d)
 *   FOR UPDATE [OF t] [SKIP LOCKED]              (removed: transactions begin immediate)
 *   GREATEST(a, b), LEAST(a, b)                  max(a, b), min(a, b)
 *   public.name                                  name
 */
final class PgSyntax
{
    private const CASTS = [
        'int' => 'INTEGER', 'integer' => 'INTEGER', 'bigint' => 'INTEGER', 'smallint' => 'INTEGER', 'boolean' => 'INTEGER',
        'text' => 'TEXT', 'varchar' => 'TEXT',
        'numeric' => 'REAL', 'float8' => 'REAL', 'real' => 'REAL',
        'jsonb' => '', 'json' => '', 'timestamptz' => '', 'timestamp' => '',
    ];

    private const UNITS = ['secs' => 'seconds', 'mins' => 'minutes', 'hours' => 'hours', 'days' => 'days', 'weeks' => 'days * 7', 'months' => 'months', 'years' => 'years'];

    public static function translate(string $sql): string
    {
        if (preg_match('/::|make_interval|GREATEST|LEAST|interval\s+|extract\s*\(|make_date|FOR\s+UPDATE|public\./i', $sql) !== 1) {
            return $sql;
        }

        $sql = preg_replace_callback("/\\binterval\\s+'(\\d+)\\s+(second|minute|hour|day|week|month|year)s?'/i", static function (array $m): string {
            $unit = ['second' => 'secs', 'minute' => 'mins'][strtolower($m[2])] ?? strtolower($m[2]) . 's';

            return "make_interval({$unit} => {$m[1]})";
        }, $sql) ?? $sql;

        $literals = [];
        $code     = preg_replace_callback("/'(?:[^']|'')*'/s", static function (array $m) use (&$literals): string {
            $literals[] = $m[0];

            return "\x01" . (count($literals) - 1) . "\x01";
        }, $sql) ?? $sql;

        $code = preg_replace('/\bFOR\s+UPDATE(?:\s+OF\s+\w+)?(?:\s+SKIP\s+LOCKED)?/i', '', $code) ?? $code;
        $code = preg_replace('/\bpublic\./i', '', $code) ?? $code;
        $code = preg_replace(['/\bGREATEST\s*\(/i', '/\bLEAST\s*\(/i'], ['max(', 'min('], $code) ?? $code;
        $code = self::functions($code);
        $code = self::casts($code);

        return preg_replace_callback("/\x01(\\d+)\x01/", static fn (array $m): string => $literals[(int) $m[1]], $code) ?? $code;
    }

    /**
     * make_interval, extract and make_date, innermost last so that nested calls work.
     */
    private static function functions(string $code): string
    {
        for ($guard = 0; $guard < 50; $guard++) {
            if (preg_match('/(?:([\w.\x01?]+|\))\s*([-+])\s*)?\bmake_interval\s*\(|\bextract\s*\(|\bmake_date\s*\(/i', $code, $m, PREG_OFFSET_CAPTURE) !== 1) {
                break;
            }

            $start = $m[0][1];
            $open  = $start + strlen($m[0][0]) - 1;
            $close = self::closing($code, $open);
            $inner = substr($code, $open + 1, $close - $open - 1);
            $word  = strtolower(trim(strstr($m[0][0], '(', true) ?: '', " \t\n-+"));

            if (str_ends_with($word, 'make_interval')) {
                $replacement = self::interval($code, $m, $inner);

                if ($replacement === null) {
                    break;
                }

                $start = $replacement['from'];
                $new   = $replacement['sql'];
            } elseif (str_ends_with($word, 'extract')) {
                $new = self::extract($inner);
            } else {
                $new = 'printf(\'%04d-%02d-%02d\', ' . $inner . ')';
            }

            $code = substr($code, 0, $start) . $new . substr($code, $close + 1);
        }

        return $code;
    }

    /**
     * @param array<int, array{0: string, 1: int}> $m
     *
     * @return array{from: int, sql: string}|null
     */
    private static function interval(string $code, array $m, string $inner): ?array
    {
        if (preg_match('/^\s*(secs|mins|hours|days|weeks|months|years)\s*=>\s*(.+)$/is', $inner, $a) !== 1 || ! isset($m[1], $m[2]) || $m[1][1] < 0) {
            return null;
        }

        $base = $m[1][0];
        $from = $m[1][1];

        if ($base === ')') {
            // A parenthesized base: find where it begins, with a function name before it.
            $closeAt = $m[1][1];
            $depth   = 0;

            for ($i = $closeAt; $i >= 0; $i--) {
                $depth += $code[$i] === ')' ? 1 : ($code[$i] === '(' ? -1 : 0);

                if ($depth === 0) {
                    $from = $i;

                    break;
                }
            }

            if (preg_match('/[\w.]+$/', substr($code, 0, $from), $name) === 1) {
                $from -= strlen($name[0]);
            }

            $base = substr($code, $from, $closeAt - $from + 1);
        }

        $unit = self::UNITS[strtolower($a[1])];
        $n    = trim($a[2]);

        return [
            'from' => $from,
            'sql'  => "datetime({$base}, '{$m[2][0]}' || ({$n}) || ' {$unit}')",
        ];
    }

    private static function extract(string $inner): string
    {
        if (preg_match('/^\s*(epoch|year|month|day)\s+FROM\s+(.+)$/is', $inner, $a) !== 1) {
            return 'extract(' . $inner . ')';
        }

        $format = ['epoch' => '%s', 'year' => '%Y', 'month' => '%m', 'day' => '%d'][strtolower($a[1])];
        $of     = static fn (string $x): string => "CAST(strftime('{$format}', {$x}) AS INTEGER)";
        $parts  = self::splitTop($a[2], ' - ');

        return count($parts) === 2 && strtolower($a[1]) === 'epoch'
            ? '(' . $of(trim($parts[0])) . ' - ' . $of(trim($parts[1])) . ')'
            : $of(trim($a[2]));
    }

    private static function casts(string $code): string
    {
        $types = implode('|', array_map(preg_quote(...), array_keys(self::CASTS)));

        for ($guard = 0; $guard < 200; $guard++) {
            if (preg_match('/::\s*(' . $types . ')\b/i', $code, $m, PREG_OFFSET_CAPTURE) !== 1) {
                break;
            }

            $at   = $m[0][1];
            $type = self::CASTS[strtolower($m[1][0])];
            $from = self::operandStart($code, $at);
            $x    = substr($code, $from, $at - $from);
            $end  = $at + strlen($m[0][0]);

            $code = substr($code, 0, $from) . ($type === '' ? $x : "CAST({$x} AS {$type})") . substr($code, $end);
        }

        return $code;
    }

    private static function operandStart(string $code, int $end): int
    {
        $i = $end - 1;

        if ($i >= 0 && $code[$i] === ')') {
            $depth = 0;

            for (; $i >= 0; $i--) {
                $depth += $code[$i] === ')' ? 1 : ($code[$i] === '(' ? -1 : 0);

                if ($depth === 0) {
                    break;
                }
            }

            // A function name in front of the parenthesis belongs to the operand.
            while ($i > 0 && preg_match('/[\w.]/', $code[$i - 1]) === 1) {
                $i--;
            }

            return max(0, $i);
        }

        while ($i >= 0 && preg_match('/[\w.\x01?]/', $code[$i]) === 1) {
            $i--;
        }

        return $i + 1;
    }

    private static function closing(string $code, int $open): int
    {
        $depth = 0;

        for ($i = $open, $n = strlen($code); $i < $n; $i++) {
            $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);

            if ($depth === 0) {
                return $i;
            }
        }

        return $n - 1;
    }

    /**
     * @return list<string>
     */
    private static function splitTop(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $last  = 0;

        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $depth += $text[$i] === '(' ? 1 : ($text[$i] === ')' ? -1 : 0);

            if ($depth === 0 && substr($text, $i, strlen($separator)) === $separator) {
                $parts[] = substr($text, $last, $i - $last);
                $last    = $i + strlen($separator);
            }
        }

        $parts[] = substr($text, $last);

        return $parts;
    }
}
