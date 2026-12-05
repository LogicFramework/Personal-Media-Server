<?php

declare(strict_types=1);

namespace Modules\Admin\Tests\Support;

use Modules\Admin\Health\PhpRuntime;

/**
 * A complete PHP unless a test takes something away.
 */
final class FakePhpRuntime extends PhpRuntime
{
    public string $version = '8.4.5';

    /** @var list<string> extensions, functions, algorithms and settings that are absent */
    public array $without = [];

    public ?int $userId = 33;

    public string $openBasedir = '';

    public function version(): string
    {
        return $this->version;
    }

    public function hasExtension(string $name): bool
    {
        return ! in_array($name, $this->without, true);
    }

    public function hasFunction(string $name): bool
    {
        return ! in_array($name, $this->without, true);
    }

    public function hasPasswordAlgorithm(string $name): bool
    {
        return ! in_array($name, $this->without, true);
    }

    public function isEnabled(string $setting): bool
    {
        return ! in_array($setting, $this->without, true);
    }

    public function openBasedir(): string
    {
        return $this->openBasedir;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }
}
