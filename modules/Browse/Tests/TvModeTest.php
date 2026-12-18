<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Pages are laid out for a television remote when the browser is a television's or the visitor chose it.
 *
 * @internal
 */
final class TvModeTest extends ActivityTestCase
{
    private const GOOGLE_TV = 'Mozilla/5.0 (Linux; Android 12; Chromecast HD Build/STTE.230319.008; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/120.0 Mobile Safari/537.36 GoogleTV';
    private const DESKTOP   = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected function tearDown(): void
    {
        service('superglobals')->unsetServer('HTTP_USER_AGENT')->unsetCookie('pms_tv');
        parent::tearDown();
    }

    private function html(string $agent, ?string $choice = null): string
    {
        $globals = service('superglobals')->setServer('HTTP_USER_AGENT', $agent);

        if ($choice === null) {
            $globals->unsetCookie('pms_tv');
        } else {
            $globals->setCookie('pms_tv', $choice);
        }

        $page = (string) $this->visit('/')->response()->getBody();

        return substr($page, (int) strpos($page, '<html'), 200);
    }

    public function testATelevisionBrowserGetsTvModeAndTheChoiceWins(): void
    {
        $this->watchAs($this->ana);

        $this->assertStringContainsString(' data-tv>', $this->html(self::GOOGLE_TV));
        $this->assertStringNotContainsString('data-tv', $this->html(self::DESKTOP));
        $this->assertStringContainsString(' data-tv>', $this->html(self::DESKTOP, '1'));
        $this->assertStringNotContainsString('data-tv', $this->html(self::GOOGLE_TV, '0'));
    }

    public function testTheProfileMenuOffersTheSwitch(): void
    {
        $this->watchAs($this->ana);
        service('superglobals')->setServer('HTTP_USER_AGENT', self::DESKTOP);

        $page = (string) $this->visit('/')->response()->getBody();
        $this->assertStringContainsString('data-tv-toggle aria-pressed="false"', $page);
        $this->assertStringContainsString(esc(lang('App.tv.off')), $page);
    }
}
