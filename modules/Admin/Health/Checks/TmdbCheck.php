<?php

declare(strict_types=1);

namespace Modules\Admin\Health\Checks;

use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\HealthCheck;
use Modules\Admin\Health\Text;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Services\Tmdb\TmdbClient;

/**
 * One request to TMDB, only when a token is configured. A rejected token is a
 * failure; an unreachable TMDB only a warning, because it just delays metadata
 * (MET-06).
 */
final class TmdbCheck implements HealthCheck
{
    /**
     * @param TmdbClient|null $client null when no token is configured
     */
    public function __construct(private readonly ?TmdbClient $client)
    {
    }

    public function label(): string
    {
        return 'TMDB';
    }

    public function run(): array
    {
        if ($this->client === null) {
            return [CheckResult::skipped($this->label(), Text::of('Admin.doctor.tmdb.noToken'))];
        }

        try {
            $this->client->get('authentication');
        } catch (AuthenticationException) {
            return [CheckResult::failed($this->label(), Text::of('Admin.doctor.tmdb.rejected'))];
        } catch (MetadataException $e) {
            // These messages name the endpoint and the transport error, never the token.
            return [CheckResult::warning($this->label(), Text::of('Admin.doctor.tmdb.unreachable', [$e->getMessage()]))];
        }

        return [CheckResult::ok($this->label(), Text::of('Admin.doctor.tmdb.reachable'))];
    }
}
