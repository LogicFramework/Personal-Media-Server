<?php

declare(strict_types=1);

namespace Modules\Access\Services;

/**
 * The SMTP account this server sends sign-in codes and invitations with. Each installation has
 * its own; there is no relay and no default. The password is sealed and never shown again:
 * saving the form with an empty password keeps the old one.
 */
final class MailSettings
{
    public const TLS_MODES = ['none', 'starttls', 'tls'];

    private const PREFIX   = 'Access.mail';
    private const PASSWORD = 'Access.mailPasswordSealed';

    /** @return array{host: string, port: int, tls: string, username: string, from_name: string, from_email: string, has_password: bool} */
    public function get(): array
    {
        $s = service('settings');

        return [
            'host'         => (string) $s->get(self::PREFIX . 'host'),
            'port'         => (int) ($s->get(self::PREFIX . 'port') ?: 587),
            'tls'          => in_array($s->get(self::PREFIX . 'tls'), self::TLS_MODES, true) ? (string) $s->get(self::PREFIX . 'tls') : 'starttls',
            'username'     => (string) $s->get(self::PREFIX . 'username'),
            'from_name'    => (string) $s->get(self::PREFIX . 'fromName'),
            'from_email'   => (string) $s->get(self::PREFIX . 'fromEmail'),
            'has_password' => SealedSetting::has(self::PASSWORD),
        ];
    }

    public function isConfigured(): bool
    {
        $c = $this->get();

        return $c['host'] !== '' && filter_var($c['from_email'], FILTER_VALIDATE_EMAIL) !== false;
    }

    public function password(): string
    {
        return SealedSetting::read(self::PASSWORD);
    }

    /**
     * @param array<string, mixed> $input host, port, tls, username, password (empty keeps the saved one),
     *                                    clear_password, from_name, from_email
     *
     * @throws AccessException
     */
    public function save(array $input): void
    {
        $errors = [];
        $host   = trim((string) ($input['host'] ?? ''));
        $port   = (int) ($input['port'] ?? 0);
        $tls    = (string) ($input['tls'] ?? '');
        $from   = trim((string) ($input['from_email'] ?? ''));

        if (preg_match('/\A[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?\z/', $host) !== 1) {
            $errors['host'] = lang('Access.mail.errHost');
        }

        if ($port < 1 || $port > 65535) {
            $errors['port'] = lang('Access.mail.errPort');
        }

        if (! in_array($tls, self::TLS_MODES, true)) {
            $errors['tls'] = lang('Access.mail.errTls');
        }

        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false || strlen($from) > 254) {
            $errors['from_email'] = lang('Access.mail.errFrom');
        }

        $username = (string) ($input['username'] ?? '');
        $password = (string) ($input['password'] ?? '');

        if (preg_match('/[\r\n\0]/', $username . $password . (string) ($input['from_name'] ?? '')) === 1 || strlen($password) > 255) {
            $errors['username'] = lang('Access.mail.errChars');
        }

        if ($errors !== []) {
            throw AccessException::invalid($errors);
        }

        $s = service('settings');
        $s->set(self::PREFIX . 'host', $host);
        $s->set(self::PREFIX . 'port', $port);
        $s->set(self::PREFIX . 'tls', $tls);
        $s->set(self::PREFIX . 'username', $username);
        $s->set(self::PREFIX . 'fromName', mb_substr(trim((string) ($input['from_name'] ?? '')), 0, 60));
        $s->set(self::PREFIX . 'fromEmail', $from);

        if (! empty($input['clear_password'])) {
            SealedSetting::forget(self::PASSWORD);
        } elseif ($password !== '') {
            SealedSetting::save(self::PASSWORD, $password);
        }
    }
}
