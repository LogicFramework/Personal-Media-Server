<?php

declare(strict_types=1);

namespace Modules\Sources\Controllers\Web;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Database;
use Modules\Admin\Controllers\AdminController;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiLimits;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Config\Sources;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;

/**
 * AI providers, their keys (write-only) and the limits on their use (EXT-06, EXT-07).
 */
class AiController extends AdminController
{
    private const HOME = '/admin/sources/ai';

    private const BUDGET_FIELDS = ['aiMonthlyBudget' => 'float', 'aiMonthlyRequests' => 'int', 'aiMonthlyTokens' => 'int', 'aiRequestsPerSourcePerDay' => 'int', 'aiMaxInputTokens' => 'int', 'aiMaxOutputTokens' => 'int'];

    public function index(): string
    {
        $db = Database::connect();

        return view('Modules\Sources\Views\sources\ai', [
            'title'         => lang('Sources.web.title'),
            'section'       => 'sources',
            'tab'           => 'ai',
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
            'providers'     => (new AiProviderRepository($db, service('sourceKeyVault')))->all(),
            'usage'         => (new AiUsageRepository($db))->thisMonth(),
            'limits'        => AiLimits::current(),
            'kinds'         => AiProviderFactory::KINDS,
        ]);
    }

    public function add(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::HOME, $refusal);
        }

        $kind    = $this->field('kind');
        $address = trim($this->field('base_url'));
        $label   = trim($this->field('label'));
        $model   = trim($this->field('model'));
        $key     = $this->field('api_key');
        $prices  = [$this->field('input_price'), $this->field('output_price')];

        if (
            ! in_array($kind, AiProviderFactory::KINDS, true) || $label === '' || mb_strlen($label) > 60 || $model === '' || mb_strlen($model) > 100
            || (in_array($kind, AiProviderFactory::NEEDS_ADDRESS, true) && ! preg_match('#^https?://[^\s]{3,300}$#', $address))
            || array_filter($prices, static fn (string $p): bool => $p !== '' && ! is_numeric($p) || (float) $p < 0) !== []
        ) {
            return $this->failed(self::HOME, lang('Sources.error.provider'));
        }

        $id = (new AiProviderRepository(Database::connect(), service('sourceKeyVault')))->add(
            $kind,
            $label,
            $model,
            $address === '' ? null : $address,
            $key === '' ? null : $key,
            (float) $prices[0],
            (float) $prices[1],
            strtoupper(substr(trim($this->field('currency')) ?: 'USD', 0, 3)),
        );
        $this->audit('sources.provider_added', ['provider' => $id, 'kind' => $kind]);

        return $this->done(self::HOME, lang('Sources.web.providerAdded'));
    }

    public function enabled(string $id): RedirectResponse
    {
        $provider = $this->provider($id);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::HOME, $refusal);
        }

        $on = $this->field('enabled') === '1';
        (new AiProviderRepository(Database::connect(), service('sourceKeyVault')))->setEnabled((int) $provider['id'], $on);
        $this->audit('sources.provider_' . ($on ? 'enabled' : 'disabled'), ['provider' => (int) $provider['id']]);

        return $this->done(self::HOME, lang('Sources.web.saved'));
    }

    public function key(string $id): RedirectResponse
    {
        $provider = $this->provider($id);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::HOME, $refusal);
        }

        $key = $this->field('api_key');
        (new AiProviderRepository(Database::connect(), service('sourceKeyVault')))->replaceKey((int) $provider['id'], $key === '' ? null : $key);
        $this->audit('sources.provider_key_replaced', ['provider' => (int) $provider['id']]);

        return $this->done(self::HOME, lang('Sources.web.keyStored'));
    }

    public function budget(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::HOME, $refusal);
        }

        $values = [];

        foreach (self::BUDGET_FIELDS as $name => $type) {
            $raw = $this->field($name);

            if ($raw === '' || ! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 1_000_000_000) {
                return $this->failed(self::HOME, lang('Sources.error.limits'));
            }

            $values[$name] = $type === 'int' ? (int) $raw : (float) $raw;
        }

        foreach ($values as $name => $value) {
            service('settings')->set(Sources::class . '.' . $name, $value);
        }

        $this->audit('sources.limits_changed', ['budget' => $values['aiMonthlyBudget']]);

        return $this->done(self::HOME, lang('Sources.web.saved'));
    }

    /**
     * @return array<string, mixed>
     */
    private function provider(string $id): array
    {
        try {
            $found = ctype_digit($id) && strlen($id) <= 18 ? (new AiProviderRepository(Database::connect(), service('sourceKeyVault')))->find((int) $id) : null;
        } catch (AiException) {
            $found = null;
        }

        if ($found === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $found;
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function audit(string $event, array $context): void
    {
        service('auditLog')->record($event, $this->actorId(), address: $this->address(), context: $context);
    }
}
