<?php

declare(strict_types=1);

namespace Modules\Identity\Models;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;

/**
 * Every lookup is scoped to the owning account: there is no read by id alone.
 */
class ProfileModel extends Model
{
    protected $table         = 'profiles';
    protected $returnType    = 'array';
    protected $useTimestamps = false;
    protected $allowedFields = [
        'user_id',
        'name',
        'avatar',
        'locale',
        'preferred_audio_lang',
        'preferred_subtitle_lang',
        'subtitle_mode',
        'view_mode',
        'autoplay_next',
        'pin_hash',
        'pin_failed_attempts',
        'pin_lockouts',
        'pin_locked_until',
        'updated_at',
    ];

    public function connection(): BaseConnection
    {
        return $this->db;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forAccount(int $userId): array
    {
        return $this->where('user_id', $userId)->orderBy('id')->findAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwned(int $userId, int $id): ?array
    {
        return $this->where(['user_id' => $userId, 'id' => $id])->first();
    }

    /**
     * Reads the row and locks it until the surrounding transaction ends, so
     * that parallel PIN guesses are counted one after another.
     *
     * @return array<string, mixed>|null
     */
    public function lockOwned(int $userId, int $id): ?array
    {
        $table = $this->db->protectIdentifiers($this->db->prefixTable($this->table));

        return $this->db
            ->query("SELECT * FROM {$table} WHERE user_id = ? AND id = ?", [$userId, $id])
            ->getRowArray();
    }

    public function nameTaken(int $userId, string $name, ?int $exceptId = null): bool
    {
        $builder = $this->db->table($this->table)
            ->where('user_id', $userId)
            ->where('lower(name) = lower(' . $this->db->escape($name) . ')', null, false);

        if ($exceptId !== null) {
            $builder->where('id !=', $exceptId);
        }

        return $builder->countAllResults() > 0;
    }
}
