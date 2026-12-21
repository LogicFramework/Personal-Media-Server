<?php

declare(strict_types=1);

namespace App\Controllers;

/**
 * Reading posted form fields, for the controllers of every module.
 */
trait ReadsInput
{
    /**
     * A posted form field as a string; arrays and missing fields become "".
     */
    private function field(string $name): string
    {
        $value = $this->request->getPost($name);

        return is_string($value) ? $value : '';
    }
}
