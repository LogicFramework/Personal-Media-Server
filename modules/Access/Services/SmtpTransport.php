<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use Config\Email as EmailConfig;
use Throwable;

/**
 * Sends through the administrator's SMTP account with CodeIgniter's mail library. The library's
 * debug text contains the authentication dialogue, so it is only searched for the kind of failure
 * and never logged or returned.
 */
final class SmtpTransport implements MailTransport
{
    public function __construct(private readonly MailSettings $settings)
    {
    }

    public function send(string $to, string $subject, string $text, string $html): void
    {
        if (! $this->settings->isConfigured()) {
            throw new MailFailure('not_configured');
        }

        // The library splits and rewrites what it is given: it gets one plain address or nothing.
        if (Members::normalizeEmail($to) !== mb_strtolower($to)) {
            throw new MailFailure('recipient');
        }

        $c      = $this->settings->get();
        $config = new EmailConfig();

        $config->protocol       = 'smtp';
        $config->SMTPHost       = $c['host'];
        $config->SMTPPort       = $c['port'];
        $config->SMTPUser       = $c['username'];
        $config->SMTPPass       = $this->settings->password();
        $config->SMTPCrypto     = $c['tls'] === 'tls' ? 'ssl' : 'tls';
        $config->SMTPTimeout    = 8;
        $config->SMTPKeepAlive  = false;
        $config->mailType       = 'html';
        $config->charset        = 'UTF-8';
        $config->newline        = "\r\n";
        $config->CRLF           = "\r\n";
        $config->wordWrap       = false;

        if ($c['tls'] === 'none') {
            $config->SMTPCrypto = '';
        }

        try {
            $email = new \CodeIgniter\Email\Email($config);
            $email->setFrom($c['from_email'], $c['from_name']);
            $email->setTo($to);
            $email->setSubject($subject);
            $email->setMessage($html);
            $email->setAltMessage($text);
            $sent = $email->send(false);
            $dump = $sent ? '' : (string) $email->printDebugger([]);
        } catch (Throwable $e) {
            log_message('warning', 'Mail failed: ' . $e::class);

            throw new MailFailure('unknown');
        }

        if (! $sent) {
            throw new MailFailure(self::classify($dump));
        }
    }

    public static function classify(string $dump): string
    {
        $d = strtolower($dump);

        return match (true) {
            str_contains($d, 'authenticate') || str_contains($d, 'smtp auth') || str_contains($d, '535 ') => 'auth',
            str_contains($d, 'starttls') || str_contains($d, 'ssl') || str_contains($d, 'crypto') => 'tls',
            str_contains($d, 'unable to connect') || str_contains($d, 'connection') || str_contains($d, 'timed out') || str_contains($d, 'resolve') => 'connection',
            str_contains($d, 'mail from') || str_contains($d, 'sender') => 'sender',
            str_contains($d, 'rcpt') || str_contains($d, 'recipient') => 'recipient',
            default => 'unknown',
        };
    }
}
