<?php

declare(strict_types=1);

namespace Modules\Identity\Config;

use CodeIgniter\Config\BaseService;
use Modules\Identity\Models\ProfileModel;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\ActiveProfile;
use Modules\Identity\Services\AttemptThrottle;
use Modules\Identity\Services\AuditLog;
use Modules\Identity\Services\ProfileService;
use Modules\Identity\Services\SignInService;

class Services extends BaseService
{
    public static function accounts(bool $getShared = true): AccountService
    {
        if ($getShared) {
            return static::getSharedInstance('accounts');
        }

        return new AccountService(static::auditLog(), static::signIn());
    }

    public static function signIn(bool $getShared = true): SignInService
    {
        if ($getShared) {
            return static::getSharedInstance('signIn');
        }

        return new SignInService(
            new AttemptThrottle(service('throttler'), config(Identity::class)),
            config(Identity::class),
        );
    }

    public static function profiles(bool $getShared = true): ProfileService
    {
        if ($getShared) {
            return static::getSharedInstance('profiles');
        }

        return new ProfileService(
            model(ProfileModel::class, false),
            static::signIn(),
            static::auditLog(),
            config(Identity::class),
        );
    }

    public static function activeProfile(bool $getShared = true): ActiveProfile
    {
        if ($getShared) {
            return static::getSharedInstance('activeProfile');
        }

        return new ActiveProfile(static::profiles(), config(Identity::class));
    }

    public static function auditLog(bool $getShared = true): AuditLog
    {
        if ($getShared) {
            return static::getSharedInstance('auditLog');
        }

        return new AuditLog(db_connect());
    }
}
