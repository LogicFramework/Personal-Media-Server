<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Subtitles\Providers\CombinedProvider;
use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\SubtitleCandidate;
use Modules\Subtitles\Providers\SubtitleProviderException;
use Modules\Subtitles\Providers\SubtitleQuery;
use Modules\Subtitles\Tests\Support\FakeProvider;

/**
 * @internal
 */
final class CombinedProviderTest extends CIUnitTestCase
{
    public function testResultsOfAllConfiguredProvidersAreMergedBestFirst(): void
    {
        $a = new FakeProvider([$this->candidate('a1', 10), $this->candidate('a2', 30)]);
        $b = new FakeProvider([$this->candidate('b1', 20)], name: 'other');
        $c = new FakeProvider([$this->candidate('c1', 99)], configured: false, name: 'idle');

        $found = (new CombinedProvider(2, $a, $b, $c))->search($this->query());

        $this->assertSame(['a2', 'b1'], array_map(static fn (SubtitleCandidate $x): string => $x->reference, $found));
        $this->assertSame([], $c->searches);
    }

    public function testItIsConfiguredWhenOneProviderIs(): void
    {
        $this->assertTrue((new CombinedProvider(5, new FakeProvider(configured: false), new FakeProvider()))->isConfigured());
        $this->assertFalse((new CombinedProvider(5, new FakeProvider(configured: false)))->isConfigured());
    }

    public function testOneFailingProviderDoesNotHideTheOthers(): void
    {
        $a = new FakeProvider(failWith: SubtitleProviderException::RATE_LIMITED);
        $b = new FakeProvider([$this->candidate('b1', 5)], name: 'other');

        $found = (new CombinedProvider(5, $a, $b))->search($this->query());

        $this->assertCount(1, $found);
    }

    public function testItFailsWhenEveryProviderFailed(): void
    {
        $a = new FakeProvider(failWith: SubtitleProviderException::RATE_LIMITED);
        $b = new FakeProvider(failWith: SubtitleProviderException::UNAVAILABLE, name: 'other');

        try {
            (new CombinedProvider(5, $a, $b))->search($this->query());
            $this->fail('Expected a failure.');
        } catch (SubtitleProviderException $e) {
            $this->assertSame(SubtitleProviderException::RATE_LIMITED, $e->errorCode);
        }
    }

    public function testADownloadGoesToTheProviderOfTheResult(): void
    {
        $a = new FakeProvider(file: new ProviderFile('a.srt', 'A'));
        $b = new FakeProvider(file: new ProviderFile('b.srt', 'B'), name: 'other');

        $file = (new CombinedProvider(5, $a, $b))->download(new SubtitleCandidate('other', 'x', 'ro', 'r', false));

        $this->assertSame('b.srt', $file->name);
        $this->assertSame(0, $a->downloads);
    }

    public function testADownloadFromAnUnknownProviderIsRefused(): void
    {
        $this->expectException(SubtitleProviderException::class);

        (new CombinedProvider(5, new FakeProvider()))->download(new SubtitleCandidate('nope', 'x', 'ro', 'r', false));
    }

    private function candidate(string $reference, int $score): SubtitleCandidate
    {
        return new SubtitleCandidate('subdl', $reference, 'ro', 'r', false, null, null, $score);
    }

    private function query(): SubtitleQuery
    {
        return new SubtitleQuery('Ember', 2020, null, null, 4242, 'ro');
    }
}
