<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Settings\Config\Settings as BaseSettings;

/**
 * The settings library's defaults. Declared here so that config('Settings') is
 * found at once and not searched for in every namespace on every request.
 */
class Settings extends BaseSettings
{
}
