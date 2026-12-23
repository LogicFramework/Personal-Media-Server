<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use App\Support\DemoRules;
use Config\Pms;
use Config\Services;
use Modules\Access\Tests\Support\DemoTestCase;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Tests\Support\TemporaryDirectory;

/**
 * The public demo refuses whatever would change something, on every route, and
 * says why; with the demo off nothing is different.
 *
 * @internal
 */
final class DemoGuardTest extends DemoTestCase
{
    /** The only unsafe routes a demo visitor may use, with "1" for every placeholder. */
    private const ALLOWED_ROUTES = [
        'DELETE api/v1/playback/1',
        'POST api/v1/playback',
        'POST api/v1/playback/1/seek',
        'POST login/password',
        'POST logout',
        'POST stream/1/progress',
    ];

    private ?TemporaryDirectory $media = null;

    protected function tearDown(): void
    {
        $this->media?->remove();

        parent::tearDown();
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['libraries', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing', 'jobQueue', 'auditLog'] as $name) {
            Services::resetSingle($name);
        }
    }

    public function testEveryUnsafeRouteOutsideTheAllowListIsRefused(): void
    {
        $routes  = Services::routes(false)->loadRoutes();
        $allowed = [];
        $total   = 0;

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach (array_keys($routes->getRoutes($verb)) as $pattern) {
                $path = preg_replace('#\([^)]*\)#', '1', ltrim((string) $pattern, '/'));
                $total++;

                if (! DemoRules::refuses($verb, $path)) {
                    $allowed[] = "{$verb} {$path}";
                }
            }
        }

        sort($allowed);

        $this->assertGreaterThan(50, $total);
        $this->assertSame(self::ALLOWED_ROUTES, $allowed);
    }

    public function testAPostRedirectsBackWithTheMessage(): void
    {
        $this->withALibrary();
        $this->demo();

        $response = $this->submit('libraries/scan-all');

        $this->assertTrue($response->isRedirect());
        $this->assertSame(lang('App.demo.refused'), $_SESSION['error'] ?? null);
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
    }

    public function testAnApiWriteIsAProblem(): void
    {
        $this->actingAs($this->demoAdmin());
        $this->demo();

        $response = $this->api('PATCH', 'api/v1/me', ['name' => 'Someone else']);

        $this->assertProblem($response, 403, 'demo_mode');
        $this->assertSame(lang('App.demo.refused'), $this->json($response)['detail']);
    }

    public function testAnonymousAndTokenRoutesAreRefused(): void
    {
        $this->demo();

        foreach (['api/v1/devices', 'api/v1/auth/password', 'api/v1/integrations/scan'] as $path) {
            $this->assertProblem($this->anonymous('POST', $path, []), 403, 'demo_mode');
        }

        $token = $this->issue($this->demoAdmin())->token;

        $this->assertProblem($this->bearer($token, 'PATCH', 'api/v1/me', ['name' => 'Someone else']), 403, 'demo_mode');
    }

    public function testAStreamRefusalCarriesCorsAndAClientThatAsksForJsonGetsAProblem(): void
    {
        $this->demo();
        // No real stream route changes anything but progress, which is allowed.
        $this->withRoutes([['PUT', 'stream/(:segment)/progress', static fn (): string => 'reached']]);

        $stream = $this->send('PUT', 'stream/anything/progress');

        $this->assertProblem($stream, 403, 'demo_mode');
        $this->assertSame('*', $stream->response()->getHeaderLine('Access-Control-Allow-Origin'));

        $this->headers = ['Accept' => 'application/json'];
        $this->assertProblem($this->send('POST', 'libraries/scan-all'), 403, 'demo_mode');
    }

    public function testMethodSpoofingDoesNotPass(): void
    {
        $this->actingAs($this->demoAdmin());
        $this->demo();

        // POST logout is allowed, so only the spoofed method can have refused it.
        $this->submit('logout', ['_method' => 'DELETE']);

        $this->assertSame(lang('App.demo.refused'), $_SESSION['error'] ?? null);
        $this->assertNotNull($this->session['user']['id'] ?? null);
    }

    public function testAHiddenPageShowsTheNotice(): void
    {
        $this->actingAs($this->demoAdmin());
        $this->demo();

        $response = $this->visit('admin/server');
        $body     = (string) $response->response()->getBody();

        $response->assertStatus(403);
        $this->assertStringContainsString(esc(lang('App.demo.hidden')), $body);
        $this->assertDoesNotMatchRegularExpression('/\d\s?(?:bytes|[KMGT]i?B)\b/', $body);
    }

    public function testWithDemoOffNothingChanges(): void
    {
        $library = $this->withALibrary();
        $this->demo(false);

        $this->submit('libraries/scan-all');

        $this->assertNull($_SESSION['error'] ?? null);
        $this->seeInDatabase('jobs', ['dedupe_key' => ScanLibraryJob::TYPE . ':' . $library]);
    }

    /** A library of the signed-in demo account, with no job waiting yet; its id. */
    private function withALibrary(): int
    {
        $this->media = new TemporaryDirectory();
        mkdir($this->media->path . '/root/films', recursive: true);
        mkdir($this->media->path . '/cache');
        config(Pms::class)->mediaRoots = 'main:' . $this->media->path . '/root';
        config(Pms::class)->cachePath  = $this->media->path . '/cache';
        $this->freshServices();

        $this->actingAs($this->demoAdmin());
        $this->demo(false);
        $this->submit('libraries', ['name' => 'Films', 'kind' => 'movies', 'root' => 'main', 'path' => 'films']);
        $this->db->table('jobs')->emptyTable();

        return (int) service('libraries')->all()[0]->id;
    }
}
