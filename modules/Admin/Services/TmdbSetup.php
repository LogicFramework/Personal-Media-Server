<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Closure;
use Modules\Identity\Services\AuditLog;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Services\TmdbTokenStore;
use Throwable;

/**
 * Saves the TMDB token typed in the browser, after TMDB accepted it. The token never reaches
 * a log, the audit trail or a page.
 */
final class TmdbSetup
{
    /**
     * @param Closure(string): void $verify Asks TMDB; throws when the token cannot be used.
     */
    public function __construct(
        private readonly AuditLog $audit,
        private readonly Closure $verify,
    ) {
    }

    /** @return string|null the message of a refusal; null when saved */
    public function save(int $actorId, string $token, ?string $address = null): ?string
    {
        if (preg_match('/\A[A-Za-z0-9._-]{20,1000}\z/', $token) !== 1) {
            return lang('Admin.setup.tmdb.format');
        }

        try {
            ($this->verify)($token);
        } catch (AuthenticationException) {
            return lang('Admin.setup.tmdb.rejected');
        } catch (MetadataException) {
            return lang('Admin.setup.tmdb.unreachable');
        }

        try {
            TmdbTokenStore::save($token);
        } catch (Throwable $e) {
            log_message('error', 'The TMDB token could not be saved: ' . $e::class);

            return lang('Admin.setup.tmdb.noKey');
        }

        $this->audit->record('settings.changed', $actorId, address: $address, context: ['tmdbToken' => 'set']);
        // Libraries scanned before the token existed get their details now.
        FetchRequest::push();

        return null;
    }

    public function remove(int $actorId, ?string $address = null): void
    {
        TmdbTokenStore::forget();
        $this->audit->record('settings.changed', $actorId, address: $address, context: ['tmdbToken' => 'removed']);
    }
}
