<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Access\Services\Members;
use Modules\Identity\Services\AccountService;

// Identity knows nothing of access: every account it creates gets its access row here. An
// administrator created at setup or from the command line states an email (the person at the
// server vouches for it); without one the account has a placeholder and signs in with its password.
Events::on(AccountService::CREATED, static function (mixed ...$args): void {
    $userId = (int) ($args[0] ?? 0);
    $email  = is_string($args[1] ?? null) ? $args[1] : null;
    $clean = $email === null ? null : Members::normalizeEmail($email);
    $db    = db_connect();

    $name = (string) ($db->table('users')->select('username')->where('id', $userId)->get()->getRowArray()['username'] ?? 'account' . $userId);
    $now  = time();

    $db->query(
        'INSERT OR IGNORE INTO account_access (user_id, email, email_verified_at, created_at) VALUES (?, ?, ?, ?)',
        [$userId, $clean ?? ($name . '@pms.invalid'), $clean === null ? null : $now, $now],
    );
});
