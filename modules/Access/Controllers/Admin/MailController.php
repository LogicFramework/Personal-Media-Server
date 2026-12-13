<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Admin;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\I18n\Time;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\CaptchaSettings;
use Modules\Access\Services\MailFailure;
use Modules\Access\Services\Members;

/**
 * "Mail and security": the SMTP account, the test message, reCAPTCHA keys, the name of this server
 * and how to get back in from the host. Secrets are never shown again; an empty field keeps them.
 */
class MailController extends AccessAdminController
{
    private const ADDRESS = '/admin/mail';

    public function index(): string
    {
        $mail = service('mailSettings')->get();
        $old  = $this->typed('old_mail');

        $failure = null;
        $last    = (string) service('settings')->get('Access.mailLastFailure');

        if (preg_match('/\A([a-z_]+)\|(\d+)\z/', $last, $m) === 1 && in_array($m[1], \Modules\Access\Services\MailFailure::CATEGORIES, true)) {
            $failure = ['category' => $m[1], 'at' => (int) $m[2]];
        }

        $host = (string) parse_url(base_url(), PHP_URL_HOST);
        $user = $this->account();

        return $this->render('mail', 'mail', lang('AccessAdmin.mail.title'), [
            'mail'        => ($old ?? []) + $mail,
            'captcha'     => [
                'siteKey'   => (string) (session('old_captcha') ?? service('captchaSettings')->siteKey()),
                'hasSecret' => service('captchaSettings')->hasSecret(),
                'version'   => service('captchaSettings')->version(),
            ],
            'readiness'   => CaptchaSettings::readiness($host),
            'host'        => $host,
            'failure'     => $failure,
            'testTo'      => service('members')->realEmail((int) $user->id) ?? '',
            'serverName'  => service('instanceInfo')->serverName(),
            'instanceId'  => service('instanceInfo')->instanceId(),
            'tlsModes'    => \Modules\Access\Services\MailSettings::TLS_MODES,
        ]);
    }

    public function saveMail(): RedirectResponse
    {
        $typed = [
            'host'       => mb_substr($this->field('host'), 0, 253),
            'port'       => mb_substr($this->field('port'), 0, 5),
            'tls'        => $this->field('tls'),
            'username'   => mb_substr($this->field('username'), 0, 255),
            'from_name'  => mb_substr($this->field('from_name'), 0, 60),
            'from_email' => mb_substr($this->field('from_email'), 0, 254),
        ];

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal)->with('old_mail', $typed);
        }

        try {
            service('mailSettings')->save($typed + [
                'password'       => $this->field('password'),
                'clear_password' => $this->field('clear_password') === '1',
            ]);
        } catch (AccessException $e) {
            return $this->failed(self::ADDRESS, $e->getMessage())->with('old_mail', $typed);
        }

        return $this->done(self::ADDRESS, lang('AccessAdmin.mail.saved'));
    }

    public function test(): RedirectResponse
    {
        $to = Members::normalizeEmail($this->field('to'));

        if ($to === null) {
            return $this->failed(self::ADDRESS, lang('AccessAdmin.invite.errEmail'));
        }

        try {
            service('accessMail')->sendTest($to, service('request')->getLocale());
        } catch (MailFailure $e) {
            service('settings')->set('Access.mailLastFailure', $e->category . '|' . Time::now()->getTimestamp());

            return $this->failed(self::ADDRESS, lang('AccessAdmin.mail.testFailed', [lang('Access.mail.failure.' . $e->category)]));
        }

        return $this->done(self::ADDRESS, lang('AccessAdmin.mail.testSent', [$to]));
    }

    public function saveCaptcha(): RedirectResponse
    {
        $remove  = $this->field('remove') === '1';
        $siteKey = $this->field('site_key');

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal)->with('old_captcha', $siteKey);
        }

        try {
            service('captchaSettings')->save($siteKey, $this->field('secret'), $remove, $this->field('version'));
        } catch (AccessException $e) {
            return $this->failed(self::ADDRESS, $e->getMessage())->with('old_captcha', $siteKey);
        }

        return $this->done(self::ADDRESS, lang($remove ? 'AccessAdmin.captcha.removed' : 'AccessAdmin.captcha.saved'));
    }

    public function saveServer(): RedirectResponse
    {
        $name = trim($this->field('server_name'));

        if ($name === '' || mb_strlen($name) > 60 || preg_match('/\p{Cc}/u', $name) === 1) {
            return $this->failed(self::ADDRESS, lang('AccessAdmin.server.errName'));
        }

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        service('instanceInfo')->setServerName($name);

        return $this->done(self::ADDRESS, lang('AccessAdmin.server.saved'));
    }
}
