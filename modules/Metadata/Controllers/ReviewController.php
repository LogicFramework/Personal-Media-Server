<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Catalog\Services\CorrectionException;
use Modules\Catalog\Services\Title;
use App\Controllers\ReadsInput;
use Modules\Library\Services\Actor;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Services\Artwork\CandidatePosters;

/**
 * Where an administrator decides which record a movie or show is (REC-05,
 * REC-06). The routes require an administrator.
 */
class ReviewController extends BaseController
{
    use ReadsInput;

    private const PAGE_SIZE = 50;

    private const MAX_QUERY = 200;

    public function index(): string
    {
        $queue = service('reviewQueue');
        $count = $queue->count();
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page  = max(1, min((int) $this->query('page'), $pages));
        $text  = mb_substr(trim($this->query('q')), 0, self::MAX_QUERY);
        $found = null;

        if ($text !== '') {
            $found = service('titleReview')->find($this->actor(), $text);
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

    /** A cover of a suggested record, from this server's own cache (never straight from TMDB). */
    public function poster(string $file): ResponseInterface
    {
        $body = service('candidatePosters')->bytes($file);

        if ($body === null) {
            return $this->response->setStatusCode(404);
        }

        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', CandidatePosters::contentType($file))
            ->setBody($body);
    }

    public function title(string $id): string
    {
        $item   = $this->find($id);
        $review = service('titleReview');

        $query   = mb_substr(trim($this->query('q')), 0, self::MAX_QUERY);
        $year    = $this->query('year');
        $results = $problem = null;

        if ($query !== '' && $review->canRefresh()) {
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
            'files'     => $review->filesOf($item),
            'match'     => service('metadataRepository')->matches([$item->id])[$item->id] ?? null,
            'query'     => $query === '' ? $item->name : $query,
            'year'      => $query === '' ? (string) $item->year : $year,
            'results'   => $results,
            'problem'   => $problem,
            'hasToken'  => $review->canRefresh(),
            'ratedByHand' => $review->ratingLocked($item),
            'taken'     => ctype_digit($taken) ? $this->lookup($taken) : null,
        ]);
    }

    public function choose(string $id): RedirectResponse
    {
        $record = trim($this->field('tmdb_id'));

        return $this->apply($id, function (Title $title, int $by, string $address) use ($record): void {
            service('titleReview')->choose($by, $title->id, ctype_digit($record) && strlen($record) <= 10 ? (int) $record : 0, $address);
        });
    }

    public function merge(string $id): RedirectResponse
    {
        $into = $this->field('into');
        $into = ctype_digit($into) && strlen($into) <= 18 ? (int) $into : 0;

        return $this->apply($id, function (Title $title, int $by, string $address) use ($into): void {
            service('titleReview')->merge($by, $title->id, $into, $address);
        }, '/admin/titles/' . $into . '/match');
    }

    public function withoutRecord(string $id): RedirectResponse
    {
        return $this->apply($id, static function (Title $title, int $by, string $address): void {
            service('titleReview')->withoutRecord($by, $title->id, $address);
        });
    }

    public function automatic(string $id): RedirectResponse
    {
        return $this->apply($id, static function (Title $title, int $by, string $address): void {
            service('titleReview')->automatic($by, $title->id, $address);
        });
    }

    public function edit(string $id): RedirectResponse
    {
        $name     = $this->field('name');
        $overview = $this->field('overview');

        return $this->apply($id, function (Title $title, int $by, string $address) use ($name, $overview): void {
            service('titleReview')->edit($by, $title->id, $name, $overview, $address);
        });
    }

    /** Sets the content rating by hand (PRO-05), or gives it back to TMDB. */
    public function rating(string $id): RedirectResponse
    {
        if ($this->field('automatic') === '1') {
            return $this->apply($id, static function (Title $title, int $by, string $address): void {
                service('titleReview')->automaticRating($by, $title, $address);
            });
        }

        $label = $this->field('content_rating');
        $typed = trim($this->field('rating_age'));
        // Anything but a whole number from 0 to 18 is refused by the service.
        $age = $typed === '' ? null : (preg_match('/\A\d{1,2}\z/', $typed) === 1 ? (int) $typed : -1);

        return $this->apply($id, static function (Title $title, int $by, string $address) use ($label, $age): void {
            service('titleReview')->rate($by, $title->id, $label, $age, $address);
        });
    }

    /**
     * @param callable(Title, int, string): void $work given the title, who decides and from where
     */
    private function apply(string $id, callable $work, ?string $next = null): RedirectResponse
    {
        $title   = $this->find($id);
        $address = '/admin/titles/' . $title->id . '/match';

        try {
            $work($title, (int) auth()->id(), $this->request->getIPAddress());
        } catch (CorrectionException $e) {
            if ($e->errorCode === 'taken') {
                $address .= '?taken=' . $e->titleId;
            }

            return redirect()->to($address)->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to($next ?? $address)->with('message', lang('Catalog.correction.saved'));
    }

    /** A movie or show; anything else is not found here. */
    private function find(string $id): Title
    {
        return $this->lookup($id) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function lookup(string $id): ?Title
    {
        return strlen($id) <= 18 ? service('titleReview')->title($this->actor(), (int) $id) : null;
    }

    private function actor(): Actor
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();

        return Actor::of($account);
    }

    private function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }
}
