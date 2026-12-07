<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Modules\Catalog\Services\CorrectionException;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Controllers\ReadsInput;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Jobs\FetchRequest;

/**
 * Where an administrator decides which record a movie or show is (REC-05,
 * REC-06). The routes require an administrator.
 */
class ReviewController extends BaseController
{
    use ReadsInput;

    private const PAGE_SIZE = 50;

    private const MAX_QUERY = 200;

    private const FOUND_LIMIT = 50;

    public function index(): string
    {
        $queue = service('reviewQueue');
        $count = $queue->count();
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page  = max(1, min((int) $this->query('page'), $pages));
        $text  = mb_substr(trim($this->query('q')), 0, self::MAX_QUERY);
        $found = null;

        if ($text !== '') {
            /** @var User $account The global filter guarantees a signed-in account. */
            $account = auth()->user();
            $hits    = service('catalogBrowser')->search(new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN)), $text, self::FOUND_LIMIT, 0);
            $found   = array_slice([...$hits->movies, ...$hits->shows], 0, self::FOUND_LIMIT);
        }

        return view('Modules\Metadata\Views\review', [
            'title' => lang('Catalog.correction.review'),
            'text'  => $text,
            'found' => $found,
            'foundMatches' => $found === null ? [] : service('metadataRepository')->matches(array_map(static fn (Title $t): int => $t->id, $found)),
            'items' => $queue->items(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            'count' => $count,
            'page'  => $page,
            'pages' => $pages,
        ]);
    }

    public function title(string $id): string
    {
        $item    = $this->find($id);
        $catalog = service('catalog');
        $files   = [];

        if ($item->kind === TitleKind::Movie) {
            foreach ($catalog->filesOf($item) as $entry) {
                $files[$entry->file->id] = $entry->file->name;
            }
        } else {
            foreach ($catalog->seasonsOf($item) as $episodes) {
                foreach ($episodes as ['files' => $entries]) {
                    foreach ($entries as $entry) {
                        $files[$entry->file->id] = $entry->file->name;
                    }
                }
            }
        }

        /** @var Metadata $config */
        $config  = config(Metadata::class);
        $query   = mb_substr(trim($this->query('q')), 0, self::MAX_QUERY);
        $year    = $this->query('year');
        $results = $problem = null;

        if ($query !== '' && $config->tmdbToken !== '') {
            try {
                $results = service('titleCorrections')->search($item, $query, preg_match('/^\d{4}$/D', $year) === 1 ? (int) $year : null);
            } catch (MetadataException) {
                $problem = lang('Metadata.web.unreachable');
            }
        }

        $taken = $this->query('taken');

        return view('Modules\Metadata\Views\title', [
            'title'     => $item->name,
            'item'      => $item,
            'files'     => $files,
            'match'     => service('metadataRepository')->matches([$item->id])[$item->id] ?? null,
            'query'     => $query === '' ? $item->name : $query,
            'year'      => $query === '' ? (string) $item->year : $year,
            'results'   => $results,
            'problem'   => $problem,
            'hasToken'  => $config->tmdbToken !== '',
            'taken'     => ctype_digit($taken) ? $this->lookup($taken) : null,
        ]);
    }

    public function choose(string $id): RedirectResponse
    {
        $record = trim($this->field('tmdb_id'));

        return $this->apply($id, 'record', static function (Title $title) use ($record): void {
            service('titleCorrections')->choose($title->id, ctype_digit($record) && strlen($record) <= 10 ? (int) $record : 0);
            FetchRequest::push();
        });
    }

    public function merge(string $id): RedirectResponse
    {
        $into = $this->field('into');
        $into = ctype_digit($into) && strlen($into) <= 18 ? (int) $into : 0;

        return $this->apply($id, 'merge', static function (Title $title) use ($into): void {
            service('titleCorrections')->merge($title->id, $into);
        }, '/admin/titles/' . $into . '/match');
    }

    public function withoutRecord(string $id): RedirectResponse
    {
        return $this->apply($id, 'no_record', static function (Title $title): void {
            service('titleCorrections')->withoutRecord($title->id);
        });
    }

    public function automatic(string $id): RedirectResponse
    {
        return $this->apply($id, 'automatic', static function (Title $title): void {
            service('titleCorrections')->automatic($title->id);
        });
    }

    public function edit(string $id): RedirectResponse
    {
        $name     = $this->field('name');
        $overview = $this->field('overview');

        return $this->apply($id, 'edit', static function (Title $title) use ($name, $overview): void {
            service('catalogCorrection')->edit($title->id, $name, $overview);
        });
    }

    /**
     * @param callable(Title): void $work
     */
    private function apply(string $id, string $action, callable $work, ?string $next = null): RedirectResponse
    {
        $title   = $this->find($id);
        $address = '/admin/titles/' . $title->id . '/match';

        try {
            $work($title);
        } catch (CorrectionException $e) {
            if ($e->errorCode === 'taken') {
                $address .= '?taken=' . $e->titleId;
            }

            return redirect()->to($address)->withInput()->with('error', $e->getMessage());
        }

        service('auditLog')->record(
            'catalog.corrected',
            (int) auth()->id(),
            address: $this->request->getIPAddress(),
            context: ['action' => $action, 'title_id' => $title->id],
        );

        return redirect()->to($next ?? $address)->with('message', lang('Catalog.correction.saved'));
    }

    /** A movie or show; anything else is not found here. */
    private function find(string $id): Title
    {
        return $this->lookup($id) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function lookup(string $id): ?Title
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();
        $actor   = new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
        $title   = strlen($id) <= 18 ? service('catalog')->find($actor, (int) $id) : null;

        return $title === null || $title->parentId !== null ? null : $title;
    }

    private function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }
}
