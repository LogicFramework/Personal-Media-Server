<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Admin;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\I18n\Time;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\Members;
use Modules\Catalog\Services\AgeRatings;

/**
 * Members as the administrator sees them: what each can reach and why, limits, suspension and
 * sessions. Members are never created here; they come in through an invitation. Changes of access
 * ask for the administrator's password.
 */
class MemberController extends AccessAdminController
{
    public function index(): string
    {
        $members = service('members');
        $rows    = $members->all();

        foreach ($rows as &$row) {
            $row['state'] = $members->state((int) $row['user_id']);
        }

        return $this->render('members', 'members', lang('AccessAdmin.members.title'), ['members' => $rows]);
    }

    public function show(int $userId): string
    {
        $members = service('members');
        $row     = $members->byUser($userId);

        if ($row === null) {
            $this->notFound();
        }

        $grants = service('accessGrants');
        $now    = Time::now()->getTimestamp();
        $list   = [];

        foreach ($grants->all($userId) as $g) {
            $scopeId = $g['scope_id'] === null ? null : (int) $g['scope_id'];
            $status  = match (true) {
                $g['revoked_at'] !== null                              => 'revoked',
                $g['expires_at'] !== null && (int) $g['expires_at'] <= $now => 'expired',
                default                                                => 'active',
            };
            $list[] = $g + ['label_text' => $grants->describe((string) $g['scope'], $scopeId), 'status' => $status];
        }

        $current = $this->typed('old_limits');

        return $this->render('member', 'members', lang('AccessAdmin.member.title'), [
            'member'    => $row,
            'userId'    => $userId,
            'isAdmin'   => $members->isAdmin($userId),
            'isSelf'    => $userId === $this->actorId(),
            'state'     => $members->state($userId),
            'effective' => $grants->effective($userId),
            'grants'    => $list,
            'sessions'  => service('sessionRegistry')->list($userId, null, null),
            'limits'    => $current ?? [
                'max_streams'       => $row['max_streams'] === null ? '' : (string) $row['max_streams'],
                'max_devices'       => $row['max_devices'] === null ? '' : (string) $row['max_devices'],
                'max_height'        => $row['max_height'] === null ? '' : (string) $row['max_height'],
                'allow_transcoding' => (int) $row['allow_transcoding'] === 1,
                'allow_download'    => (int) $row['allow_download'] === 1,
                'max_age'           => $row['max_age'] === null ? '' : (string) $row['max_age'],
                'allow_unrated'     => (int) $row['allow_unrated'] === 1,
                'access_end'        => $this->timeToDate($row['access_expires_at'] === null ? null : (int) $row['access_expires_at']),
            ],
            'heights'   => InvitationForm::HEIGHTS,
            'ages'      => AgeRatings::LIMITS,
        ]);
    }

    public function revokeGrant(int $userId, int $grantId): RedirectResponse
    {
        $to = $this->memberPage($userId);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        $own = array_column(service('accessGrants')->all($userId), 'id');

        if (! in_array((string) $grantId, array_map('strval', $own), true)) {
            return $this->failed($to, lang('AccessAdmin.member.grantMissing'));
        }

        service('accessGrants')->revoke($this->actorId(), $grantId, $this->request->getIPAddress());

        return $this->done($to, lang('AccessAdmin.member.grantRevoked'));
    }

    public function revokeAll(int $userId): RedirectResponse
    {
        $to = $this->memberPage($userId);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        $n = service('accessGrants')->revokeAll($this->actorId(), $userId, $this->request->getIPAddress());

        return $this->done($to, lang('AccessAdmin.member.allRevoked', [$n]));
    }

    public function suspend(int $userId): RedirectResponse
    {
        $to = $this->memberPage($userId);

        if ($userId === $this->actorId()) {
            return $this->failed($to, lang('AccessAdmin.member.notSelf'));
        }

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        service('members')->suspend($this->actorId(), $userId, $this->request->getIPAddress());

        return $this->done($to, lang('AccessAdmin.member.suspended'));
    }

    public function unsuspend(int $userId): RedirectResponse
    {
        $to = $this->memberPage($userId);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        service('members')->unsuspend($this->actorId(), $userId, $this->request->getIPAddress());

        return $this->done($to, lang('AccessAdmin.member.restored'));
    }

    public function email(int $userId): RedirectResponse
    {
        $to = $this->memberPage($userId);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        try {
            service('members')->changeEmail($this->actorId(), $userId, $this->field('email'), $this->request->getIPAddress());
        } catch (AccessException $e) {
            return $this->failed($to, $e->getMessage());
        }

        return $this->done($to, lang('AccessAdmin.member.emailChanged'));
    }

    public function limits(int $userId): RedirectResponse
    {
        $to    = $this->memberPage($userId);
        $typed = [
            'max_streams'       => $this->field('max_streams'),
            'max_devices'       => $this->field('max_devices'),
            'max_height'        => $this->field('max_height'),
            'allow_transcoding' => $this->field('allow_transcoding') === '1',
            'allow_download'    => $this->field('allow_download') === '1',
            'max_age'           => trim($this->field('max_age')),
            'allow_unrated'     => $this->field('allow_unrated') === '1',
            'access_end'        => $this->field('access_end'),
        ];

        foreach (['max_streams', 'max_devices'] as $name) {
            if ($typed[$name] !== '' && (preg_match('/\A\d{1,3}\z/', $typed[$name]) !== 1 || (int) $typed[$name] < 1)) {
                return $this->failed($to, lang('AccessAdmin.invite.errLimit'))->with('old_limits', $typed);
            }
        }

        if ($typed['max_height'] !== '' && ! in_array((int) $typed['max_height'], InvitationForm::HEIGHTS, true)) {
            $typed['max_height'] = '';
        }

        if (! InvitationForm::validAge($typed['max_age'])) {
            return $this->failed($to, lang('AccessAdmin.invite.errAge'))->with('old_limits', $typed);
        }

        $end = $typed['access_end'] === '' ? null : $this->dateToTime($typed['access_end']);

        if ($typed['access_end'] !== '' && $end === null) {
            return $this->failed($to, lang('AccessAdmin.invite.errDate'))->with('old_limits', $typed);
        }

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal)->with('old_limits', $typed);
        }

        service('members')->setLimits($this->actorId(), $userId, [
            'max_streams'       => Members::positiveOrNull($typed['max_streams']),
            'max_devices'       => Members::positiveOrNull($typed['max_devices']),
            'max_height'        => Members::positiveOrNull($typed['max_height']),
            'allow_transcoding' => $typed['allow_transcoding'],
            'allow_download'    => $typed['allow_download'],
            'max_age'           => Members::ageOrNull($typed['max_age']),
            'allow_unrated'     => $typed['allow_unrated'],
        ], $end, $this->request->getIPAddress());

        return $this->done($to, lang('AccessAdmin.member.limitsSaved'));
    }

    public function revokeSession(int $userId, string $id): RedirectResponse
    {
        $to      = $this->memberPage($userId);
        $revoked = service('sessionRegistry')->revoke($userId, $id, $this->request->getIPAddress());

        return $revoked
            ? $this->done($to, lang('AccessAdmin.member.sessionRevoked'))
            : $this->failed($to, lang('AccessAdmin.member.sessionMissing'));
    }

    /** The page of one member. */
    private function memberPage(int $userId): string
    {
        return '/admin/members/' . $userId;
    }
}
