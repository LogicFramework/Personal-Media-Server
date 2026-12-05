<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

/**
 * One finding. Both texts are ready to show to an administrator and must not
 * contain secrets.
 */
final readonly class CheckResult
{
    public Text $nameText;
    public Text $detailText;

    /** The name in the current language. */
    public string $name;

    public string $detail;

    public function __construct(public Status $status, Text|string $name, Text|string $detail)
    {
        $this->nameText   = is_string($name) ? Text::raw($name) : $name;
        $this->detailText = is_string($detail) ? Text::raw($detail) : $detail;
        $this->name       = $this->nameText->render();
        $this->detail     = $this->detailText->render();
    }

    public static function ok(Text|string $name, Text|string $detail): self
    {
        return new self(Status::Ok, $name, $detail);
    }

    public static function warning(Text|string $name, Text|string $detail): self
    {
        return new self(Status::Warning, $name, $detail);
    }

    public static function failed(Text|string $name, Text|string $detail): self
    {
        return new self(Status::Failed, $name, $detail);
    }

    public static function skipped(Text|string $name, Text|string $detail): self
    {
        return new self(Status::Skipped, $name, $detail);
    }
}
