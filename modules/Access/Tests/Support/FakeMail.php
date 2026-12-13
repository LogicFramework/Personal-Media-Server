<?php

declare(strict_types=1);

namespace Modules\Access\Tests\Support;

use Modules\Access\Services\MailFailure;
use Modules\Access\Services\MailTransport;

/** A local mail capture for tests: messages are kept in memory, nothing leaves the process. */
final class FakeMail implements MailTransport
{
    /** @var list<array{to: string, subject: string, text: string, html: string}> */
    public array $sent = [];

    public ?string $failWith = null;

    public function send(string $to, string $subject, string $text, string $html): void
    {
        if ($this->failWith !== null) {
            throw new MailFailure($this->failWith);
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html];
    }

    /** The six-digit code in the latest message to an address, or null. */
    public function lastCode(string $to): ?string
    {
        foreach (array_reverse($this->sent) as $m) {
            if ($m['to'] === $to && preg_match('/\b(\d{6})\b/', $m['text'], $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    public function countTo(string $to): int
    {
        return count(array_filter($this->sent, static fn (array $m): bool => $m['to'] === $to));
    }
}
