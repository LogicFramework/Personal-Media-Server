<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use Modules\Activity\Services\Rules\ProgressRecorder;
use Modules\Activity\Services\Rules\WatchState;

/**
 * Parts of a title that goes on in another file.
 *
 * @internal
 */
final class PartProgressTest extends RulesTestCase
{
    public function testAPartThatGoesOnNeverCompletesTheTitle(): void
    {
        $recorder = new ProgressRecorder();

        $near    = $recorder->record(null, 3_500_000, 3_600_000, self::at(1), completes: false);
        $unknown = $recorder->record(null, 90_000, null, self::at(1), ended: true, completes: false);

        $this->assertSame([WatchState::Partial, 0], [$near?->state, $near?->playCount]);
        $this->assertSame(WatchState::Partial, $unknown?->state);

        $following = $near->atStartOfNextPart();
        $this->assertSame([WatchState::Partial, 0, null], [$following->state, $following->positionMs, $following->durationMs]);
    }
}
