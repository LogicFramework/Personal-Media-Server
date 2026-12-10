<?php

namespace Config;

use App\Autoload\ModuleFileLocator;
use CodeIgniter\Autoloader\FileLocatorInterface;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */
    /**
     * The file locator, asking each module only for what it can hold.
     *
     * @return FileLocatorInterface
     */
    public static function locator(bool $getShared = true)
    {
        if (! $getShared) {
            return new ModuleFileLocator(static::autoloader());
        }

        return static::$mocks['locator']
            ?? static::$instances['locator'] ??= new ModuleFileLocator(static::autoloader());
    }
}
