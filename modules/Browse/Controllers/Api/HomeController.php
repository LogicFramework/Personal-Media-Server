<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;

/**
 * The home screen: the rows of the home page and its large title.
 */
class HomeController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        $actor     = $this->actor();
        $profileId = $this->profile()->id;
        $home      = service('homeContent');
        $continue  = $home->continueRow($actor, $profileId);
        $recent    = $home->recentRow($actor, $profileId);
        $featured  = $home->featured($actor, $profileId, $continue, $recent);
        $presenter = service('apiPresenter');
        $card      = static fn (Card $card): array => $presenter->card($card, $actor->userId);

        return $this->response->setJSON([
            'featured' => $featured === null ? null : [
                'title'         => $card($featured['card']),
                'media_file_id' => $featured['playFileId'],
                'backdrop'      => $presenter->image($featured['backdrop'], $actor->userId),
                'overview'      => $featured['overview'],
            ],
            'continue' => array_map($card, $continue),
            'recent'   => array_map($card, $recent),
        ]);
    }
}
