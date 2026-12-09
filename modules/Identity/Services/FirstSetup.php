<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Shield\Entities\User;
use SensitiveParameter;

/**
 * The first administrator, created from the browser (ACC-02). It is open only while
 * no account exists, and only to whoever can read the setup code: a random value in
 * a file under writable/ that `pms:setup:code` prints on the server. Nobody who
 * merely reaches the address first can take the installation over.
 */
class FirstSetup
{
    private const THROTTLE_KEY = 'setup';

    public function __construct(
        private readonly string $file,
        private readonly AccountService $accounts,
        private readonly SignInService $signIn,
        private readonly AttemptThrottle $throttle,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * True while the installation has no account at all (a removed one counts).
     *
     * @phpstan-impure
     */
    public function isOpen(): bool
    {
        return auth()->getProvider()->withDeleted()->first() === null;
    }

    /**
     * The code to type in, created on first use; null once the setup is closed.
     */
    public function code(): ?string
    {
        if (! $this->isOpen()) {
            $this->forget();

            return null;
        }

        $existing = $this->read();

        if ($existing !== null) {
            return $this->format($existing);
        }

        $code   = bin2hex(random_bytes(8));
        $handle = @fopen($this->file, 'xb');

        if ($handle === false) {
            // Another request created it a moment ago.
            return $this->format($this->read() ?? throw new \RuntimeException('The setup code cannot be written to ' . $this->file));
        }

        fwrite($handle, $code);
        fclose($handle);
        @chmod($this->file, 0600);

        return $this->format($code);
    }

    /**
     * Creates the administrator, signs it in and closes the setup.
     *
     * @throws IdentityException
     */
    public function complete(
        string $typedCode,
        string $username,
        #[SensitiveParameter]
        string $password,
        #[SensitiveParameter]
        string $passwordAgain,
        string $address,
    ): User {
        if (! $this->isOpen()) {
            throw IdentityException::setupClosed();
        }

        $this->throttle->hit(self::THROTTLE_KEY, $address);

        $expected = $this->read();
        $typed    = strtolower((string) preg_replace('/[^0-9a-zA-Z]/', '', $typedCode));

        if ($expected === null || ! hash_equals($expected, $typed)) {
            throw IdentityException::invalidSetupCode();
        }

        if ($password !== $passwordAgain) {
            throw IdentityException::invalid(['password' => lang('Identity.cli.mismatch')]);
        }

        $db = db_connect();
        $db->transException(true)->transStart();

        try {
            // Inside the transaction, so that two requests cannot both create the first account.
            if (! $this->isOpen()) {
                throw IdentityException::setupClosed();
            }

            $user = $this->accounts->create($username, $password, AccountService::ROLE_ADMIN);
            $this->audit->record('setup.completed', (int) $user->id, address: $address);
        } catch (\Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        $db->transComplete();

        $this->forget();
        $this->throttle->clear(self::THROTTLE_KEY);
        $this->signIn->signIn($username, $password, $address);

        return $user;
    }

    private function read(): ?string
    {
        if (! is_file($this->file)) {
            return null;
        }

        $code = trim((string) file_get_contents($this->file));

        return preg_match('/\A[0-9a-f]{16}\z/', $code) === 1 ? $code : null;
    }

    private function forget(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    private function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }
}
