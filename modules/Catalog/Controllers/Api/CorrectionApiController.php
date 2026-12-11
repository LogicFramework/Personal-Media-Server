<?php

declare(strict_types=1);

namespace Modules\Catalog\Controllers\Api;

use App\Support\Problem;
use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\CorrectionException;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * What correcting the catalog through the API shares (docs/API.md). The routes
 * require an administrator.
 */
abstract class CorrectionApiController extends ManagementController
{
    /**
     * Also turns a refused correction into a problem document.
     *
     * @param Closure(): ResponseInterface $action
     */
    protected function handle(Closure $action): ResponseInterface
    {
        return parent::handle(static function () use ($action): ResponseInterface {
            try {
                return $action();
            } catch (CorrectionException $e) {
                return match ($e->errorCode) {
                    'unknownTitle', 'unknownFile' => Problem::response(404, 'not_found', $e->getMessage()),
                    // The title that already is the record, to merge into.
                    'taken' => Problem::response(409, 'taken', $e->getMessage(), extra: ['title_id' => $e->titleId]),
                    default => Problem::response(422, 'validation_failed', $e->getMessage(), [$e->field() => $e->getMessage()]),
                };
            }
        });
    }
}
