<?php

declare(strict_types=1);

namespace Modules\Sources\Controllers\Web;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Database;
use InvalidArgumentException;
use Modules\Admin\Controllers\AdminController;
use Modules\Sources\Downloads\DownloadRepository;
use Modules\Sources\Jobs\ScanSourceJob;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Repositories\SourceCatalog;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Repositories\SourceStateRepository;
use Modules\Sources\Tracking\TrackingRepository;
use RuntimeException;

/**
 * Where an administrator adds sources, sees how they are doing and decides about rules and
 * downloads (T9.11). Every change asks for the password and is written to the audit log.
 * Only routed while the module is switched on.
 */
class SourcesController extends AdminController
{
    private const HOME = '/admin/sources';

    public function index(): string
    {
        return $this->screen('index', [
            'sources' => (new SourceCatalog(Database::connect()))->all(),
            'typed'   => session('old_source'),
        ]);
    }

    public function create(): RedirectResponse
    {
        $typed = ['base_url' => $this->field('base_url')];


        try {
            $db = Database::connect();
            $id = (new SourceCatalog($db))->createFromAddress($typed['base_url'], (new AiProviderRepository($db, service('sourceKeyVault')))->all(), $this->actorId());
        } catch (InvalidArgumentException $e) {
            return $this->failed(self::HOME, lang($e->getMessage()))->with('old_source', $typed);
        }

        $this->audit('sources.created', ['source' => $id]);

        // Learn what the site has right away, so that its shows can be picked.
        service('jobQueue')->push(ScanSourceJob::TYPE, ['source_id' => $id], ScanSourceJob::QUEUE, 0, 1, 0, ScanSourceJob::TYPE . ':' . $id);

        return $this->done(self::HOME . '/' . $id, lang('Sources.web.created'));
    }

    public function show(string $id): string
    {
        $source = $this->source($id);
        $sets   = new RuleSetRepository(Database::connect());
        $config = is_array($source['method_config']) ? $source['method_config'] : [];
        $types  = array_keys((array) ($config['rule_pages'] ?? []));
        $pages  = [];

        foreach ((array) ($config['rule_pages'] ?? []) as $type => $urls) {
            foreach ((array) $urls as $url) {
                $pages[] = $type . ' ' . $url;
            }
        }

        $versions = [];

        foreach ($types as $type) {
            $versions[$type] = $sets->versions((int) $source['id'], (string) $type);
        }

        $db        = Database::connect();
        $following = [];

        foreach ((new TrackingRepository($db))->follows(service('activeProfile')->current($this->account())->id) as $f) {
            $following[mb_strtolower((string) $f['name'])] = (int) $f['series_id'];
        }

        return $this->screen('show', [
            'shows'     => (new SourceCatalog($db))->shows((int) $source['id']),
            'showTitles' => is_array($config['show_titles'] ?? null) ? array_map('strval', $config['show_titles']) : [],
            'showPages' => array_values(array_map('strval', (array) ($config['rule_pages']['episode_list'] ?? []))),
            'following' => $following,
            'source'    => $source,
            'feeds'     => implode("\n", array_map('strval', (array) ($config['feed_urls'] ?? []))),
            'pages'     => implode("\n", $pages),
            'hosts'     => implode("\n", array_map('strval', (array) $source['allowed_hosts'])),
            'runs'      => (new SourceStateRepository($db))->runs((int) $source['id'], 10),
            'versions'  => $versions,
            'providers' => (new AiProviderRepository($db, service('sourceKeyVault')))->all(),
            'terms'     => (new SourceRepository($db))->downloadTerms((int) $source['id']),
            'tasks'     => (new DownloadRepository($db))->forSource((int) $source['id']),
            'items'     => (new ItemRepository($db))->latest((int) $source['id'], 10),
            'bases'     => SourceRepository::BASES,
            'downloads' => config(\Modules\Sources\Config\Sources::class)->downloadsEnabled,
        ]);
    }

    public function update(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];


        $provider = $this->field('ai_provider_id');

