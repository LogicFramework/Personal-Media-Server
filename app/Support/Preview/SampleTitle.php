<?php

declare(strict_types=1);

namespace App\Support\Preview;

final readonly class SampleTitle
{
    public function __construct(
        public string $slug,
        public string $name,
        public int $year,
        public int $minutes,
        public string $genre,
        public int $art,
        public int $percent,
        public bool $watched,
        public bool $recent,
    ) {
    }

    public function minutesLeft(): int
    {
        return (int) ceil($this->minutes * (100 - $this->percent) / 100);
    }
}
