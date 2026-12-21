<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Metadata\Services\Artwork\CandidatePosters;

/**
 * The page of an actor, director or writer.
 */
class PersonController extends BrowseController
{
    public function show(string $id): string
    {
        $page = service('personPages')->of($this->actor(), $this->profile()->id, $this->id($id), service('language')->getLocale());

        if ($page === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Browse\Views\person', $page + [
            'title' => $page['person']['name'],
            'nav'   => 'search',
        ]);
    }

    /** A cover of a movie or show of the person's filmography, from this server's own cache. */
    public function poster(string $id, string $file): ResponseInterface
    {
        $actor  = $this->actor();
        $locale = service('language')->getLocale();

        // The cover may have to be fetched first; the other requests of this session need not wait for that.
        session_write_close();

        $body = service('personPages')->poster($actor, $this->id($id), $file, $locale);

        if ($body === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', CandidatePosters::contentType($file))
            ->setBody($body);
    }
}
