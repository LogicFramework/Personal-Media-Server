<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Throttle\ThrottlerInterface;
use Modules\Identity\Services\AuditLog;
use Throwable;

/**
 * Email codes (contract §3). A code is six decimal characters with leading zeros, valid 15 minutes,
 * single use, at most five guesses, and a resend after 60 seconds replaces it. It is bound to its
 * purpose, email, invitation and transaction by a keyed hash; the plain code exists only in the
 * message. Every well-formed email gets the same answer: a message goes only to an eligible address,
 * and goes after the response so that sending it does not show which addresses are eligible.
 */
final class LoginChallenges
{
    public const CODE_LENGTH  = 6;
    public const CODE_TTL     = 900;
    public const MAX_GUESSES  = 5;
    public const RESEND_AFTER = 60;

    private const PER_ADDRESS = [30, 600];

    // Per recipient and source, so one caller cannot use up what the owner of the address may ask
    // for; and a higher total per recipient, which bounds the mail that many sources can cause.
    private const PER_RECIPIENT       = [8, 3600];
    private const PER_RECIPIENT_TOTAL = [24, 3600];
    private const PER_TX              = [6, 3600];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ThrottlerInterface $throttler,
        private readonly Members $members,
        private readonly Invitations $invitations,
        private readonly Grants $grants,
        private readonly MailSettings $mailSettings,
        private readonly AccessMail $mail,
        private readonly AuditLog $audit,
        private readonly AfterResponse $afterResponse,
    ) {
    }

    /**
     * @param array{kind?: string, name?: string, platform?: string} $client
     *
     * @return array{transaction_id: string, method: string, code_length: int, expires_in: int, resend_after: int, attempts_left: int}
     *
     * @throws AccessException
     */
    public function start(string $email, string $purpose, ?string $invitationToken, array $client, string $address, string $locale): array
    {
        $email = Members::normalizeEmail($email) ?? throw AccessException::invalid(['email' => lang('Access.error.email')]);

        if (! in_array($purpose, ['login', 'invitation'], true)) {
            throw AccessException::invalid(['purpose' => lang('Access.error.purpose')]);
        }

        if (! $this->mailSettings->isConfigured()) {
            throw AccessException::make('mail_not_configured', 503);
        }

        $this->hitLimits($email, $address);

        // Anyone can create a row, so none outlives its code.
        $this->db->table('login_challenges')->where('expires_at <=', Time::now()->getTimestamp())->delete();

        $invitation = null;

        if ($purpose === 'invitation') {
            $invitation = is_string($invitationToken) ? $this->invitations->usable($invitationToken) : null;
        }

        $eligible = match ($purpose) {
            'login'      => $this->mayLogin($email),
            'invitation' => $invitation !== null
                && ($invitation['kind'] !== 'email' || $invitation['email'] === $email)
                && $this->mayAcceptInvitation($email),
        };

        $tx  = Secrets::token(16);
        $now = Time::now()->getTimestamp();

        $this->db->table('login_challenges')->insert([
            'tx_hash'         => Secrets::hmac('tx', $tx),
            'purpose'         => $purpose,
            'email'           => $email,
            'invitation_id'   => $invitation === null ? null : (int) $invitation['id'],
            'eligible'        => $eligible ? 1 : 0,
            'client_kind'     => ($client['kind'] ?? 'browser') === 'app' ? 'app' : 'browser',
            'client_name'     => isset($client['name']) ? mb_substr((string) $client['name'], 0, 60) : null,
            // Longer than any platform there is; verify() refuses an unknown one.
            'client_platform' => isset($client['platform']) ? mb_substr((string) $client['platform'], 0, 32) : null,
            'ip'              => $address,
            'created_at'      => $now,
            'expires_at'      => $now + self::CODE_TTL,
        ]);
        $id = (int) $this->db->insertID();

        $this->issue($id, $tx, $email, $purpose, $invitation === null ? null : (int) $invitation['id'], $eligible, $locale);

        return $this->answer($tx, self::MAX_GUESSES);
    }

    /**
     * @return array{transaction_id: string, method: string, code_length: int, expires_in: int, resend_after: int, attempts_left: int}
     *
     * @throws AccessException
     */
    public function resend(string $tx, string $address, string $locale): array
    {
        $row = $this->open($tx) ?? throw AccessException::make('transaction_expired', 410);
        $now = Time::now()->getTimestamp();

        $wait = (int) $row['last_sent_at'] + self::RESEND_AFTER - $now;

        if ($row['last_sent_at'] !== null && $wait > 0) {
            throw AccessException::tooMany($wait);
        }

        $this->hitLimits($row['email'], $address);
        $this->hit('tx_' . $row['id'], self::PER_TX);

        // The new code replaces the old one, which stops working at once.
        $this->db->table('login_challenges')->where('id', $row['id'])->update(['attempts' => 0]);
        $this->issue((int) $row['id'], $tx, $row['email'], $row['purpose'], $row['invitation_id'] === null ? null : (int) $row['invitation_id'], (bool) $row['eligible'], $locale);

        return $this->answer($tx, self::MAX_GUESSES);
    }

    /**
     * Checks the code. On success the transaction is spent, the invitation (if any) is accepted and
     * the account exists; the caller opens the session.
     *
     * @return array{user: User, client: array{kind: string, name: ?string, platform: ?string}}
     *
     * @throws AccessException
     */
    public function verify(string $tx, string $code): array
    {
        $hash = Secrets::hmac('tx', $tx);
        $now  = Time::now()->getTimestamp();

        // Count the guess first, atomically: parallel guesses cannot exceed the limit.
        $this->db->query(
            "UPDATE login_challenges SET attempts = attempts + 1
             WHERE tx_hash = ? AND status = 'open' AND expires_at > ? AND attempts < ?",
            [$hash, $now, self::MAX_GUESSES],
        );

        if ($this->db->affectedRows() !== 1) {
            throw AccessException::make('transaction_expired', 410);
        }

        $row  = $this->db->table('login_challenges')->where('tx_hash', $hash)->get()->getRowArray();
        $left = max(0, self::MAX_GUESSES - (int) $row['attempts']);

        $expected = $row['code_hash'];
        $given    = preg_match('/\A\d{6}\z/', $code) === 1
            ? Secrets::hmac('code', $this->binding($tx, $row['purpose'], $row['email'], $row['invitation_id']) . '|' . $code)
            : null;

        if (! (bool) $row['eligible'] || $expected === null || $given === null || ! Secrets::equals((string) $expected, $given)) {
            if ($left === 0) {
                $this->db->table('login_challenges')->where('id', $row['id'])->update(['status' => 'dead']);
            }

            throw AccessException::make('invalid_code', 422, ['attempts_left' => $left]);
        }

        $this->db->transBegin();

        try {
            $this->db->query("UPDATE login_challenges SET status = 'used' WHERE id = ? AND status = 'open'", [$row['id']]);

            // The framework types affectedRows() as 1; with a concurrent use it is 0.
            if ($this->db->affectedRows() !== 1) { // @phpstan-ignore notIdentical.alwaysFalse
                throw AccessException::make('transaction_expired', 410);
            }

            $user = $row['purpose'] === 'invitation'
                ? $this->accept($row)
                : $this->existing($row['email']);

            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        $this->members->markEmailVerified((int) $user->id);
        $this->audit->record('login.code_verified', (int) $user->id, context: ['purpose' => $row['purpose']]);

        return ['user' => $user, 'client' => [
            'kind'     => (string) $row['client_kind'],
            'name'     => $row['client_name'],
            'platform' => $row['client_platform'],
        ]];
    }

    /** The email may receive a sign-in code: it belongs to an account that can still sign in. */
    private function mayLogin(string $email): bool
    {
        $row = $this->members->byEmail($email);

        return $row !== null && $row['email_verified_at'] !== null && $this->members->mayUse((int) $row['user_id']);
    }

    /** A suspended or expired member must not be given a message by a link; a new address may. */
    private function mayAcceptInvitation(string $email): bool
    {
        $row = $this->members->byEmail($email);

        return $row === null || $this->members->state((int) $row['user_id']) === 'active';
    }

    /** @param array<string, mixed> $row */
    private function accept(array $row): User
    {
        $invitation = $this->invitations->find((int) ($row['invitation_id'] ?? 0));

        if ($invitation === null || ($invitation['kind'] === 'email' && $invitation['email'] !== $row['email'])) {
            throw AccessException::make('invitation_not_found', 404);
        }

        $existing = $this->members->byEmail($row['email']);

        if ($existing !== null) {
            $state = $this->members->state((int) $existing['user_id']);

            if ($state === 'suspended') {
                throw AccessException::make('account_suspended', 403);
            }

            if ($state === 'expired') {
                throw AccessException::make('access_expired', 403);
            }

            $user = service('accounts')->get((int) $existing['user_id']);
        } else {
            // Checked before creating anyone: a used-up link must not leave an account behind.
            if (Invitations::stateOf($invitation) !== 'active') {
                throw AccessException::make('invitation_not_found', 404);
            }

            $limits = (array) json_decode((string) $invitation['limits'], true);
            $user   = $this->members->create($row['email'], $limits, $invitation['created_by'] === null ? null : (int) $invitation['created_by']);
        }

        $this->invitations->redeem((int) $invitation['id'], (int) $user->id);
        $this->grants->add(
            (int) $user->id,
            (array) json_decode((string) $invitation['scopes'], true),
            (int) $invitation['id'],
            $invitation['grant_expires_at'] === null ? null : (int) $invitation['grant_expires_at'],
            (string) $invitation['label'],
        );

        return $user;
    }

    private function existing(string $email): User
    {
        $row = $this->members->byEmail($email) ?? throw AccessException::make('transaction_expired', 410);

        return match ($this->members->state((int) $row['user_id'])) {
            'suspended' => throw AccessException::make('account_suspended', 403),
            'expired'   => $this->members->isAdmin((int) $row['user_id']) ? service('accounts')->get((int) $row['user_id']) : throw AccessException::make('access_expired', 403),
            default     => service('accounts')->get((int) $row['user_id']),
        };
    }

    private function issue(int $id, string $tx, string $email, string $purpose, ?int $invitationId, bool $eligible, string $locale): void
    {
        $now = Time::now()->getTimestamp();

        $update = ['last_sent_at' => $now, 'code_issued_at' => $now, 'expires_at' => $now + self::CODE_TTL, 'code_hash' => null];
        $code   = null;

        if ($eligible) {
            $code               = str_pad((string) random_int(0, 999_999), self::CODE_LENGTH, '0', STR_PAD_LEFT);
            $update['code_hash'] = Secrets::hmac('code', $this->binding($tx, $purpose, $email, $invitationId) . '|' . $code);
        }

        $this->db->table('login_challenges')->where('id', $id)->update($update);

        if ($code === null) {
            return;
        }

        $this->afterResponse->run(function () use ($email, $code, $purpose, $locale): void {
            try {
                $this->mail->sendCode($email, $code, $purpose, $locale);
            } catch (MailFailure $e) {
                // The person is not told (that would reveal the address exists); the administrator is.
                $this->recordMailFailure($e->category);
            }
        });
    }

    public function recordMailFailure(string $category): void
    {
        log_message('warning', 'A sign-in message could not be sent: ' . $category);
        service('settings')->set('Access.mailLastFailure', $category . '|' . Time::now()->getTimestamp());
    }

    /** What a code is tied to: purpose, server, email, invitation and transaction. */
    private function binding(string $tx, string $purpose, string $email, mixed $invitationId): string
    {
        return implode('|', [
            Secrets::hmac('server', (string) config('App')->baseURL),
            $purpose,
            $email,
            (string) ($invitationId ?? 0),
            $tx,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function open(string $tx): ?array
    {
        $row = $this->db->table('login_challenges')->where('tx_hash', Secrets::hmac('tx', $tx))->get()->getRowArray();

        if ($row === null || $row['status'] !== 'open' || (int) $row['expires_at'] <= Time::now()->getTimestamp()) {
            return null;
        }

        return $row;
    }

    /** @return array{transaction_id: string, method: string, code_length: int, expires_in: int, resend_after: int, attempts_left: int} */
    private function answer(string $tx, int $left): array
    {
        return [
            'transaction_id' => $tx,
            'method'         => 'email_code',
            'code_length'    => self::CODE_LENGTH,
            'expires_in'     => self::CODE_TTL,
            'resend_after'   => self::RESEND_AFTER,
            'attempts_left'  => $left,
        ];
    }

    /** @throws AccessException */
    private function hitLimits(string $email, string $address): void
    {
        $source = ClientSource::of($address);

        $this->hit('addr_' . $source, self::PER_ADDRESS);
        $this->hit('rcpt_' . $email . '|' . $source, self::PER_RECIPIENT);
        $this->hit('rcpt_' . $email, self::PER_RECIPIENT_TOTAL);
    }

    /** @param array{0: int, 1: int} $limit capacity and window seconds */
    private function hit(string $key, array $limit): void
    {
        if (! $this->throttler->check('code_' . hash('sha256', $key), $limit[0], $limit[1], 1)) {
            throw AccessException::tooMany(max(1, $this->throttler->getTokenTime()));
        }
    }
}
