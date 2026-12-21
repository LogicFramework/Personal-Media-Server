<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use App\Controllers\AdminController as AdminShell;

/**
 * The administration pages of this module: the shared base, with the views
 * of this module.
 */
abstract class AdminController extends AdminShell
{
    /**
     * @param string               $name    view below Views/
     * @param string               $section entry of the administration navigation
     * @param array<string, mixed> $data
     */
    protected function page(string $name, string $section, string $title, array $data = []): string
    {
        return $this->adminPage('Modules\Admin\Views\\' . $name, $section, $title, $data);
    }
}
