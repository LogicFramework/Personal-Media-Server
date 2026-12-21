<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Admin;

use CodeIgniter\HTTP\IncomingRequest;
use Modules\Access\Services\Invitations;
use Modules\Catalog\Services\AgeRatings;
use Modules\Access\Services\Members;

/**
 * The invitation form read from a request: what was typed (to show again), what is wrong with it,
 * and what the Invitations service takes. Nothing here touches the database.
 */
final class InvitationForm
{
    public const HEIGHTS = [480, 720, 1080, 2160];
    public const USES    = ['1', '5', '10', 'custom', 'unlimited'];
    public const PICKS   = ['movie', 'series', 'collection'];

    /**
     * @param array<string, mixed>  $values see read()
     * @param array<string, string> $errors
     */
    private function __construct(public readonly array $values, public readonly array $errors)
    {
    }

    public static function blank(): self
    {
        return new self(self::defaults(), []);
    }

    public static function read(IncomingRequest $request): self
    {
        $text = static function (string $name) use ($request): string {
            $v = $request->getPost($name);

            return is_string($v) ? trim($v) : '';
        };
        $list = static function (string $name) use ($request): array {
            $v = $request->getPost($name);

            return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        };

        $values = [
            'kind'              => $text('kind') === 'link' ? 'link' : 'email',
            'email'             => mb_substr($text('email'), 0, 254),
            'label'             => mb_substr($text('label'), 0, 100),
            'access'            => $text('access') === 'selected' ? 'selected' : 'all',
            'libraries'         => array_values(array_unique(array_map('intval', array_filter($list('libraries'), 'ctype_digit')))),
            'picks'             => array_values(array_unique(array_filter($list('picks'), static fn (string $p): bool => self::parsePick($p) !== null))),
            'expiry'            => $text('expiry'),
            'uses'              => $text('uses'),
            'uses_custom'       => $text('uses_custom'),
            'access_end'        => $text('access_end'),
            'max_streams'       => $text('max_streams'),
            'max_devices'       => $text('max_devices'),
            'max_height'        => $text('max_height'),
            'allow_transcoding' => $text('allow_transcoding') === '1',
            'allow_download'    => $text('allow_download') === '1',
            'max_age'           => $text('max_age'),
            'allow_unrated'     => $text('allow_unrated') === '1',
        ] + self::defaults();

        $errors = [];

        if ($values['kind'] === 'email' && Members::normalizeEmail($values['email']) === null) {
            $errors['email'] = lang('AccessAdmin.invite.errEmail');
        }

        if (! array_key_exists($values['expiry'], Invitations::EXPIRIES)) {
            $values['expiry'] = '7d';
        }

        if (! in_array($values['uses'], self::USES, true)) {
            $values['uses'] = '1';
        }

        if ($values['kind'] === 'link' && $values['uses'] === 'custom' && (preg_match('/\A\d{1,5}\z/', $values['uses_custom']) !== 1 || (int) $values['uses_custom'] < 1)) {
            $errors['uses'] = lang('AccessAdmin.invite.errUses');
        }

        if ($values['access'] === 'selected' && $values['libraries'] === [] && $values['picks'] === []) {
            $errors['access'] = lang('AccessAdmin.invite.errNothing');
        }

        foreach (['max_streams', 'max_devices'] as $field) {
            if ($values[$field] !== '' && (preg_match('/\A\d{1,3}\z/', $values[$field]) !== 1 || (int) $values[$field] < 1)) {
                $errors[$field] = lang('AccessAdmin.invite.errLimit');
            }
        }

        if ($values['max_height'] !== '' && ! in_array((int) $values['max_height'], self::HEIGHTS, true)) {
            $values['max_height'] = '';
        }

        // Unlike the quality, an age limit that cannot be read is refused, never dropped.
        if (! self::validAge($values['max_age'])) {
            $errors['max_age'] = lang('AccessAdmin.invite.errAge');
        }

        return new self($values, $errors);
    }

    /** Whether a typed maximum age is none ("") or one of the ages offered. */
    public static function validAge(string $age): bool
    {
        return $age === '' || (ctype_digit($age) && strlen($age) <= 2 && in_array((int) $age, AgeRatings::LIMITS, true));
    }

    /** @return array{0: string, 1: int}|null kind and id of a picked title or collection ("movie:12") */
    public static function parsePick(string $pick): ?array
    {
        if (preg_match('/\A(movie|series|collection):([1-9]\d{0,9})\z/', $pick, $m) !== 1) {
            return null;
        }

        return [$m[1], (int) $m[2]];
    }

    /** @return list<array{scope: string, scope_id?: int}> */
    public function scopes(): array
    {
        if ($this->values['access'] === 'all') {
            return [['scope' => 'all']];
        }

        $scopes = [];

        foreach ($this->values['libraries'] as $id) {
            $scopes[] = ['scope' => 'library', 'scope_id' => $id];
        }

        foreach ($this->values['picks'] as $pick) {
            [$kind, $id] = self::parsePick($pick) ?? [null, 0];
            $scopes[]    = ['scope' => $kind, 'scope_id' => $id];
        }

        return $scopes;
    }

    /**
     * @param callable(string): ?int $dateToTime
     *
     * @return array<string, mixed> what Invitations::create() takes
     */
    public function toInput(callable $dateToTime): array
    {
        $v    = $this->values;
        $uses = match ($v['uses']) {
            'custom'    => (int) $v['uses_custom'],
            'unlimited' => null,
            default     => (int) $v['uses'],
        };

        return [
            'kind'             => $v['kind'],
            'email'            => $v['email'],
            'label'            => $v['label'],
            'scopes'           => $this->scopes(),
            'expiry'           => $v['expiry'],
            'max_uses'         => $v['kind'] === 'email' ? 1 : $uses,
            'grant_expires_at' => $v['access_end'] === '' ? null : $dateToTime($v['access_end']),
            'limits'           => [
                'max_streams'       => $v['max_streams'],
                'max_devices'       => $v['max_devices'],
                'max_height'        => $v['max_height'],
                'allow_transcoding' => $v['allow_transcoding'],
                'allow_download'    => $v['allow_download'],
                'max_age'           => $v['max_age'],
                'allow_unrated'     => $v['allow_unrated'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function defaults(): array
    {
        return [
            'kind' => 'email', 'email' => '', 'label' => '', 'access' => 'all', 'libraries' => [], 'picks' => [],
            'expiry' => '7d', 'uses' => '1', 'uses_custom' => '', 'access_end' => '', 'max_streams' => '', 'max_devices' => '',
            'max_height' => '', 'allow_transcoding' => false, 'allow_download' => false, 'max_age' => '', 'allow_unrated' => true,
        ];
    }
}
