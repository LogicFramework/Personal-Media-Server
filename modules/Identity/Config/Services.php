<?php

declare(strict_types=1);

namespace Modules\Identity\Config;

use CodeIgniter\Config\BaseService;
use Config\AuthToken;
use Modules\Identity\Models\ProfileModel;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\ActiveProfile;
use Modules\Identity\Services\AttemptThrottle;
use Modules\Identity\Services\AuditLog;
use Modules\Identity\Services\ClientContext;
use Modules\Identity\Services\DeviceService;
use Modules\Identity\Services\FirstSetup;
use Modules\Identity\Services\PairingService;
use Modules\Identity\Services\ProfileService;
use Modules\Identity\Services\SignInService;
use Modules\Identity\Services\TwoFactor;

class Services extends BaseService
{
    public static function accounts(bool $getShared = true): AccountService
    {
        if ($getShared) {
            return static::getSharedInstance('accounts');
        }

        return new AccountService(static::auditLog(), static::signIn());
    }

    public static function attemptThrottle(bool $getShared = true): AttemptThrottle
    {
        if ($getShared) {
            return static::getSharedInstance('attemptThrottle');
        }

        return new AttemptThrottle(service('throttler'), config(Identity::class));
    }

    public static function signIn(bool $getShared = true): SignInService
    {
        if ($getShared) {
            return static::getSharedInstance('signIn');
        }

        return new SignInService(
            static::attemptThrottle(false),
            config(Identity::class),
        );
    }

    public static function devices(bool $getShared = true): DeviceService
    {
        if ($getShared) {
            return static::getSharedInstance('devices');
        }

        return new DeviceService(db_connect(), static::signIn(), static::auditLog(), config(AuthToken::class));
    }

    public static function pairing(bool $getShared = true): PairingService
    {
        if ($getShared) {
            return static::getSharedInstance('pairing');
        }

        return new PairingService(
            db_connect(),
            static::devices(),
            static::signIn(),
            static::attemptThrottle(false),
            static::auditLog(),
        );
    }

    /**
     * The session or the device of this request; shared, so that every service sees the same one.
     */
    public static function clientContext(bool $getShared = true): ClientContext
    {
        if ($getShared) {
            return static::getSharedInstance('clientContext');
        }

        return new ClientContext();
    }

    public static function firstSetup(bool $getShared = true): FirstSetup
    {
        if ($getShared) {
            return static::getSharedInstance('firstSetup');
        }

        return new FirstSetup(
            WRITEPATH . 'setup.code',
            static::accounts(),
            static::signIn(),
            static::attemptThrottle(false),
            static::auditLog(),
        );
    }

    public static function profiles(bool $getShared = true): ProfileService
    {
        if ($getShared) {
            return static::getSharedInstance('profiles');
        }

        return new ProfileService(model(ProfileModel::class, false), config(Identity::class));
    }

    public static function activeProfile(bool $getShared = true): ActiveProfile
    {
        if ($getShared) {
            return static::getSharedInstance('activeProfile');
        }

        return new ActiveProfile(static::profiles());
    }

    public static function auditLog(bool $getShared = true): AuditLog
    {
        if ($getShared) {
            return static::getSharedInstance('auditLog');
        }

        return new AuditLog(db_connect());
    }

    /** Two-factor sign-in with an authenticator app (ACC-03). */
    public static function twoFactor(bool $getShared = true): TwoFactor
    {
        if ($getShared) {
            return static::getSharedInstance('twoFactor');
        }

        return new TwoFactor(db_connect(), static::attemptThrottle(false), static::auditLog(), config(Identity::class));
    }
}
