<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\Actor;

/**
 * The catalog as an app reads it (docs/API.md). The routes require a selected profile.
 */
abstract class CatalogApiController extends ApiController
{
    protected function actor(): Actor
    {
        $account = $this->account();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    protected function profile(): Profile
    {
        // The route filter guarantees a selected profile.
        $profile = service('activeProfile')->current($this->account());

        // A token request has no session to take the language from: titles and summaries are
        // answered in the language of the account, as its pages show them.
        if (in_array($profile->locale, config('App')->supportedLocales, true)) {
            service('language')->setLocale($profile->locale);
        }

        return $profile;
    }

    protected function notFound(): ResponseInterface
    {
        return Problem::response(404, 'not_found', lang('Browse.error.notFound'));
    }

    /** A title id from an address; 0, which no title has, for one too long to be an id. */
    protected function id(string $id): int
    {
        // Longer numbers than any id would overflow, in PHP and in the database.
        return strlen($id) <= 18 ? (int) $id : 0;
    }

    /** What the required parameter `kind` asks for: movies or shows; null for anything else. */
    protected function kind(): ?TitleKind
    {
        $kind = $this->request->getGet('kind');

        return match ($kind) {
            TitleKind::Movie->value => TitleKind::Movie,
            TitleKind::Show->value  => TitleKind::Show,
            default                 => null,
        };
    }

    protected function kindRefused(): ResponseInterface
    {
        $message = lang('Browse.error.kind');

        return Problem::response(422, 'validation_failed', $message, ['kind' => $message]);
    }
}
