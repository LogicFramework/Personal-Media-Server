<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * Per-member limits of contract revision 2: simultaneous streams (Direct Play included), the
 * highest quality, and how retries and abandoned streams count.
 *
 * @internal
 */
final class MemberLimitsTest extends SessionTestCase
{
    /** @param array<string, mixed> $limits */
    private function limit(array $limits): void
    {
        service('members')->setLimits((int) $this->admin->id, (int) $this->ana->id, $limits + ['allow_transcoding' => true], null);
        $this->freshServices();
    }

    public function testASecondFileIsRefusedAtTheStreamLimitEvenInDirectPlay(): void
    {
        $this->limit(['max_streams' => 1]);
        $one = $this->mediaFile('one.mp4');
        $two = $this->mediaFile('two.mp4');
        $this->watchAs($this->ana);

        $this->started($one);

        $this->assertProblem($this->play($two), 409, 'stream_limit_reached');
        $this->assertSame(1, $this->db->table('playback_sessions')->where('revoked_at', null)->countAllResults());
    }

    public function testARetryOrReloadOfTheSameFileCostsNoSlot(): void
    {
        $this->limit(['max_streams' => 1]);
        $one = $this->mediaFile('one.mp4');
        $this->watchAs($this->ana);

        $this->started($one);
        $this->started($one);
        $this->started($one);

        $this->addToAssertionCount(1);
    }

    public function testAnAbandonedStreamFreesItsSlotAfterTheIdleWindow(): void
    {
        $this->limit(['max_streams' => 1]);
        $one = $this->mediaFile('one.mp4');
        $two = $this->mediaFile('two.mp4');
        $this->watchAs($this->ana);

        $this->started($one);
        $this->assertProblem($this->play($two), 409, 'stream_limit_reached');

        $this->travel(3 * 3600);
        $this->started($two);
    }

    public function testASourceAboveTheQualityCapIsRefusedWhenItCannotBeScaledDown(): void
    {
        $this->limit(['max_height' => 720]);
        $file = $this->mediaFile('big.mp4');
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file), 403, 'quality_not_allowed');
    }

    public function testAMemberWithoutLimitsPlaysSeveralFilesAtOnce(): void
    {
        $one = $this->mediaFile('one.mp4');
        $two = $this->mediaFile('two.mp4');
        $this->watchAs($this->ana);

        $this->started($one);
        $this->started($two);

        $this->addToAssertionCount(1);
    }

    public function testAnAdministratorIsNeverLimited(): void
    {
        $one = $this->mediaFile('one.mp4');
        $two = $this->mediaFile('two.mp4');
        $this->watchAs($this->admin);

        $this->assertSame(['max_streams' => null, 'max_devices' => null, 'max_height' => null], array_intersect_key(
            service('members')->limitsOf((int) $this->admin->id),
            ['max_streams' => 1, 'max_devices' => 1, 'max_height' => 1],
        ));

        $this->started($one);
        $this->started($two);
    }
}
