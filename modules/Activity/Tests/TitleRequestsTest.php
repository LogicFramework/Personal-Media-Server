<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use CodeIgniter\Events\Events;
use InvalidArgumentException;
use Modules\Activity\Services\TitleRequests;
use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * The cap of open title requests holds when requests arrive together.
 *
 * @internal
 */
final class TitleRequestsTest extends ActivityTestCase
{
    public function testAParallelRequestCannotPushPastTheCap(): void
    {
        $user     = (int) $this->ana->id;
        $requests = new TitleRequests($this->db);

        for ($i = 1; $i < TitleRequests::MAX_OPEN; $i++) {
            $requests->add($user, "Film {$i}");
        }

        // Another worker's insert lands right after this one has counted.
        $raced = false;
        $other = function ($query) use (&$raced, $user): void {
            if (! $raced && preg_match('/^\s*SELECT COUNT.*title_requests/is', (string) $query) === 1) {
                $raced = true;
                $this->db->table('title_requests')->insert(['user_id' => $user, 'text' => 'Parallel']);
            }
        };
        Events::on('DBQuery', $other);

        try {
            $requests->add($user, 'One more');
        } catch (InvalidArgumentException) {
            // Refusing is fine as well.
        } finally {
            Events::removeListener('DBQuery', $other);
        }

        $this->assertLessThanOrEqual(TitleRequests::MAX_OPEN, $requests->openCount());

        // Whatever happened above, the cap now refuses.
        if ($requests->openCount() < TitleRequests::MAX_OPEN) {
            $requests->add($user, 'Last one');
        }

        $this->expectException(InvalidArgumentException::class);
        $requests->add($user, 'Too many');
    }
}
