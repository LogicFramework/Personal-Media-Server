<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Admin;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\MailFailure;
use Modules\Catalog\Services\AgeRatings;

/**
 * Invitations: choose, review, create. Opening an invitation link never signs anyone in; the link
 * of a new invitation is shown once here (and mailed, for an email invitation).
 */
class InvitationController extends AccessAdminController
{
    private const ADDRESS = '/admin/invitations';

    public function index(): string
    {
        return $this->form(InvitationForm::blank(), []);
    }

    /**
     * Step 2: what exactly would be shared, before anything exists.
     *
     * @param string|null $refusal why step 3 did not go on
     */
    public function review(?string $refusal = null): string
    {
        $form   = InvitationForm::read($this->request);
        $errors = $form->errors;
        $lines  = [];

        $input = $form->toInput(fn (string $date): ?int => $this->dateToTime($date));

        if ($form->values['access_end'] !== '' && $input['grant_expires_at'] === null) {
            $errors['access_end'] = lang('AccessAdmin.invite.errDate');
        }

        if ($errors === []) {
            try {
                $scopes = service('accessGrants')->validate($input['scopes']);

                foreach ($scopes as $s) {
                    $lines[] = service('accessGrants')->describe($s['scope'], $s['scope_id']);
                }

                if ($input['grant_expires_at'] !== null && $input['grant_expires_at'] <= Time::now()->getTimestamp()) {
                    $errors['access_end'] = lang('AccessAdmin.invite.errDatePast');
                }
            } catch (AccessException $e) {
                $errors = $errors + $e->errors;
            }
        }

        if ($errors !== []) {
            return $this->form($form, $errors);
        }

        $seconds = \Modules\Access\Services\Invitations::EXPIRIES[$form->values['expiry']];

        return $this->render('invitation_review', 'invitations', lang('AccessAdmin.review.title'), [
            'form'       => $form,
            'lines'      => $lines,
            'expiresAt'  => $seconds === null ? null : Time::now()->getTimestamp() + $seconds,
            'accessEnd'  => $input['grant_expires_at'],
            'maxUses'    => $input['max_uses'],
            'serverName' => service('instanceInfo')->serverName(),
            'refusal'    => $refusal,
        ]);
    }

    /** Back from the review to the form, with everything still filled in. */
    public function edit(): string
    {
        return $this->form(InvitationForm::read($this->request), []);
    }

    /** Step 3. */
    public function create(): string|RedirectResponse
    {
        $form  = InvitationForm::read($this->request);
        $input = $form->toInput(fn (string $date): ?int => $this->dateToTime($date));

        if ($form->errors !== []) {
            return $this->form($form, $form->errors);
        }

        // Admitting people is a change of access like any other: the password again.
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->review($refusal);
        }

        $invitations = service('invitations');

        try {
            $made = $invitations->create($this->actorId(), $input, $this->address());
        } catch (AccessException $e) {
            return $this->form($form, $e->errors !== [] ? $e->errors : ['form' => $e->getMessage()]);
        }

        $row    = $invitations->find($made['id']);
        $sent   = false;
        $failed = null;

        if ($form->values['kind'] === 'email' && $row !== null) {
            [$sent, $failed] = $this->mail((string) $row['email'], $made['url'], $row);

            if ($sent) {
                $invitations->markSent($made['id']);
            }
        }

        return $this->render('invitation_created', 'invitations', lang('AccessAdmin.created.title'), [
            'kind'    => $form->values['kind'],
            'email'   => $form->values['email'],
            'url'     => $made['url'],
            'sent'    => $sent,
            'failure' => $failed,
            'resent'  => false,
        ]);
    }

    public function resend(int $id): string|RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        $invitations = service('invitations');
        $new         = $invitations->rotate($this->actorId(), $id);

        if ($new === null) {
            return $this->failed(self::ADDRESS, lang('AccessAdmin.invite.cannotResend'));
        }

        $row = $invitations->find($id);
        [$sent, $failed] = $this->mail($new['email'], $new['url'], (array) $row);

        return $this->render('invitation_created', 'invitations', lang('AccessAdmin.created.title'), [
            'kind'    => 'email',
            'email'   => $new['email'],
            'url'     => $new['url'],
            'sent'    => $sent,
            'failure' => $failed,
            'resent'  => true,
        ]);
    }

    public function revoke(int $id): RedirectResponse
    {
        $changed = service('invitations')->revoke($this->actorId(), $id, $this->address());

        return $changed
            ? $this->done(self::ADDRESS, lang('AccessAdmin.invite.revoked'))
            : $this->failed(self::ADDRESS, lang('AccessAdmin.invite.cannotRevoke'));
    }

    /** GET /admin/invitations/search?kind=movie|series|collection&q=…: up to 20 matches for the pickers. */
    public function search(): ResponseInterface
    {
        $kind = (string) $this->request->getGet('kind');
        $term = trim((string) $this->request->getGet('q'));
        $term = mb_substr($term, 0, 80);

        if (! in_array($kind, InvitationForm::PICKS, true) || mb_strlen($term) < 2) {
            return $this->response->setJSON(['data' => []]);
        }

        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)) . '%';
        $db   = db_connect();

        if ($kind === 'collection') {
            $rows = $db->query(
                "SELECT id, name, NULL AS year FROM collections WHERE search_name LIKE ? ESCAPE '\\' ORDER BY sort_name LIMIT 20",
                [$like],
            )->getResultArray();
        } else {
            $rows = $db->query(
                "SELECT id, name, year FROM titles WHERE kind = ? AND search_name LIKE ? ESCAPE '\\' ORDER BY sort_name LIMIT 20",
                [$kind === 'movie' ? 'movie' : 'show', $like],
            )->getResultArray();
        }

        return $this->response->setJSON(['data' => array_map(static fn (array $r): array => [
            'id'    => (int) $r['id'],
            'name'  => (string) $r['name'],
            'year'  => $r['year'] === null ? null : (int) $r['year'],
            'value' => $kind . ':' . (int) $r['id'],
        ], $rows)]);
    }

    /** @param array<string, string> $errors */
    private function form(InvitationForm $form, array $errors): string
    {
        $picks = [];

        foreach ($form->values['picks'] as $pick) {
            [$kind, $id] = InvitationForm::parsePick($pick) ?? [null, 0];

            if ($kind !== null) {
                $picks[$pick] = service('accessGrants')->describe($kind, $id);
            }
        }

        return $this->render('invitations', 'invitations', lang('AccessAdmin.invite.title'), [
            'form'        => $form,
            'errors'      => $errors,
            'libraries'   => db_connect()->query('SELECT id, name FROM libraries ORDER BY name')->getResultArray(),
            'picks'       => $picks,
            'invitations' => service('invitations')->all(),
            'heights'     => InvitationForm::HEIGHTS,
            'ages'        => AgeRatings::LIMITS,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{0: bool, 1: ?string} whether the message went out, and the failure category if not
     */
    private function mail(string $to, string $url, array $row): array
    {
        try {
            service('accessMail')->sendInvitation(
                $to,
                $url,
                implode('; ', service('invitations')->summary($row)),
                $row['expires_at'] === null ? null : (int) $row['expires_at'],
                service('request')->getLocale(),
            );

            return [true, null];
        } catch (MailFailure $e) {
            service('settings')->set('Access.mailLastFailure', $e->category . '|' . Time::now()->getTimestamp());

            return [false, $e->category];
        }
    }
}
