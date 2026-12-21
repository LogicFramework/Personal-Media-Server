<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;

/**
 * Signing in with one button on a development machine, as the administrator or as a guest
 * (a member), so that nobody has to remember an email code or a password there.
 *
 * Never anywhere else: the routes exist only in the development environment (Config/Routes.php),
 * and every request is checked again here: the environment, the host name the browser asked for
 * (this machine's own) and the address the request came from (this machine or a private network,
 * such as Docker's). Production sets CI_ENVIRONMENT=production.
 */
final class DevSignIn
{
    /** The guest's address; ".test" is reserved and never reaches anyone (RFC 2606). */
    public const GUEST_EMAIL = 'guest@pms.test';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Members $members,
        private readonly Grants $grants,
    ) {
    }

    /**
     * Whether the buttons may be offered and used: only in development, only on this machine.
     *
     * @param string $host    the Host header as the browser sent it, with or without a port
     * @param string $address the address the request came from
     */
    public static function allowed(string $environment, string $host, string $address): bool
    {
        $host = strtolower(trim($host));
        $host = str_starts_with($host, '[') ? substr($host, 1, (int) strpos($host, ']') - 1) : (string) preg_replace('/:\d+$/', '', $host);
        $local = $host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || str_ends_with($host, '.localhost');

        // An address that passes these flags is a public one.
        $public = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        return $environment === 'development' && $local && filter_var($address, FILTER_VALIDATE_IP) !== false && ! $public;
    }

    /** The first administrator, or null on an installation that has none yet. */
    public function admin(): ?User
    {
        $row = $this->db->table('auth_groups_users')->select('user_id')
            ->where('group', AccountService::ROLE_ADMIN)->orderBy('user_id')->get(1)->getRowArray();

        return $row === null ? null : auth()->getProvider()->findById((int) $row['user_id']);
    }

    /**
     * The guest: a member who sees everything the administrators share. Made the first time it
     * is asked for, like an invitation would make it, and the same account every time after.
     */
    public function guest(): User
    {
        $existing = $this->members->byEmail(self::GUEST_EMAIL);

        if ($existing !== null) {
            $user = auth()->getProvider()->findById((int) $existing['user_id']);

            if ($user !== null) {
                return $user;
            }
        }

        $admin = $this->admin();

        $this->db->transStart();
        $user = $this->members->create(self::GUEST_EMAIL, [], $admin === null ? null : (int) $admin->id);
        $this->grants->add((int) $user->id, [['scope' => 'all']], null, null, 'Development guest');
        $this->db->transComplete();

        return $user;
    }
}
