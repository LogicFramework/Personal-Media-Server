<?php

declare(strict_types=1);

namespace Modules\Activity\Config;

use CodeIgniter\Config\BaseService;
use Config\Database;
use Modules\Activity\Listeners\MoveActivity;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\CustomListRepository;
use Modules\Activity\Repositories\ListRepository;
use Modules\Activity\Repositories\MarkRepository;
use Modules\Activity\Repositories\NotificationRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\ListService;
use Modules\Activity\Services\Notifications;
use Modules\Activity\Services\ProgressService;
use Modules\Activity\Services\Rules\ContinueWatching;
use Modules\Activity\Services\Rules\ManualMarking;
use Modules\Activity\Services\Rules\NextEpisode;
use Modules\Activity\Services\Rules\ProgressRecorder;
use Modules\Activity\Services\Rules\ProgressRules;
use Modules\Activity\Services\Rules\StateAggregator;
use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\TasteMarks;
use Modules\Activity\Services\TitleRequests;
use Modules\Activity\Services\TitleSets;
use Modules\Activity\Services\ContinueList;
use Modules\Activity\Services\NextUp;
use Modules\Activity\Services\ViewingService;
use Modules\Activity\Services\WatchHistory;

class Services extends BaseService
{
    public static function titleRequests(bool $getShared = true): TitleRequests
    {
        return $getShared ? static::getSharedInstance('titleRequests') : new TitleRequests(Database::connect());
    }

    public static function tasteMarks(bool $getShared = true): TasteMarks
    {
        return $getShared ? static::getSharedInstance('tasteMarks') : new TasteMarks(new MarkRepository(Database::connect()));
    }

    public static function notifications(bool $getShared = true): Notifications
    {
        return $getShared ? static::getSharedInstance('notifications') : new Notifications(service('catalog'), new NotificationRepository(Database::connect()));
    }

    public static function watchProgress(bool $getShared = true): ProgressService
    {
        if ($getShared) {
            return static::getSharedInstance('watchProgress');
        }

        $config     = config(Activity::class);
        $rules      = new ProgressRules($config->recordAfterSeconds * 1000, $config->watchedPercent);
        $repository = new ProgressRepository(Database::connect());

        return new ProgressService(
            service('catalog'),
            new TitleSets(service('catalog'), $repository),
            $repository,
            new HistoryRepository(Database::connect()),
            $rules,
            new ProgressRecorder($rules),
            new ManualMarking(),
            $config->historyGapMinutes * 60,
        );
    }

    public static function viewing(bool $getShared = true): ViewingService
    {
        if ($getShared) {
            return static::getSharedInstance('viewing');
        }

        $repository = new ProgressRepository(Database::connect());

        return new ViewingService(service('catalog'), new TitleSets(service('catalog'), $repository), $repository, new StateAggregator());
    }

    public static function continueList(bool $getShared = true): ContinueList
    {
        if ($getShared) {
            return static::getSharedInstance('continueList');
        }

        $repository = new ProgressRepository(Database::connect());

        return new ContinueList(service('catalog'), new TitleSets(service('catalog'), $repository), $repository, new ContinueWatching());
    }

    public static function watchHistory(bool $getShared = true): WatchHistory
    {
        if ($getShared) {
            return static::getSharedInstance('watchHistory');
        }

        return new WatchHistory(service('catalog'), new HistoryRepository(Database::connect()));
    }

    public static function nextUp(bool $getShared = true): NextUp
    {
        if ($getShared) {
            return static::getSharedInstance('nextUp');
        }

        $repository = new ProgressRepository(Database::connect());

        return new NextUp(new TitleSets(service('catalog'), $repository), $repository, service('catalog'), new ContinueWatching(), new NextEpisode());
    }

    public static function profileLists(bool $getShared = true): ListService
    {
        if ($getShared) {
            return static::getSharedInstance('profileLists');
        }

        return new ListService(service('catalog'), new ListRepository(Database::connect()), new CustomListRepository(Database::connect()));
    }

    public static function stateOverview(bool $getShared = true): StateOverview
    {
        if ($getShared) {
            return static::getSharedInstance('stateOverview');
        }

        return new StateOverview(service('catalog'), new ProgressRepository(Database::connect()), new StateAggregator());
    }

    public static function moveActivity(bool $getShared = true): MoveActivity
    {
        if ($getShared) {
            return static::getSharedInstance('moveActivity');
        }

        return new MoveActivity(
            new ProgressRepository(Database::connect()),
            new HistoryRepository(Database::connect()),
            new ListRepository(Database::connect()),
            service('catalog'),
        );
    }
}
