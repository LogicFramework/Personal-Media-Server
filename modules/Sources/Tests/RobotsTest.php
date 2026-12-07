<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Fetch\Robots;

/**
 * @internal
 */
final class RobotsTest extends CIUnitTestCase
{
    private const AGENT = 'PersonalMediaServer';

    public function testDisallowAndTheLongestRuleWins(): void
    {
        $robots = Robots::parse("User-agent: *\nDisallow: /private/\nAllow: /private/open/\nDisallow: /*.json$\n", self::AGENT);

        $this->assertTrue($robots->allows('/shows'));
        $this->assertFalse($robots->allows('/private/x'));
        $this->assertTrue($robots->allows('/private/open/x'));
        $this->assertFalse($robots->allows('/feed.json'));
        $this->assertTrue($robots->allows('/feed.json.html'));
    }

    public function testOurOwnGroupBeatsTheGeneralOne(): void
    {
        $text = "User-agent: *\nDisallow: /\n\nUser-agent: PersonalMediaServer\nDisallow: /admin\nCrawl-delay: 30\n";

        $robots = Robots::parse($text, self::AGENT);

        $this->assertTrue($robots->allows('/shows'));
        $this->assertFalse($robots->allows('/admin/x'));
        $this->assertSame(30, $robots->crawlDelay);
        $this->assertFalse(Robots::parse($text, 'OtherBot')->allows('/shows'));
    }

    public function testAnEmptyDisallowAllowsEverythingAndAnAbsentFileToo(): void
    {
        $this->assertTrue(Robots::parse("User-agent: *\nDisallow:\n", self::AGENT)->allows('/anything'));
        $this->assertTrue(Robots::allowAll()->allows('/anything'));
        $this->assertTrue(Robots::parse('<html>not a robots file</html>', self::AGENT)->allows('/anything'));
        $this->assertFalse(Robots::parse("user-agent: *\r\ndisallow: /\r\n", self::AGENT)->allows('/x'));
    }

    public function testSeveralAgentsShareAGroupAndCommentsAreIgnored(): void
    {
        $robots = Robots::parse("User-agent: GoogleBot\nUser-agent: PersonalMediaServer # us\nDisallow: /a # no\n", self::AGENT);

        $this->assertFalse($robots->allows('/a'));
        $this->assertTrue($robots->allows('/b'));
    }

    public function testAPathMatchesFromItsStartOnly(): void
    {
        $robots = Robots::parse("User-agent: *\nDisallow: /tv\n", self::AGENT);

        $this->assertFalse($robots->allows('/tv/show'));
        $this->assertFalse($robots->allows('/tvshows'));
        $this->assertTrue($robots->allows('/movies/tv'));
    }
}
