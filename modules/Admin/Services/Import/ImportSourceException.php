<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use RuntimeException;

/**
 * The server watch history is imported from could not be read. The message is safe to show and
 * store: an HTTP status, "unreachable" or "invalid answer", never an address or a key.
 */
final class ImportSourceException extends RuntimeException
{
}
