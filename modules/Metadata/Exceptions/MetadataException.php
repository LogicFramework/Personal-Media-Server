<?php

declare(strict_types=1);

namespace Modules\Metadata\Exceptions;

use RuntimeException;

/**
 * The only failure a MetadataProvider reports. Callers catch it and keep the
 * catalog as it is (MET-06).
 */
abstract class MetadataException extends RuntimeException
{
}
