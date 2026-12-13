<?php

declare(strict_types=1);

namespace Modules\Access\Services;

/**
 * The messages of this server: sign-in codes, invitations and the test message. Each carries the
 * server's name and address so a reader can tell which server wrote, and comes as plain text and
 * as simple HTML with the code or link easy to select and copy. Secrets are never logged.
 */
final class AccessMail
{
    public function __construct(
        private readonly MailTransport $transport,
        private readonly InstanceInfo $instance,
    ) {
    }

    /** @throws MailFailure */
    public function sendCode(string $to, string $code, string $purpose, string $locale): void
    {
        $l    = $this->locale($locale);
        $args = [$this->instance->serverName(), $this->origin(), (string) (LoginChallenges::CODE_TTL / 60)];
        $kind = $purpose === 'invitation' ? 'codeInvite' : 'codeLogin';

        $intro   = lang('Access.mail.' . $kind . 'Intro', $args, $l);
        $expires = lang('Access.mail.codeExpires', $args, $l);
        $ignore  = lang('Access.mail.codeIgnore', $args, $l);
        $name    = lang('Access.mail.server', $args, $l);

        $text = $intro . "\n\n    " . $code . "\n\n" . $expires . "\n" . $ignore . "\n\n" . $name . "\n";
        $html = $this->wrap(
            '<p>' . esc($intro) . '</p>'
            . '<p style="font-size:32px;letter-spacing:6px;font-family:monospace;font-weight:bold;margin:16px 0;user-select:all">' . esc($code) . '</p>'
            . '<p>' . esc($expires) . '</p><p style="color:#666">' . esc($ignore) . '</p>',
            $name,
        );

        $this->transport->send($to, lang('Access.mail.codeSubject', $args, $l), $text, $html);
    }

    /** @throws MailFailure */
    public function sendInvitation(string $to, string $url, string $summary, ?int $expiresAt, string $locale): void
    {
        $l    = $this->locale($locale);
        $args = [$this->instance->serverName(), $this->origin(), $summary];
        $when = $expiresAt === null ? lang('Access.invite.never', [], $l) : gmdate('Y-m-d H:i', $expiresAt) . ' UTC';

        $intro = lang('Access.mail.inviteIntro', $args, $l);
        $what  = lang('Access.mail.inviteWhat', $args, $l);
        $until = lang('Access.mail.inviteUntil', [$when], $l);
        $note  = lang('Access.mail.inviteNote', $args, $l);
        $name  = lang('Access.mail.server', $args, $l);

        $text = $intro . "\n\n" . $what . "\n" . $until . "\n\n" . $url . "\n\n" . $note . "\n\n" . $name . "\n";
        $html = $this->wrap(
            '<p>' . esc($intro) . '</p><p>' . esc($what) . '<br>' . esc($until) . '</p>'
            . '<p><a href="' . esc($url, 'attr') . '" style="background:#e8892b;color:#1b140f;padding:10px 18px;border-radius:20px;text-decoration:none;font-weight:bold">'
            . esc(lang('Access.mail.inviteButton', [], $l)) . '</a></p>'
            . '<p style="word-break:break-all;user-select:all">' . esc($url) . '</p><p style="color:#666">' . esc($note) . '</p>',
            $name,
        );

        $this->transport->send($to, lang('Access.mail.inviteSubject', $args, $l), $text, $html);
    }

    /** @throws MailFailure */
    public function sendTest(string $to, string $locale): void
    {
        $l    = $this->locale($locale);
        $args = [$this->instance->serverName(), $this->origin()];
        $body = lang('Access.mail.testBody', $args, $l);

        $this->transport->send(
            $to,
            lang('Access.mail.testSubject', $args, $l),
            $body . "\n\n" . lang('Access.mail.server', $args, $l) . "\n",
            $this->wrap('<p>' . esc($body) . '</p>', lang('Access.mail.server', $args, $l)),
        );
    }

    private function wrap(string $inner, string $footer): string
    {
        return '<!DOCTYPE html><html><body style="font-family:Arial,sans-serif;color:#1b140f;background:#fff7ef;padding:24px">'
            . '<div style="max-width:520px;margin:auto;background:#fff;border-radius:12px;padding:24px;border-top:4px solid #e8892b">'
            . $inner . '<hr style="border:none;border-top:1px solid #eee;margin:20px 0"><p style="color:#888;font-size:12px">' . esc($footer) . '</p></div></body></html>';
    }

    private function origin(): string
    {
        return rtrim((string) config('App')->baseURL, '/');
    }

    private function locale(string $locale): string
    {
        return in_array($locale, ['en', 'ro'], true) ? $locale : 'en';
    }
}
