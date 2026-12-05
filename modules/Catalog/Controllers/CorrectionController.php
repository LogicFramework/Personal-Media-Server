<?php

declare(strict_types=1);

namespace Modules\Catalog\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\CorrectionException;
use Modules\Identity\Controllers\ReadsInput;
use Modules\Library\Services\MatchState;

/**
 * Where an administrator says what a file is (REC-06). The routes require an
 * administrator.
 */
class CorrectionController extends BaseController
{
    use ReadsInput;

    private const LISTED = 200;

    public function index(): string
    {
        $files = service('fileMatching');
        $lists = [];

        foreach ([MatchState::Review, MatchState::Ignored] as $state) {
            $lists[$state->value] = ['count' => $files->countInState($state), 'files' => $files->inState($state, self::LISTED)];
        }

        return view('Modules\Catalog\Views\admin\files', ['title' => lang('Catalog.correction.files'), 'lists' => $lists]);
    }

    public function file(string $id): string
    {
        $correction = service('catalogCorrection');

        try {
            $file = $correction->file($this->number($id));
        } catch (CorrectionException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }

        return view('Modules\Catalog\Views\admin\file', [
            'title'  => lang('Catalog.correction.file'),
            'file'   => $file,
            'played' => $correction->playedBy($file->id),
        ]);
    }

    public function movie(string $id): RedirectResponse|ResponseInterface
    {
        return $this->apply($id, 'movie', fn (int $file): string => '/admin/titles/' . service('catalogCorrection')->assignMovie(
            $file,
            $this->field('name'),
            $this->optional('year'),
            $this->optional('part') ?? 1,
        ) . '/match');
    }

    public function episodes(string $id): RedirectResponse|ResponseInterface
    {
        return $this->apply($id, 'episodes', fn (int $file): string => '/admin/titles/' . service('catalogCorrection')->assignEpisodes(
            $file,
            $this->field('name'),
            $this->optional('year'),
            $this->optional('season') ?? -1,
            $this->numbers($this->field('episodes')),
        ) . '/match');
    }

    public function ignore(string $id): RedirectResponse|ResponseInterface
    {
        return $this->apply($id, 'ignore', static function (int $file): string {
            service('catalogCorrection')->ignore($file);

            return '/admin/files/' . $file;
        });
    }

    public function again(string $id): RedirectResponse|ResponseInterface
    {
        return $this->apply($id, 'recognize_again', static function (int $file): string {
            service('catalogCorrection')->recognizeAgain($file);

            return '/admin/files/' . $file;
        });
    }

    /**
     * @param callable(int): string $work returns the address to continue at
     */
    private function apply(string $id, string $action, callable $work): RedirectResponse|ResponseInterface
    {
        $file = $this->number($id);

        try {
            $next = $work($file);
        } catch (CorrectionException $e) {
            if ($e->errorCode === 'unknownFile') {
                throw PageNotFoundException::forPageNotFound($e->getMessage());
            }

            return redirect()->to('/admin/files/' . $file)->withInput()->with('error', $e->getMessage());
        }

        service('auditLog')->record(
            'catalog.corrected',
            (int) auth()->id(),
            address: $this->request->getIPAddress(),
            context: ['action' => $action, 'file_id' => $file],
        );

        return redirect()->to($next)->with('message', lang('Catalog.correction.saved'));
    }

    /** An id from the address; one too long to be an id names nothing. */
    private function number(string $id): int
    {
        return strlen($id) <= 18 ? (int) $id : 0;
    }

    /** A typed whole number: null when left empty, -1 when it is none. */
    private function optional(string $field): ?int
    {
        $value = trim($this->field($field));

        if ($value === '') {
            return null;
        }

        return ctype_digit($value) && strlen($value) <= 9 ? (int) $value : -1;
    }

    /**
     * "3", "3, 4" or "3-5".
     *
     * @return list<int> empty when the text is something else
     */
    private function numbers(string $text): array
    {
        $numbers = [];

        foreach (explode(',', $text) as $piece) {
            if (preg_match('/^\s*(\d{1,6})(?:\s*-\s*(\d{1,6}))?\s*$/D', $piece, $found) !== 1) {
                return [];
            }

            $from = (int) $found[1];
            $to   = (int) ($found[2] ?? $found[1]);

            if ($to < $from || $to - $from > 100) {
                return [];
            }

            array_push($numbers, ...range($from, $to));
        }

        return $numbers;
    }
}
