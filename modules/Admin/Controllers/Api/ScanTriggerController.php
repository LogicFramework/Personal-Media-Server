<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use App\Controllers\BaseController;
use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Access\Services\ClientSource;
use Modules\Admin\Config\Services;
use Modules\Admin\Services\ScanTrigger;

/**
 * `POST /api/v1/integrations/scan` (ADM-08): Sonarr, Radarr or a script asks for a scan after a file
 * arrived. No session: the integration key comes in `X-Api-Key` or as the password of HTTP Basic
 * authentication, never in the address (which reaches logs). Failed keys are limited per address.
 */
class ScanTriggerController extends BaseController
{
    /** Wrong keys one address may send in WINDOW seconds. */
    private const FAILURES = 10;
    private const WINDOW   = 600;

    /** Webhook bodies of Sonarr and Radarr are a few kilobytes. */
    private const MAX_BODY = 262_144;

    public function scan(): ResponseInterface
    {
        // A key in the address has already reached a log; refusing it makes the sender fix that.
        if ($this->request->getUri()->getQuery() !== '') {
            return Problem::response(400, 'query_not_allowed', lang('Admin.integrations.api.query'));
        }

        $throttler = service('throttler');
        $bucket    = 'integration_scan_' . hash('sha256', ClientSource::of($this->request->getIPAddress()));

        // Looked at without counting: only a wrong key uses the allowance up.
        if (! $throttler->check($bucket, self::FAILURES, self::WINDOW, 0)) {
            return Problem::response(429, 'too_many_attempts', lang('Admin.integrations.api.tooMany'))
                ->setHeader('Retry-After', (string) max(1, $throttler->getTokenTime()));
        }

        if (! Services::integrationKey()->matches($this->presentedKey())) {
            $throttler->check($bucket, self::FAILURES, self::WINDOW);

            return Problem::response(401, 'unauthenticated', lang('Admin.integrations.api.key'))
                ->setHeader('WWW-Authenticate', 'Basic realm="pms-integrations"');
        }

        $raw = (string) $this->request->getBody();

        if (strlen($raw) > self::MAX_BODY) {
            return Problem::response(413, 'body_too_large', lang('Admin.integrations.api.body'));
        }

        $body = $raw === '' ? [] : json_decode($raw, true, 32);

        if (! is_array($body)) {
            return Problem::response(400, 'invalid_body', lang('Admin.integrations.api.body'));
        }

        $request = ScanTrigger::parse($body);

        if ($request['test']) {
            return $this->response->setJSON(['test' => true, 'libraries' => []]);
        }

        return $this->response->setStatusCode(202)->setJSON(['test' => false, 'libraries' => Services::scanTrigger()->scan($request)]);
    }

    /** The key of `X-Api-Key`, else the password of Basic authentication (any user name). */
    private function presentedKey(): string
    {
        $header = trim($this->request->getHeaderLine('X-Api-Key'));

        if ($header !== '') {
            return $header;
        }

        if (preg_match('/\ABasic[ \t]+([A-Za-z0-9+\/=]+)\z/i', trim($this->request->getHeaderLine('Authorization')), $match) !== 1) {
            return '';
        }

        $pair = base64_decode($match[1], true);

        return is_string($pair) && str_contains($pair, ':') ? substr($pair, strpos($pair, ':') + 1) : '';
    }
}
