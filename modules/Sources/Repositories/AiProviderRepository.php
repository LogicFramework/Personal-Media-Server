<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use CodeIgniter\Database\BaseConnection;
use Modules\Library\Repositories\Repository;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\KeyVault;

/**
 * Configured AI providers. Rows leave this class without the key (only `has_key`);
 * the key is decrypted for one call and handed straight to the adapter.
 */
final class AiProviderRepository extends Repository
{
    private const COLUMNS = 'id, kind, label, base_url, model, (api_key_encrypted IS NOT NULL) AS has_key, enabled, input_price, output_price, currency, created_at';

    public function __construct(BaseConnection $db, private readonly KeyVault $vault)
    {
        parent::__construct($db);
    }

    /**
     * @throws \InvalidArgumentException for an unknown kind, a missing address or a negative price
     */
    public function add(string $kind, string $label, string $model, ?string $baseUrl, ?string $apiKey, float $inputPrice = 0.0, float $outputPrice = 0.0, string $currency = 'USD'): int
    {
        if (! in_array($kind, AiProviderFactory::KINDS, true) || trim($label) === '' || trim($model) === '' || $inputPrice < 0 || $outputPrice < 0) {
            throw new \InvalidArgumentException('The provider is not valid.');
        }

        if (in_array($kind, AiProviderFactory::NEEDS_ADDRESS, true) && ($baseUrl === null || preg_match('#^https?://[^\s/@]+#i', $baseUrl) !== 1)) {
            throw new \InvalidArgumentException('This kind of provider needs an http or https address.');
        }

        $row = $this->row(
            'INSERT INTO ' . $this->table('ai_providers') . ' (kind, label, base_url, model, api_key_encrypted, input_price, output_price, currency) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$kind, trim($label), in_array($kind, AiProviderFactory::NEEDS_ADDRESS, true) ? $baseUrl : null, trim($model), $apiKey === null || $apiKey === '' ? null : $this->vault->seal($apiKey), $inputPrice, $outputPrice, strtoupper(substr($currency, 0, 8))],
        );

        return (int) $row['id'];
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->execute('UPDATE ' . $this->table('ai_providers') . ' SET enabled = ? WHERE id = ?', [$enabled ? 'true' : 'false', $id]);
    }

    /** Replaces the key; null removes it. */
    public function replaceKey(int $id, ?string $apiKey): void
    {
        $this->execute('UPDATE ' . $this->table('ai_providers') . ' SET api_key_encrypted = ? WHERE id = ?', [$apiKey === null || $apiKey === '' ? null : $this->vault->seal($apiKey), $id]);
    }

    /**
     * @return array<string, mixed>|null without the key
     */
    public function find(int $id): ?array
    {
        return $this->row('SELECT ' . self::COLUMNS . ' FROM ' . $this->table('ai_providers') . ' WHERE id = ?', [$id]);
    }

    /**
     * @return list<array<string, mixed>> without the keys
     */
    public function all(): array
    {
        return $this->rows('SELECT ' . self::COLUMNS . ' FROM ' . $this->table('ai_providers') . ' ORDER BY id');
    }

    /**
     * The key for one call.
     *
     * @throws AiException when it cannot be decrypted
     */
    public function keyFor(int $id): ?string
    {
        $row = $this->row('SELECT api_key_encrypted FROM ' . $this->table('ai_providers') . ' WHERE id = ?', [$id]);

        return $row === null || $row['api_key_encrypted'] === null ? null : $this->vault->open((string) $row['api_key_encrypted']);
    }
}
