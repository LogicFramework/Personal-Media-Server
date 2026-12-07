<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

use Closure;
use Modules\Sources\Repositories\SourceRepository;

/**
 * The conditions of EXTERNAL-SOURCES §10 that can be decided without fetching anything.
 * The fifth (quota, size limit, free space) is decided by the worker with the numbers at
 * hand. Discovery, AI output and page text have no way into this class: its inputs are the
 * switches, the administrator's recorded decision and the task's own approval.
 */
final class DownloadPolicy
{
    /** Methods whose file addresses come from the source's own interface; HTML rules do not qualify. */
    public const TRUSTED_METHODS = ['api', 'wordpress', 'feed'];

    /**
     * @param Closure(): bool $moduleOn
     * @param Closure(): bool $downloadsOn
     */
    public function __construct(private readonly Closure $moduleOn, private readonly Closure $downloadsOn)
    {
    }

    /** Whether an address found by this method needs an administrator's approval for each download. */
    public static function needsApproval(?string $foundBy): bool
    {
        return ! in_array($foundBy, self::TRUSTED_METHODS, true);
    }

    /**
     * @param array{authorized: bool, basis: ?string, authorizedBy: ?int, hosts: list<string>}|null $terms the source's recorded decision
     *
     * @return string|null a Refusal code, null when the download may go on
     */
    public function refusal(?array $terms, string $url, bool $requiresApproval, ?int $approvedBy): ?string
    {
        if (! ($this->moduleOn)()) {
            return Refusal::MODULE_OFF;
        }

        if (! ($this->downloadsOn)()) {
            return Refusal::DOWNLOADS_OFF;
        }

        if ($terms === null || ! $terms['authorized'] || $terms['authorizedBy'] === null) {
            return Refusal::NOT_AUTHORIZED;
        }

        if ($terms['basis'] === null || ! in_array($terms['basis'], SourceRepository::BASES, true)) {
            return Refusal::NO_BASIS;
        }

        if ($requiresApproval && $approvedBy === null) {
            return Refusal::NOT_APPROVED;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return Refusal::NO_ADDRESS;
        }

        return in_array(strtolower($host), $terms['hosts'], true) ? null : Refusal::HOST_NOT_ALLOWED;
    }
}
