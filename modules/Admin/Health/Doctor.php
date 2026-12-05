<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

use Throwable;

/**
 * Runs the health checks (docs/DEPLOYMENT.md, Health check). A broken check
 * becomes a failure and never keeps the others from running.
 */
final class Doctor
{
    private const MAX_DETAIL_LENGTH = 300;

    /** Shorter values would blank out ordinary words. */
    private const MIN_SECRET_LENGTH = 6;

    /** @var list<string> */
    private readonly array $secrets;

    /**
     * @param list<HealthCheck> $checks
     * @param list<string>      $secrets values that must never appear in a result
     */
    public function __construct(private readonly array $checks, array $secrets = [])
    {
        $this->secrets = array_values(array_filter(
            $secrets,
            static fn (string $secret): bool => strlen($secret) >= self::MIN_SECRET_LENGTH,
        ));
    }

    /**
     * @return list<CheckResult>
     */
    public function examine(): array
    {
        $results = [];

        foreach ($this->checks as $check) {
            try {
                $found = $check->run();
            } catch (Throwable $e) {
                // The message is left out: it may name credentials.
                $found = [CheckResult::failed($check->label(), lang('Admin.doctor.checkBroke', [$e::class]))];
            }

            foreach ($found as $result) {
                $results[] = new CheckResult($result->status, $this->clean($result->name), $this->clean($result->detail));
            }
        }

        return $results;
    }

    /**
     * One printable line without secrets: parts of a detail come from other
     * programs.
     */
    private function clean(string $text): string
    {
        $text = str_replace($this->secrets, '[redacted]', $text);
        $text = trim((string) preg_replace('/[\x00-\x20\x7F]+/', ' ', $text));

        return mb_strimwidth($text, 0, self::MAX_DETAIL_LENGTH, '…', 'UTF-8');
    }
}
