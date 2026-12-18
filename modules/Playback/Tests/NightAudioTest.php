<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Night mode for sound happens in the browser; the server only remembers whether the person wants
 * it, for every device.
 *
 * @internal
 */
final class NightAudioTest extends ActivityTestCase
{
    public function testTheChoiceIsRememberedForThePersonAndGivenToThePlayer(): void
    {
        $movie = $this->movie('Small Film');
        $this->watchAs($this->ana);

        $page = (string) $this->visit('play/' . $movie['file'])->response()->getBody();
        $this->assertStringContainsString('data-night-audio="0"', $page);
        $this->assertStringContainsString('data-night', $page);

        $me = $this->api('PATCH', 'api/v1/me', ['night_audio' => true]);
        $me->assertStatus(200);
        $this->assertTrue($this->json($me)['identity']['night_audio'] ?? $this->json($me)['night_audio'] ?? null);
        $this->seeInDatabase('profiles', ['user_id' => $this->ana->id, 'night_audio' => 1]);

        $this->freshServices();
        $this->watchAs($this->ana);
        $this->assertStringContainsString('data-night-audio="1"', (string) $this->visit('play/' . $movie['file'])->response()->getBody());

        // Anything but true or false changes nothing.
        $this->api('PATCH', 'api/v1/me', ['night_audio' => 'yes'])->assertStatus(422);
        $this->seeInDatabase('profiles', ['user_id' => $this->ana->id, 'night_audio' => 1]);

        // Another person's choice is their own.
        $this->seeInDatabase('profiles', ['user_id' => $this->admin->id, 'night_audio' => 0]);
    }
}
