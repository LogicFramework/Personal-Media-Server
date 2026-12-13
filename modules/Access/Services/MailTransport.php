<?php

declare(strict_types=1);

namespace Modules\Access\Services;

interface MailTransport
{
    /** @throws MailFailure */
    public function send(string $to, string $subject, string $text, string $html): void;
}
