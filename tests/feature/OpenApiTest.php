<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Identity\Tests\Support\ListsApiRoutes;

/**
 * docs/openapi.yaml describes the API apps are built against. It is written as
 * JSON, which is also YAML, so no YAML parser is needed.
 *
 * @internal
 */
final class OpenApiTest extends CIUnitTestCase
{
    use ListsApiRoutes;

    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** Called without a session or token. */
    private const ANONYMOUS = [
        'GET /api/v1/server',
        'POST /api/v1/auth/login',
        'POST /api/v1/devices',
        'POST /api/v1/devices/pair',
        'POST /api/v1/devices/pair/token',
    ];

    public function testItIsOpenApi31(): void
    {
        $document = $this->document();

        $this->assertStringStartsWith('3.1', $document['openapi']);
        $this->assertNotEmpty($document['info']['title']);
        $this->assertNotEmpty($document['info']['version']);
    }

    public function testEveryApiRouteIsDescribedAndNothingElse(): void
    {
        // A preflight is not an operation of the API.
        $registered = array_values(array_filter(
            $this->apiRoutes(),
            static fn (string $route): bool => ! str_starts_with($route, 'OPTIONS '),
        ));
        $described = [];

        foreach (array_keys($this->operations()) as $operation) {
            [$method, $path] = explode(' ', $operation);

            if (str_starts_with($path, '/api/')) {
                $described[] = $method . ' ' . ltrim($path, '/');
            }
        }

        sort($described);

        $this->assertSame($registered, $described);
    }

    public function testOperationsAreComplete(): void
    {
        $ids       = [];
        $anonymous = [];

        foreach ($this->operations() as $name => $operation) {
            foreach (['operationId', 'summary', 'responses'] as $key) {
                $this->assertNotEmpty($operation[$key] ?? null, $name . ' has no ' . $key);
            }

            $ids[] = $operation['operationId'];

            if (($operation['security'] ?? null) === []) {
                $anonymous[] = $name;
            }
        }

        sort($anonymous);

        $this->assertSame(array_values(array_unique($ids)), $ids, 'An operationId is used twice.');
        $this->assertSame(self::ANONYMOUS, $anonymous);
    }

    public function testEveryReferenceResolves(): void
    {
        $document   = $this->document();
        $references = [];

        array_walk_recursive($document, static function (mixed $value, int|string $key) use (&$references): void {
            if ($key === '$ref') {
                $references[] = $value;
            }
        });

        $this->assertNotEmpty($references);

        foreach (array_unique($references) as $reference) {
            $this->assertStringStartsWith('#/', $reference);
            $node = $document;

            foreach (explode('/', substr($reference, 2)) as $step) {
                $step = str_replace(['~1', '~0'], ['/', '~'], $step);

                $this->assertIsArray($node, $reference);
                $this->assertArrayHasKey($step, $node, $reference);
                $node = $node[$step];
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $file = ROOTPATH . 'docs/openapi.yaml';
        $this->assertFileExists($file);

        $document = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($document, json_last_error_msg());

        return $document;
    }

    /**
     * @return array<string, array<string, mixed>> by "METHOD /path"
     */
    private function operations(): array
    {
        $operations = [];

        foreach ($this->document()['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (in_array($method, self::METHODS, true)) {
                    $operations[strtoupper($method) . ' ' . $path] = $operation;
                }
            }
        }

        return $operations;
    }
}
