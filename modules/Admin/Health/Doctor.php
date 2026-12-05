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
                $results[] = new CheckResult(
                    $result->status,
                    $result->nameText->map($this->redact(...)),
                    $result->detailText->map($this->redact(...)),
                );
            }
        }

        return $results;
    }

    /** Parts of a result come from other programs, which may repeat a secret. */
    private function redact(string $text): string
    {
        return str_replace($this->secrets, '[redacted]', $text);
    }
}
