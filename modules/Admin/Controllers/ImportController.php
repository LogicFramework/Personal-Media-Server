<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use App\Support\Demo;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;

/**
 * *Import* (ADM-10): watch history from Jellyfin, Emby or Plex. Connecting and importing ask for
 * the password again. Every step that reaches the other server is done by the worker; while one
 * runs, the run's page reloads itself. The key typed here is never put back into a page.
 */
class ImportController extends AdminController
{
    private const ADDRESS = '/admin/import';

    /** Seconds between reloads of a run's page while the worker is busy with it. */
    private const RELOAD = 3;

    public function index(): string
    {
        $this->expire();

        return $this->page('import', 'import', lang('Admin.import.title'), [
            'runs'   => Services::watchImports()->recent(),
            'old'    => is_array(session('old_import')) ? session('old_import') : [],
            'worker' => Services::healthReports()->isWorkerConnected(),
        ]);
    }

    public function start(): RedirectResponse
    {
        $source = $this->field('source');
        $url    = mb_substr($this->field('url'), 0, 600);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal)->with('old_import', ['source' => $source, 'url' => $url]);
        }

        $started = Services::watchImports()->start($this->actorId(), $source, $url, mb_substr($this->field('key'), 0, 300), $this->address());

        if ($started['errors'] !== []) {
            // The key is not put back into the form.
            return $this->failed(self::ADDRESS, implode(' ', $started['errors']))->with('old_import', ['source' => $source, 'url' => $url]);
        }

        return $this->done(self::ADDRESS . '/' . $started['id'], lang('Admin.import.connecting'));
    }

    public function show(int $id): string
    {
        $imports = Services::watchImports();
        $this->expire();
        $run = $imports->find($id) ?? throw PageNotFoundException::forPageNotFound();

        if (in_array($run['status'], ['connecting', 'previewing', 'importing'], true)) {
            $this->response->setHeader('Refresh', (string) self::RELOAD);
        }

        return $this->page('import_run', 'import', lang('Admin.import.title'), [
            'run'      => $run,
            'accounts' => service('accounts')->all(),
            'worker'   => Services::healthReports()->isWorkerConnected(),
        ]);
    }

    public function preview(int $id): RedirectResponse
    {
        $mapping = $this->request->getPost('map');
        $mapping = is_array($mapping) ? array_filter($mapping, static fn (mixed $v): bool => is_string($v) && preg_match('/^\d{1,18}$/D', $v) === 1) : [];
        $errors  = Services::watchImports()->preview($id, array_map(intval(...), $mapping), array_column(service('accounts')->all(), 'id'));

        return $errors === []
            ? $this->done(self::ADDRESS . '/' . $id, lang('Admin.import.previewing'))
            : $this->failed(self::ADDRESS . '/' . $id, implode(' ', $errors));
    }

    public function run(int $id): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS . '/' . $id, $refusal);
        }

        return Services::watchImports()->import($this->actorId(), $id, $this->address())
            ? $this->done(self::ADDRESS . '/' . $id, lang('Admin.import.importing'))
            : $this->failed(self::ADDRESS . '/' . $id, lang('Admin.import.errState'));
    }

    public function cancel(int $id): RedirectResponse
    {
        return Services::watchImports()->cancel($this->actorId(), $id, $this->address())
            ? $this->done(self::ADDRESS, lang('Admin.import.cancelled'))
            : $this->failed(self::ADDRESS . '/' . $id, lang('Admin.import.errState'));
    }

    /** The titles that were not found, one per line, as a text file. */
    public function unmatched(int $id): ResponseInterface
    {
        $run    = Services::watchImports()->find($id) ?? throw PageNotFoundException::forPageNotFound();
        $report = $run['result'] ?? $run['preview'] ?? throw PageNotFoundException::forPageNotFound();
        $lines  = array_map(static fn (mixed $t): string => str_replace(["\r", "\n"], ' ', (string) $t), is_array($report['unmatched'] ?? null) ? $report['unmatched'] : []);

        return $this->response
            ->setHeader('Content-Type', 'text/plain; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="import-' . $id . '-not-found.txt"')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody(implode("\n", $lines) . "\n");
    }

    /** Forgets the keys of runs whose time is up; the public demo changes nothing when a page is viewed. */
    private function expire(): void
    {
        if (! Demo::on()) {
            Services::watchImports()->expire();
        }
    }
}
