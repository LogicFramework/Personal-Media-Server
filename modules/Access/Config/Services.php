<?php

declare(strict_types=1);

namespace Modules\Access\Config;

use CodeIgniter\Config\BaseService;
use Modules\Access\Services\AccessLogin;
use Modules\Access\Services\AccessMail;
use Modules\Access\Services\AfterResponse;
use Modules\Access\Services\AppCredentials;
use Modules\Access\Services\Captcha;
use Modules\Access\Services\CaptchaSettings;
use Modules\Access\Services\DevSignIn;
use Modules\Access\Services\Grants;
use Modules\Access\Services\InstanceInfo;
use Modules\Access\Services\Invitations;
use Modules\Access\Services\LoginChallenges;
use Modules\Access\Services\MailSettings;
use Modules\Access\Services\MailTransport;
use Modules\Access\Services\Members;
use Modules\Access\Services\NativeAuthorizations;
use Modules\Access\Services\Permissions;
use Modules\Access\Services\Recovery;
use Modules\Access\Services\SessionRegistry;
use Modules\Access\Services\SmtpTransport;
use Modules\Identity\Services\WebSessions;

class Services extends BaseService
{
    public static function mailSettings(bool $getShared = true): MailSettings
    {
        return $getShared ? static::getSharedInstance('mailSettings') : new MailSettings();
    }

    public static function mailTransport(bool $getShared = true): MailTransport
    {
        return $getShared ? static::getSharedInstance('mailTransport') : new SmtpTransport(static::mailSettings());
    }

    public static function captchaSettings(bool $getShared = true): CaptchaSettings
    {
        return $getShared ? static::getSharedInstance('captchaSettings') : new CaptchaSettings();
    }

    public static function captcha(bool $getShared = true): Captcha
    {
        return $getShared ? static::getSharedInstance('captcha') : new Captcha(static::captchaSettings());
    }

    public static function instanceInfo(bool $getShared = true): InstanceInfo
    {
        return $getShared ? static::getSharedInstance('instanceInfo') : new InstanceInfo(static::mailSettings(), static::captchaSettings());
    }

    public static function accessMail(bool $getShared = true): AccessMail
    {
        return $getShared ? static::getSharedInstance('accessMail') : new AccessMail(static::mailTransport(), static::instanceInfo());
    }

    public static function members(bool $getShared = true): Members
    {
        return $getShared ? static::getSharedInstance('members') : new Members(db_connect(), service('auditLog'), service('signIn'));
    }

    public static function devSignIn(bool $getShared = true): DevSignIn
    {
        return $getShared ? static::getSharedInstance('devSignIn') : new DevSignIn(db_connect(), static::members(), static::accessGrants());
    }

    public static function accessGrants(bool $getShared = true): Grants
    {
        return $getShared ? static::getSharedInstance('accessGrants') : new Grants(db_connect(), static::members(), service('auditLog'));
    }

    public static function invitations(bool $getShared = true): Invitations
    {
        return $getShared ? static::getSharedInstance('invitations') : new Invitations(db_connect(), static::accessGrants(), service('auditLog'));
    }

    public static function loginChallenges(bool $getShared = true): LoginChallenges
    {
        if ($getShared) {
            return static::getSharedInstance('loginChallenges');
        }

        return new LoginChallenges(
            db_connect(),
            service('throttler'),
            static::members(),
            static::invitations(),
            static::accessGrants(),
            static::mailSettings(),
            static::accessMail(),
            service('auditLog'),
            static::afterResponse(),
        );
    }

    public static function afterResponse(bool $getShared = true): AfterResponse
    {
        return $getShared ? static::getSharedInstance('afterResponse') : AfterResponse::forThisProcess();
    }

    public static function appCredentials(bool $getShared = true): AppCredentials
    {
        return $getShared
            ? static::getSharedInstance('appCredentials')
            : new AppCredentials(db_connect(), service('devices'), static::members(), service('auditLog'));
    }

    public static function nativeAuth(bool $getShared = true): NativeAuthorizations
    {
        if ($getShared) {
            return static::getSharedInstance('nativeAuth');
        }

        return new NativeAuthorizations(db_connect(), service('throttler'), service('devices'), static::appCredentials(), static::members());
    }

    public static function accessLogin(bool $getShared = true): AccessLogin
    {
        if ($getShared) {
            return static::getSharedInstance('accessLogin');
        }

        return new AccessLogin(service('signIn'), static::appCredentials(), static::members(), service('accounts'), service('twoFactor'), service('devices'));
    }

    public static function recovery(bool $getShared = true): Recovery
    {
        return $getShared ? static::getSharedInstance('recovery') : new Recovery(service('auditLog'));
    }

    public static function permissions(bool $getShared = true): Permissions
    {
        return $getShared ? static::getSharedInstance('permissions') : new Permissions(static::members(), static::accessGrants());
    }

    public static function sessionRegistry(bool $getShared = true): SessionRegistry
    {
        if ($getShared) {
            return static::getSharedInstance('sessionRegistry');
        }

        return new SessionRegistry(new WebSessions(db_connect()), service('devices'));
    }
}
