<?php

declare(strict_types=1);

namespace App\Session;

use App\Support\Demo;
use CodeIgniter\Session\Handlers\DatabaseHandler;
use Config\Auth;
use Config\Session;

/**
 * Sessions in the `ci_sessions` table of the SQLite file (ADR-18). CodeIgniter's own database handler
 * knows only MySQL and PostgreSQL. Differences:
 *
 * - the session data is stored as base64, so that bytes PHP puts in it (NUL, for example) survive a text column;
 * - old rows are removed with the `seconds_ago()` function of the SQLite driver;
 * - there is no database lock to hold, so a lock file serializes the requests of one session on this
 *   machine, as PHP's file handler does (SQLite never has a second machine);
 * - a session nobody signed in to is kept for a day, not for the six months of a sign-in: every
 *   request without a cookie makes one, so they must not pile up in the database file;
 * - in the public demo a signed-in session is kept for a day, because anonymous traffic signs in there
 *   by itself, and any other for an hour.
 */
final class SqliteHandler extends DatabaseHandler
{
    /** Sessions share this many lock files, chosen by the session id. */
    private const LOCK_FILES = 64;

    /** How long a session without a signed-in account is kept after its last request. */
    private const ANONYMOUS_LIFETIME = 86_400;

    /** The same in the public demo, where anyone can make them without end. */
    private const DEMO_ANONYMOUS_LIFETIME = 3_600;

    /** @var resource|null */
    private $lockHandle;

    /**
     * @param mixed $data
     */
    protected function decodeData($data): string
    {
        $decoded = base64_decode((string) $data, true);

        return $decoded === false ? '' : $decoded;
    }

    protected function prepareData(string $data): string
    {
        return base64_encode($data);
    }

    /**
     * gc() knows one lifetime, so the row of an anonymous session is dated back to have only its
     * own left of it.
     */
    public function write($id, $data): bool
    {
        if (! parent::write($id, $data)) {
            return false;
        }

        $field    = preg_quote(config(Auth::class)->sessionConfig['field'], '/');
        $signedIn = preg_match('/(?:\A|[;}])' . $field . '\|/', $data) === 1;
        $lifetime = Demo::on() && ! $signedIn ? self::DEMO_ANONYMOUS_LIFETIME : self::ANONYMOUS_LIFETIME;
        $back     = config(Session::class)->expiration - $lifetime;

        if ($back <= 0 || ($signedIn && ! Demo::on())) {
            return true;
        }

        return $this->db->table($this->table)
            ->where('id', $this->idPrefix . $id)
            ->set('timestamp', "seconds_ago({$back})", false)
            ->update() ? true : $this->fail();
    }

    public function gc($max_lifetime): false|int
    {
        $seconds = max(0, (int) $max_lifetime);

        return $this->db->table($this->table)->where('timestamp <', "seconds_ago({$seconds})", false)->delete() ? 1 : $this->fail();
    }

    protected function lockSession(string $sessionID): bool
    {
        $file   = sprintf('%slock-%02d', WRITEPATH . 'session/', hexdec(substr(hash('sha256', $sessionID), 0, 4)) % self::LOCK_FILES);
        $handle = @fopen($file, 'cb');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            return $this->fail();
        }

        $this->lockHandle = $handle;
        $this->lock       = $file;

        return true;
    }

    protected function releaseLock(): bool
    {
        if ($this->lockHandle !== null) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }

        $this->lock = false;

        return true;
    }
}
