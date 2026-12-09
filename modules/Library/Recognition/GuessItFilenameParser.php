<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

use JsonException;
use Modules\Library\Process\ProcessRunner;

/**
 * Runs tools/guessit_batch.py once per batch.
 */
final class GuessItFilenameParser implements FilenameParser
{
    private const BASE_TIMEOUT_SECONDS     = 60.0;
    private const TIMEOUT_PER_NAME_SECONDS = 0.5;
    private const BASE_OUTPUT_BYTES        = 1_048_576;
    private const OUTPUT_BYTES_PER_NAME    = 16_384;

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly GuessItResultMapper $mapper,
        private readonly string $python,
        private readonly string $script,
    ) {
    }

    public function parseBatch(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $keys  = array_keys($requests);
        $list  = array_values($requests);
        $input = '';

        foreach ($list as $id => $request) {
            $input .= json_encode([
                'id'   => $id,
                'path' => $request->relativePath,
                'type' => match ($request->libraryKind) {
                    LibraryKind::Movies => 'movie',
                    LibraryKind::Shows  => 'episode',
                    LibraryKind::Mixed  => null,
                },
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        }

        // -I: neither the environment nor the working directory can inject Python modules.
        $result = $this->runner->run(
            [$this->python, '-I', $this->script],
            $input,
            self::BASE_TIMEOUT_SECONDS + count($list) * self::TIMEOUT_PER_NAME_SECONDS,
            self::BASE_OUTPUT_BYTES + count($list) * self::OUTPUT_BYTES_PER_NAME,
        );

        if (! $result->succeeded()) {
            $reason = match (true) {
                $result->timedOut       => 'it did not finish in time',
                $result->outputExceeded => 'it returned too much output',
                default                 => sprintf('exit code %d. %s', $result->exitCode, mb_substr(trim(mb_scrub($result->stderr, 'UTF-8')), -500)),
            };

            throw new ParserException('GuessIt batch failed: ' . $reason);
        }

        $lines = array_values(array_filter(explode("\n", $result->stdout), static fn (string $l): bool => trim($l) !== ''));

        if (count($lines) !== count($list)) {
            throw new ParserException(sprintf('GuessIt returned %d results for %d names.', count($lines), count($list)));
        }

        $parsed = [];

        foreach ($lines as $id => $line) {
            $parsed[$keys[$id]] = $this->read($line, $id, $list[$id]);
        }

        return $parsed;
    }

    private function read(string $line, int $id, ParseRequest $request): ParsedName
    {
        try {
            $response = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ParserException('GuessIt returned a line that is not valid JSON.', previous: $e);
        }

        if (! is_array($response) || ($response['id'] ?? null) !== $id) {
            throw new ParserException('GuessIt results are out of order.');
        }

        if (($response['ok'] ?? false) !== true || ! is_array($response['result'] ?? null)) {
            return new ParsedName(
                ParsedKind::Unrecognized,
                issues: [ParseIssue::ParserError],
                raw: ['error' => (string) ($response['error'] ?? '')],
            );
        }

        return $this->mapper->map($response['result'], $request);
    }
}
