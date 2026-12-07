<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

/**
 * Why a download did not start. Every one of these is decided before anything is requested.
 */
final class Refusal
{
    public const MODULE_OFF         = 'module_off';
    public const DOWNLOADS_OFF      = 'downloads_off';
    public const NOT_AUTHORIZED     = 'source_not_authorized';
    public const NO_BASIS           = 'no_recorded_basis';
    public const NOT_APPROVED       = 'approval_missing';
    public const HOST_NOT_ALLOWED   = 'host_not_allowed';
    public const NO_ADDRESS         = 'no_address';
    public const IMPORT_ROOT        = 'import_root_unusable';
    public const NO_ROOM            = 'no_room';
}
