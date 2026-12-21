<?php

declare(strict_types=1);

namespace Modules\Discovery\Controllers;

use App\Controllers\BaseController;
use App\Controllers\ReadsInput;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use InvalidArgumentException;
use Modules\Identity\Services\Profile;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\Artwork\CandidatePosters;

/**
 * Discover, Wanted and Hidden: suggestions of titles the server does not have, of the profile
 * selected in the session, and their buttons.
 */
class DiscoverController extends BaseController
{
    use ReadsInput;

    public function index(): string
    {
        $this->open();

        $kind = $this->kind();
        $page = $this->page();
        $data = service('suggestionPages')->discover($this->actor(), $this->profile()->id, $kind, $page);

        return view('Modules\Discovery\Views\discover', $data + [
            'title' => lang('Discovery.title'),
            'nav'   => 'home',
            'kind'  => $kind,
            'undo'  => session('discoveryUndo'),
            'wantedCount' => count(service('tasteMarks')->wanted($this->profile()->id)),
        ]);
    }

    public function wanted(): string
    {
        $this->open();

        return view('Modules\Discovery\Views\wanted', [
            'title' => lang('Discovery.wanted.title'),
            'nav'   => 'home',
            'items' => service('suggestionPages')->wanted($this->profile()->id),
        ]);
    }

    public function hidden(): string
    {
        $this->open();

        return view('Modules\Discovery\Views\hidden', [
            'title' => lang('Discovery.hidden.title'),
            'nav'   => 'home',
            'items' => service('suggestionPages')->hidden($this->actor(), $this->profile()->id),
        ]);
    }

    /** One of the buttons; a script asks for JSON and gets the message and the way back. */
    public function mark(): RedirectResponse|ResponseInterface
    {
        $this->open();

        $kind   = $this->field('kind');
        $id     = $this->field('tmdb_id');
        $action = $this->field('action');

        if (preg_match('/^[1-9]\d{0,9}$/D', $id) !== 1) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $done = service('suggestionPages')->mark($this->profile()->id, $kind, (int) $id, $action);
        } catch (InvalidArgumentException) {
            throw PageNotFoundException::forPageNotFound();
        }

        $message = lang('Discovery.done.' . $action, [$done['name']]);
        $undo    = $done['undo'] === null ? null : ['kind' => $kind, 'tmdbId' => (int) $id, 'action' => $done['undo'], 'message' => $message];

        if (str_contains($this->request->getHeaderLine('Accept'), 'application/json')) {
            return $this->response->setJSON(['message' => $message, 'undo' => $undo]);
        }

        // Back to one of these pages; never an address the request names elsewhere.
        $from = $this->field('from');
        $back = preg_match('#^/suggestions(?:/wanted|/hidden)?(?:\?[A-Za-z0-9=&_-]*)?$#D', $from) === 1 ? $from : '/suggestions';

        return $undo === null
            ? redirect()->to($back)->with('message', $message)
            : redirect()->to($back)->with('discoveryUndo', $undo);
    }

    /** The cover of a title the profile was shown, from this server's own cache. */
    public function cover(string $kind, string $id, string $file): ResponseInterface
    {
        $this->open();

        // The cover may have to be fetched first; the other requests of this session need not wait for that.
        session_write_close();

        $body = strlen($id) <= 10 ? service('suggestionPages')->cover($this->profile()->id, $kind, (int) $id, $file) : null;

        if ($body === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', CandidatePosters::contentType($file))
            ->setBody($body);
    }

    /** Discover is not there for an account with an age limit. */
    private function open(): void
    {
        if (! service('suggestionPages')->isOpenTo($this->actor())) {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    private function kind(): ?string
    {
        $kind = $this->request->getGet('kind');

        return in_array($kind, ['movie', 'show'], true) ? $kind : null;
    }

    private function page(): int
    {
        $page = $this->request->getGet('page');

        return is_string($page) && preg_match('/^[1-9]\d{0,4}$/D', $page) === 1 ? (int) $page : 1;
    }

    private function actor(): Actor
    {
        return Actor::of($this->account());
    }

    private function profile(): Profile
    {
        return service('activeProfile')->current($this->account());
    }

    private function account(): User
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();

        return $account;
    }
}
