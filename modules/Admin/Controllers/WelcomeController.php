<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\Status;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;
use Modules\Metadata\Config\Metadata;

/**
 * The assistant after the first administrator: a library, TMDB, other devices, the
 * result. Each step uses the service of the administration page that does the same,
 * so nothing is done in a second way here.
 */
class WelcomeController extends AdminController
{
    /** Where each step leads; the administrator (/setup) is step 1. */
    private const NEXT = ['library' => 'tmdb', 'tmdb' => 'devices', 'devices' => 'ready'];

    public function index(): RedirectResponse
    {
        // The first administrator's setup leads here, and so does the start page while it is open.
        Services::setupChecklist()->open();

        return redirect()->to('/welcome/' . Services::setupChecklist()->resumeStep());
    }

    public function library(): RedirectResponse|string
    {
        try {
            $picker = service('folderAccess')->picker(null, $this->query('root'), $this->query('path'));
        } catch (LibraryException $e) {
            return $this->failed('/welcome/library', $e->getMessage());
        }

        return $this->step('library', $picker + [
            'address'   => '/welcome/library',
            'libraries' => service('libraries')->all(),
            'kinds'     => [LibraryKind::Movies, LibraryKind::Shows, LibraryKind::Mixed],
        ]);
    }

    public function createLibrary(): RedirectResponse
    {
        $kind = LibraryKind::tryFrom($this->field('kind'));

        try {
            if ($kind === null) {
                throw new LibraryException('kind');
            }

            // Scanned once a day, as the New library page proposes.
            ['scanning' => $scanning] = service('libraryAccess')->createAndScan(
                Actor::of($this->account()),
                $this->field('name'),
                $kind,
                1440,
                $this->field('root'),
                $this->field('path'),
            );
        } catch (LibraryException $e) {
            $back = '/welcome/library?' . http_build_query(['root' => $this->field('root'), 'path' => $this->field('path')]);

            return $this->failed($back, $e->getMessage())->with('old_name', mb_substr($this->field('name'), 0, 100));
        }

        return $this->done('/welcome/library', lang($scanning ? 'Library.web.createdScanning' : 'Library.web.created'));
    }

    public function tmdb(): string
    {
        return $this->step('tmdb', [
            'tokenSet'   => config(Metadata::class)->token() !== '',
            'tokenInEnv' => config(Metadata::class)->tmdbToken !== '',
        ]);
    }

    public function saveTmdb(): RedirectResponse
    {
        $token = trim(mb_substr($this->field('tmdb_token'), 0, 1001));
        $error = Services::tmdbSetup()->save($this->actorId(), $token, $this->address());

        if ($error !== null) {
            // The token is never put back into the page.
            return $this->failed('/welcome/tmdb', $error);
        }

        Services::setupChecklist()->pass('tmdb');

        return $this->done('/welcome/devices', lang('Admin.setup.tmdb.saved'));
    }

    public function devices(): string
    {
        $reach = Services::reachability();

        return $this->step('devices', [
            'mode'           => $reach->mode(),
            'serverAddress'  => $reach->address(),
            'hasCertificate' => $reach->rootCertificate() !== null,
        ]);
    }

    /** The public certificate of the server's own authority, for the devices that have to trust it. */
    public function certificate(): ResponseInterface
    {
        $pem = Services::reachability()->rootCertificate();

        if ($pem === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response
            ->setHeader('Content-Type', 'application/x-x509-ca-cert')
            ->setHeader('Content-Disposition', 'attachment; filename="pms-root-ca.crt"')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody($pem);
    }

    public function skip(string $step): RedirectResponse
    {
        if (! in_array($step, ['tmdb', 'devices'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }

        Services::setupChecklist()->pass($step);

        return redirect()->to('/welcome/' . self::NEXT[$step]);
    }

    public function ready(): string
    {
        $health = Services::healthReports();
        $report = $health->latest();

        if ($report === null && ! $health->isRequested()) {
            $health->requestBy($this->actorId(), $this->address());
        }

        return $this->step('ready', [
            'checked'   => $report !== null,
            'problems'  => array_values(array_filter(
                $report['results'] ?? [],
                static fn ($result): bool => in_array($result->status, [Status::Failed, Status::Warning], true),
            )),
            'activity'  => service('activity')->glance(),
            'libraries' => service('libraries')->all(),
        ]);
    }

    public function finish(): RedirectResponse
    {
        Services::setupChecklist()->close();

        return redirect()->to('/');
    }

    public function later(): RedirectResponse
    {
        Services::setupChecklist()->close();

        return redirect()->to('/admin/setup');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function step(string $name, array $data): string
    {
        $steps = ['library', 'tmdb', 'devices', 'ready'];
        $at    = (int) array_search($name, $steps, true);

        return $this->page('welcome/' . $name, 'setup', lang('Admin.welcome.title'), $data + [
            // The administrator was step 1.
            'number' => $at + 2,
            'back'   => $at === 0 ? null : '/welcome/' . $steps[$at - 1],
        ]);
    }

    private function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }
}
