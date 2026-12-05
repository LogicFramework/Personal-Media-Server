<?php

declare(strict_types=1);

namespace Modules\Library\Tests\Support;

use Modules\Library\Recognition\FilenameParser;
use Modules\Library\Recognition\ParsedKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Recognition\ParserException;

final class FakeParser implements FilenameParser
{
    /** @var list<string> Relative paths, in the order asked. */
    public array $parsed = [];

    public bool $failing = false;

    public function parseBatch(array $requests): array
    {
        if ($this->failing) {
            throw new ParserException('GuessIt batch failed: test');
        }

        $results = [];

        foreach ($requests as $key => $request) {
            $this->parsed[]  = $request->relativePath;
            $results[$key]   = new ParsedName(ParsedKind::Movie, raw: ['title' => $request->relativePath]);
        }

        return $results;
    }
}
