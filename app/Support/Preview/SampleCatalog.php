<?php

declare(strict_types=1);

namespace App\Support\Preview;

/**
 * Invented titles for the design preview (docs/UI-UX.md). The real screens read
 * the catalog; this class goes away with the preview.
 */
final class SampleCatalog
{
    /** Row length limit of the interface. */
    public const ROW_LIMIT = 20;

    public const GENRES = ['action', 'comedy', 'drama', 'thriller'];
    public const SORTS  = ['added', 'title', 'year'];

    // slug => name, year, minutes, genre, art, percent watched, watched, new; oldest addition first.
    private const TITLES = [
        'field-notes'       => ['Field Notes', 2016, 88, 'comedy', 2, 0, true, false],
        'winter-signal'     => ['Winter Signal', 2018, 117, 'drama', 8, 0, false, false],
        'glass-harbor'      => ['Glass Harbor', 2020, 99, 'thriller', 7, 0, false, false],
        'meridian'          => ['Meridian', 2022, 134, 'action', 6, 0, true, false],
        'low-tide'          => ['Low Tide', 2017, 109, 'thriller', 5, 25, false, false],
        'salt-and-iron'     => ['Salt and Iron', 2021, 128, 'action', 3, 0, true, false],
        'the-quiet-orchard' => ['The Quiet Orchard', 2019, 104, 'drama', 2, 62, false, false],
        'paper-satellites'  => ['Paper Satellites', 2024, 96, 'comedy', 4, 0, false, true],
        'second-sun'        => ['Second Sun', 2025, 121, 'action', 6, 0, false, true],
        'northern-line'     => ['Northern Line', 2023, 112, 'drama', 1, 0, false, true],
    ];

    private const CAST = ['Ana Marin', 'Victor Hale', 'Noor Saleh', 'Ilie Dobre'];

    /**
     * @return list<SampleTitle> newest addition first
     */
    public function all(): array
    {
        $titles = [];

        foreach (array_reverse(self::TITLES) as $slug => $row) {
            $titles[] = new SampleTitle($slug, ...$row);
        }

        return $titles;
    }

    public function find(string $slug): ?SampleTitle
    {
        return isset(self::TITLES[$slug]) ? new SampleTitle($slug, ...self::TITLES[$slug]) : null;
    }

    /**
     * @return list<SampleTitle>
     */
    public function inProgress(): array
    {
        return array_values(array_filter($this->all(), static fn (SampleTitle $t): bool => $t->percent > 0));
    }

    /**
     * The last title in progress; with nothing in progress, the newest addition.
     */
    public function featured(): SampleTitle
    {
        return $this->inProgress()[0] ?? $this->all()[0];
    }

    /**
     * @return list<SampleTitle>
     */
    public function search(string $query, bool $unwatched, string $genre, string $sort): array
    {
        $found = array_values(array_filter(
            $this->all(),
            static fn (SampleTitle $t): bool => ($query === '' || mb_stripos($t->name, $query) !== false)
                && (! $unwatched || ! $t->watched)
                && ($genre === '' || $t->genre === $genre),
        ));

        if ($sort === 'title') {
            usort($found, static fn (SampleTitle $a, SampleTitle $b): int => strcasecmp($a->name, $b->name));
        } elseif ($sort === 'year') {
            usort($found, static fn (SampleTitle $a, SampleTitle $b): int => $b->year <=> $a->year);
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    public function cast(): array
    {
        return self::CAST;
    }
}
