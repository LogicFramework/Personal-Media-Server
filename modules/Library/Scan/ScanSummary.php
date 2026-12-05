<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

/**
 * The counts of one scan run, filled in while it works.
 */
final class ScanSummary
{
    private const MAX_NOTES = 20;

    public ScanStatus $status = ScanStatus::Running;
    public int $seen    = 0;
    public int $added   = 0;
    public int $changed = 0;
    public int $moved   = 0;
    public int $missing = 0;
    public int $errors  = 0;

    /** @var list<string> */
    public array $notes = [];

    public function error(string $note): void
    {
        $this->errors++;

        if (count($this->notes) < self::MAX_NOTES) {
            $this->notes[] = $note;
        }
    }

    public function message(): ?string
    {
        return $this->notes === [] ? null : implode("\n", $this->notes);
    }
}
