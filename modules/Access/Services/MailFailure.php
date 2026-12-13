<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use RuntimeException;

/** A message could not be sent. The category is safe to show; no server dialogue or secret is kept. */
final class MailFailure extends RuntimeException
{
    public const CATEGORIES = ['not_configured', 'connection', 'tls', 'auth', 'sender', 'recipient', 'unknown'];

    public function __construct(public readonly string $category)
    {
        parent::__construct('mail:' . $category);
    }
}