        try {
            $catalog = new SourceCatalog(Database::connect());
            $catalog->configure(
                (int) $source['id'],
                $this->field('name'),
                $this->field('enabled') === '1',
                (int) $this->field('interval'),
                SourceCatalog::lines($this->field('hosts')),
                SourceCatalog::lines($this->field('feeds')),
                SourceCatalog::pagesFrom($this->field('pages')),
                $this->field('ai_allowed') === '1',
                ctype_digit($provider) ? (int) $provider : null,
                $this->field('auto_activate') === '1',
            );
        } catch (InvalidArgumentException $e) {
            return $this->failed($back, lang($e->getMessage()));
        }

        $this->audit('sources.updated', ['source' => (int) $source['id'], 'enabled' => $this->field('enabled') === '1' ? 1 : 0, 'ai' => $this->field('ai_allowed') === '1' ? 1 : 0]);

        return $this->done($back, lang('Sources.web.saved'));
    }

    /** An administrator looked at a blocked or stuck source and wants it scanned again. */
    public function resume(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];


        (new SourceStateRepository(Database::connect()))->resume((int) $source['id']);
        $this->audit('sources.resumed', ['source' => (int) $source['id']]);

        return $this->done($back, lang('Sources.web.resumed'));
    }

    /** The page of a show, with a link to each episode, is what the source reads from now on. */
    public function addShow(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];


        try {
            (new SourceCatalog(Database::connect()))->addShowPage((int) $source['id'], $this->field('url'));
        } catch (InvalidArgumentException $e) {
            return $this->failed($back, lang($e->getMessage()));
        }

        $this->audit('sources.show_added', ['source' => (int) $source['id']]);
        service('jobQueue')->push(ScanSourceJob::TYPE, ['source_id' => (int) $source['id']], ScanSourceJob::QUEUE, 0, 1, 0, ScanSourceJob::TYPE . ':' . $source['id']);

        return $this->done($back, lang('Sources.web.showAdded'));
    }

    public function updateShow(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];

        try {
            (new SourceCatalog(Database::connect()))->replaceShowPage((int) $source['id'], $this->field('old'), $this->field('url'));
        } catch (InvalidArgumentException $e) {
            return $this->failed($back, lang($e->getMessage()));
        }

        $this->audit('sources.show_updated', ['source' => (int) $source['id']]);
        service('jobQueue')->push(ScanSourceJob::TYPE, ['source_id' => (int) $source['id']], ScanSourceJob::QUEUE, 0, 1, 0, ScanSourceJob::TYPE . ':' . $source['id']);

        return $this->done($back, lang('Sources.web.showSaved'));
    }

    public function setAi(string $id): RedirectResponse
    {
        $source   = $this->source($id);
        $provider = $this->field('ai_provider_id');

        (new SourceCatalog(Database::connect()))->setAi((int) $source['id'], ctype_digit($provider) ? (int) $provider : null);
        $this->audit('sources.ai_set', ['source' => (int) $source['id']]);

        return $this->done(self::HOME . '/' . $source['id'], lang('Sources.web.saved'));
    }

    public function removeShow(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];


        (new SourceCatalog(Database::connect()))->removeShowPage((int) $source['id'], $this->field('url'));
        $this->audit('sources.show_removed', ['source' => (int) $source['id']]);

        return $this->done($back, lang('Sources.web.showRemoved'));
    }

    /** Removes the source with everything read from it (items, rules, scans, download tasks). */
    public function delete(string $id): RedirectResponse
    {
        $source = $this->source($id);

        if ($this->field('confirm') !== '1') {
            return $this->failed(self::HOME . '/' . $source['id'], lang('Sources.error.confirmDelete'));
        }

        (new SourceCatalog(Database::connect()))->delete((int) $source['id']);
        $this->audit('sources.deleted', ['source' => (int) $source['id']]);

        return $this->done(self::HOME, lang('Sources.web.deleted'));
    }

    public function scan(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];

        service('jobQueue')->push(ScanSourceJob::TYPE, ['source_id' => (int) $source['id']], ScanSourceJob::QUEUE, 0, 1, 0, ScanSourceJob::TYPE . ':' . $source['id']);

        return $this->done($back, lang('Sources.web.scanQueued'));
    }

    public function activate(string $id, string $ruleSet): RedirectResponse
    {
        return $this->ruleDecision($id, $ruleSet, 'activate');
    }

    public function reject(string $id, string $ruleSet): RedirectResponse
    {
        return $this->ruleDecision($id, $ruleSet, 'reject');
    }

    public function rollback(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];


        $type = $this->field('page_type');
        $to   = (new RuleSetRepository(Database::connect()))->rollback((int) $source['id'], $type, $this->actorId());

        if ($to === null) {
            return $this->failed($back, lang('Sources.error.noEarlier'));
        }

        $this->audit('sources.rules_rolled_back', ['source' => (int) $source['id'], 'rule_set' => $to]);

        return $this->done($back, lang('Sources.web.rolledBack'));
    }

    public function authorize(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($back, $refusal);
        }

        try {
            (new SourceRepository(Database::connect()))->authorizeDownload((int) $source['id'], $this->actorId(), $this->field('basis'), SourceCatalog::lines($this->field('download_hosts')));
        } catch (InvalidArgumentException) {
            return $this->failed($back, lang('Sources.error.authorization'));
        }

        $this->audit('sources.download_authorized', ['source' => (int) $source['id'], 'basis' => $this->field('basis')]);

        return $this->done($back, lang('Sources.web.authorized'));
    }

    public function revoke(string $id): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($back, $refusal);
        }

        (new SourceRepository(Database::connect()))->revokeDownload((int) $source['id']);
        $this->audit('sources.download_revoked', ['source' => (int) $source['id']]);

        return $this->done($back, lang('Sources.web.revoked'));
    }

    public function approveTask(string $id, string $task): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];
        $tasks  = new DownloadRepository(Database::connect());
        $found  = ctype_digit($task) && strlen($task) <= 18 ? $tasks->find((int) $task) : null;

        if ($found === null || (int) $found['source_id'] !== (int) $source['id']) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($back, $refusal);
        }

        $tasks->approve((int) $found['id'], $this->actorId());
        $this->audit('sources.download_approved', ['source' => (int) $source['id'], 'task' => (int) $found['id']]);

        return $this->done($back, lang('Sources.web.taskApproved'));
    }

    private function ruleDecision(string $id, string $ruleSet, string $action): RedirectResponse
    {
        $source = $this->source($id);
        $back   = self::HOME . '/' . $source['id'];
        $sets   = new RuleSetRepository(Database::connect());
        $found  = ctype_digit($ruleSet) && strlen($ruleSet) <= 18 ? $sets->find((int) $ruleSet) : null;

        if ($found === null || (int) $found['source_id'] !== (int) $source['id']) {
            throw PageNotFoundException::forPageNotFound();
        }


        try {
            if ($action === 'activate') {
                $sets->activate((int) $found['id'], $this->actorId());
                (new SourceStateRepository(Database::connect()))->resume((int) $source['id']);
            } else {
                $sets->reject((int) $found['id']);
            }
        } catch (RuntimeException) {
            return $this->failed($back, lang('Sources.error.notActivatable'));
        }

        $this->audit('sources.rules_' . ($action === 'activate' ? 'activated' : 'rejected'), ['source' => (int) $source['id'], 'rule_set' => (int) $found['id']]);

        return $this->done($back, lang($action === 'activate' ? 'Sources.web.activated' : 'Sources.web.rejected'));
    }

    /**
     * @return array<string, mixed>
     */
    private function source(string $id): array
    {
        $source = ctype_digit($id) && strlen($id) <= 18 ? (new SourceStateRepository(Database::connect()))->find((int) $id) : null;

        if ($source === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $source;
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function audit(string $event, array $context): void
    {
        service('auditLog')->record($event, $this->actorId(), address: $this->address(), context: $context);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function screen(string $view, array $data): string
    {
        return view('Modules\Sources\Views\sources\\' . $view, $data + [
            'title'         => lang('Sources.web.title'),
            'section'       => 'sources',
            'tab'           => 'sources',
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
        ]);
    }
}
