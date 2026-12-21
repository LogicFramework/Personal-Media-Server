<?php

declare(strict_types=1);

namespace Modules\Access\Services;

/**
 * What GET /api/v1/server says about this installation (docs/mobile-contract-v2.md §1).
 */
final class InstanceInfo
{
    public const CONTRACT_REVISION = 2;
    public const KEY_ID            = 'Access.instanceId';
    public const KEY_NAME          = 'Access.serverName';

    public function __construct(
        private readonly MailSettings $mail,
        private readonly CaptchaSettings $captcha,
    ) {
    }

    /** Random, stable, not secret; created on first use and kept in the settings table. */
    public function instanceId(): string
    {
        $id = service('settings')->get(self::KEY_ID);

        if (is_string($id) && $id !== '') {
            return $id;
        }

        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $id       = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        service('settings')->set(self::KEY_ID, $id);

        return $id;
    }

    public function serverName(): string
    {
        $name = service('settings')->get(self::KEY_NAME);

        return is_string($name) && $name !== '' ? $name : 'Personal Media Server';
    }

    public function setServerName(string $name): void
    {
        service('settings')->set(self::KEY_NAME, mb_substr(trim($name), 0, 60));
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'product'           => 'pms',
            'api'               => 1,
            'contract_revision' => self::CONTRACT_REVISION,
            'api_revisions'     => [1, 2],
            'capabilities'      => [
                'email_code_login', 'invitations', 'refresh_credentials', 'native_authorization',
                'tv_pairing', 'effective_permissions', 'sessions', 'two_factor',
            ],
            'instance_id'       => $this->instanceId(),
            'server_name'       => $this->serverName(),
            'login'             => [
                'member'               => ['email_code'],
                'admin'                => ['password', 'email_code'],
                'code_length'          => LoginChallenges::CODE_LENGTH,
                'code_ttl_seconds'     => LoginChallenges::CODE_TTL,
                'resend_after_seconds' => LoginChallenges::RESEND_AFTER,
            ],
            'captcha'           => $this->captcha->publicInfo(),
            'mail_configured'   => $this->mail->isConfigured(),
        ];
    }
}
