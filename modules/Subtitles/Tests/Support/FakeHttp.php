<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests\Support;

use Modules\Subtitles\Http\HttpClient;
use Modules\Subtitles\Http\HttpException;
use Modules\Subtitles\Http\HttpResponse;

/** Answers in turn and remembers what was asked. */
final class FakeHttp implements HttpClient
{
    /** @var list<string> */
    public array $urls = [];

    /** @var list<array<string, string>> */
    public array $headers = [];

    /** @var list<HttpResponse|HttpException> */
    private array $answers;

    public function __construct(HttpResponse|HttpException ...$answers)
    {
        $this->answers = $answers;
    }

    public function get(string $url, array $headers, int $maxBytes): HttpResponse
    {
        $this->urls[]    = $url;
        $this->headers[] = $headers;
        $answer          = array_shift($this->answers) ?? throw new \LogicException('No answer left.');

        if ($answer instanceof HttpException) {
            throw $answer;
        }

        return $answer;
    }
}
