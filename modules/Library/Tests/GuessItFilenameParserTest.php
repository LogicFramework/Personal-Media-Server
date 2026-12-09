<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Config\Library;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Recognition\GuessItFilenameParser;
use Modules\Library\Recognition\GuessItResultMapper;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParseIssue;
use Modules\Library\Recognition\ParseRequest;
use Modules\Library\Recognition\ParserException;
use Modules\Library\Tests\Support\FakeProcessRunner;

/**
 * @internal
 */
final class GuessItFilenameParserTest extends CIUnitTestCase
{
    public function testStartsPythonOnceAndKeepsTheKeys(): void
    {
        $runner = FakeProcessRunner::returning(new ProcessResult(0, implode("\n", [
            '{"id": 0, "ok": true, "result": {"type": "movie", "title": "First", "year": 2001, "screen_size": "1080p", "edition": ["Extended", "Remastered"]}}',
            '{"id": 1, "ok": false, "error": "ValueError: nope"}',
        ]) . "\n"));

        $results = $this->parser($runner)->parseBatch([
            41  => new ParseRequest('First (2001).mkv', LibraryKind::Movies),
            'b' => new ParseRequest("odd\nname \xff.mkv", LibraryKind::Shows),
        ]);

        $this->assertCount(1, $runner->calls);
        $this->assertSame(['/venv/python', '-I', '/app/guessit_batch.py'], $runner->calls[0]['command']);
        $this->assertSame(2, substr_count($runner->calls[0]['input'], "\n"));

        $this->assertSame([41, 'b'], array_keys($results));
        $this->assertSame(['First', 2001, '1080p', 'Extended, Remastered'], [
            $results[41]->title, $results[41]->year, $results[41]->screenSize, $results[41]->edition,
        ]);
        $this->assertSame('movie', $results[41]->raw['type']);
        $this->assertSame(ParsedKind::Unrecognized, $results['b']->kind);
        $this->assertSame([ParseIssue::ParserError], $results['b']->issues);
    }

    public function testAMixedLibraryLetsGuessItDecideTheType(): void
    {
        $runner = FakeProcessRunner::returning(new ProcessResult(0, '{"id": 0, "ok": true, "result": {"type": "movie", "title": "A"}}' . "\n" . '{"id": 1, "ok": true, "result": {"type": "movie", "title": "B"}}' . "\n"));
        $this->parser($runner)->parseBatch([
            new ParseRequest('A.mkv', LibraryKind::Mixed),
            new ParseRequest('B.mkv', LibraryKind::Movies),
        ]);

        $sent = array_map(static fn (string $l): mixed => json_decode($l, true)['type'], explode("\n", trim($runner->calls[0]['input'])));
        $this->assertSame([null, 'movie'], $sent);
    }

    public function testRealGuessItTellsShowsFromMoviesInAMixedLibrary(): void
    {
        $config   = config(Library::class);
        $parser   = new GuessItFilenameParser(service('processRunner', false), new GuessItResultMapper(), $config->pythonPath, $config->guessitScript);
        $paths    = [
            'Shows/LasFierbinti/Las.Fierbinti.S30E01.1080p.VOYO.WEB-DL.AAC2.0.H.264-SPWEB/Las.Fierbinti.S30E01.1080p.VOYO.WEB-DL.AAC2.0.H.264-SPWEB.mkv',
            'Turkish/Kurulus.Osman/Season.02/Kurulus.Osman - S02E11.mkv',
            'Movies/The.Godfather.Collection.1972-1990/The.Godfather.Part.II.1974.1080p.BluRay.x264.mkv',
            'Las.Fierbinti.S05E10.720p.WEB.mkv',
        ];
        $parsed = $parser->parseBatch(array_map(static fn (string $p): ParseRequest => new ParseRequest($p, LibraryKind::Mixed), $paths));

        $this->assertSame([ParsedKind::Episode, 'Las Fierbinti', 30], [$parsed[0]->kind, $parsed[0]->title, $parsed[0]->season]);
        $this->assertSame([ParsedKind::Episode, 2, [11]], [$parsed[1]->kind, $parsed[1]->season, $parsed[1]->episodes]);
        $this->assertSame([ParsedKind::Movie, 1974], [$parsed[2]->kind, $parsed[2]->year]);
        $this->assertSame([ParsedKind::Episode, 'Las Fierbinti', 5, [10]], [$parsed[3]->kind, $parsed[3]->title, $parsed[3]->season, $parsed[3]->episodes]);
    }

    public function testEmptyBatchStartsNothing(): void
    {
        $runner = FakeProcessRunner::returning(new ProcessResult(0, ''));

        $this->assertSame([], $this->parser($runner)->parseBatch([]));
        $this->assertSame([], $runner->calls);
    }

    /**
     * @dataProvider provideBrokenBatchIsAnError
     */
    public function testBrokenBatchIsAnError(ProcessResult $result): void
    {
        $this->expectException(ParserException::class);

        $this->parser(FakeProcessRunner::returning($result))
            ->parseBatch([new ParseRequest('a.mkv', LibraryKind::Movies)]);
    }

    /**
     * @return iterable<string, array{ProcessResult}>
     */
    public static function provideBrokenBatchIsAnError(): iterable
    {
        yield 'script failed' => [new ProcessResult(1, '', "ModuleNotFoundError: No module named 'guessit'")];

        yield 'timeout' => [new ProcessResult(-1, '', timedOut: true)];

        yield 'missing result' => [new ProcessResult(0, '')];

        yield 'not JSON' => [new ProcessResult(0, "Traceback\n")];

        yield 'wrong id' => [new ProcessResult(0, '{"id": 7, "ok": true, "result": {}}')];
    }

    public function testRealScriptAnswersEveryLine(): void
    {
        $config = config(Library::class);
        $result = service('processRunner', false)->run(
            [$config->pythonPath, '-I', $config->guessitScript],
            "not json\n{\"id\": 1}\n{\"id\": 2, \"path\": \"Film (1999).mkv\", \"type\": \"movie\"}\n",
        );

        $this->assertTrue($result->succeeded(), $result->stderr);
        $lines = array_map(static fn (string $line): array => json_decode($line, true), explode("\n", trim($result->stdout)));
        $this->assertSame([false, false, true], array_column($lines, 'ok'));
        $this->assertSame('Film', $lines[2]['result']['title']);
    }

    private function parser(FakeProcessRunner $runner): GuessItFilenameParser
    {
        return new GuessItFilenameParser($runner, new GuessItResultMapper(), '/venv/python', '/app/guessit_batch.py');
    }
}
