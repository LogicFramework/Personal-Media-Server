<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * The highest age rating a member may see and play (PRO-05): a title rated for an older audience
 * is as invisible as one of a library the member was never given. Administrators have none.
 */
final readonly class AgeLimit
{
    /**
     * @param int  $maxAge  the oldest minimum age allowed, 0 to 18
     * @param bool $unrated whether titles without a known rating are allowed
     */
    public function __construct(
        public int $maxAge,
        public bool $unrated,
    ) {
    }

    /** @param int|null $minAge the minimum age of a title; null when it has no known rating */
    public function allows(?int $minAge): bool
    {
        return $minAge === null ? $this->unrated : $minAge <= $this->maxAge;
    }
}
