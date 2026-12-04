<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

final readonly class Credit
{
    public function __construct(
        public int $personId,
        public string $name,
        public CreditRole $role,
        public ?string $characterName,
        public int $position,
        public ?string $profilePath,
    ) {
    }
}
