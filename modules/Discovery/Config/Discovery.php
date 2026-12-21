<?php

declare(strict_types=1);

namespace Modules\Discovery\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * The numbers of the suggestion formula (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md
 * §8, §9). Starting points, untuned: change them in .env as discovery.like and so on.
 */
class Discovery extends BaseConfig
{
    // Signals: what a profile did with a title.
    public float $like         = 3.0;
    public float $dislike      = -3.0;
    public float $watchedOnce  = 1.0;
    public float $watchedAgain = 1.5;

    /** A show counts fully from this many watched episodes on. */
    public int $showEpisodesFull = 5;

    /** A signal counts half after this many days. */
    public int $halfLifeDays = 365;

    /** With fewer positive signals than this, every title the account may see counts a little. */
    public int $coldStartSignals = 3;

    public float $coldStartWeight = 0.2;

    // What a person did in a title: [highest billing position (1 first), weight], and for a show
    // without a position [at least this many episodes, weight].

    /** @var list<array{int, float}> */
    public array $billing = [[3, 1.0], [10, 0.6], [30, 0.3]];

    /** @var list<array{int, float}> */
    public array $episodes = [[10, 1.0], [3, 0.6], [0, 0.3]];

    public float $director = 1.0;
    public float $writer   = 0.5;

    /** A like or dislike of the person themselves. */
    public float $personMark = 3.0;

    /** Whose other titles are candidates. */
    public int $topPeople = 40;

    /** @var array{S: float, P: float, G: float, Q: float} the parts of the score */
    public array $weights = ['S' => 0.35, 'P' => 0.30, 'G' => 0.20, 'Q' => 0.15];

    /** A missing part of a collection the profile began. */
    public float $collectionBonus = 0.10;

    /** TMDB recommends this many beside a title. */
    public int $recommendationLength = 20;

    /** Fewer votes than this, and a title is not suggested. */
    public int $minVotes = 50;

    /** How many votes a rating needs to count as much as the mean of all candidates. */
    public int $voteWeight = 300;

    /** A weighted rating of this is worth nothing, this plus the span everything. */
    public float $qualityFloor = 5.0;

    public float $qualitySpan = 4.0;

    /** Similarity and people are divided by this percentile of their positive values. */
    public int $normalizePercentile = 95;

    /** A part leads the reasons from this share of the score on. */
    public float $firstReasonShare = 0.2;

    /** Suggestions kept per profile and kind. */
    public int $perKind = 200;

    /** TMDB requests a day on behalf of one profile. */
    public int $dailyRequests = 200;

    /** A change of marks builds the list this much later, so that several build once. */
    public int $rebuildDelaySeconds = 60;

    /** A build that queued lookups builds again this much later, with what they brought. */
    public int $continueDelaySeconds = 600;

    /** The daily build covers profiles with a signal or mark within this many days. */
    public int $activeDays = 30;
}
