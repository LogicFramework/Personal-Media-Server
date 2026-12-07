<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

use Modules\Library\Support\OpenBasedir;

/**
 * What the running PHP offers. Not final, so that tests can describe another one.
 */
class PhpRuntime
{
    public function version(): string
    {
        return PHP_VERSION;
    }

    public function hasExtension(string $name): bool
    {
        return extension_loaded($name);
    }

    /** False also for functions listed in disable_functions. */
    public function hasFunction(string $name): bool
    {
        return function_exists($name);
    }

    public function hasPasswordAlgorithm(string $name): bool
    {
        return in_array($name, password_algos(), true);
    }

    public function isEnabled(string $setting): bool
    {
        return filter_var(ini_get($setting), FILTER_VALIDATE_BOOL);
    }

    /** The open_basedir of this process; empty without a restriction. */
    public function openBasedir(): string
    {
        return OpenBasedir::current();
    }

    /** The account that runs this process; null where it cannot be told. */
    public function userId(): ?int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : null;
    }
}
