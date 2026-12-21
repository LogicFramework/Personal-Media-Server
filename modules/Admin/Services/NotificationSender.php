<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Closure;
use Config\Services;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use RuntimeException;
use Throwable;

/**
 * Sends one message to one target (ADM-09), from the worker only. ntfy gets its JSON publishing
 * format (POST to the server's root with `topic`, `title`, `message`, `click`, `tags`; a token as
 * `Authorization: Bearer`, docs.ntfy.sh/publish read 2026-12-21). A webhook gets the message as
 * JSON, signed with `X-PMS-Signature: sha256=<HMAC-SHA256 of the body>` when it has a secret.
 *
 * Short timeouts, no redirects. Errors name an HTTP status or "unreachable", never an address,
 * since webhook addresses often carry a secret.
 */
final class NotificationSender
{
    public const SIGNATURE_HEADER = 'X-PMS-Signature';

    /**
     * @param Closure(string, array<string, string>, string): int|null $post Sends a POST and answers its status;
     *                                                                       throws when the address cannot be reached
     */
    public function __construct(private readonly ?Closure $post = null)
    {
    }

    /**
     * @param array{kind: string, url: string, topic: string, token: string, secret: string} $target from NotificationTargets::find()
     * @param array<string, mixed>                                                            $message from Announcements
     *
     * @throws PermanentJobFailure for an answer that a repeat would not change (a 4xx other than 408 and 429)
     * @throws RuntimeException    for anything worth trying again
     */
    public function send(array $target, array $message): void
    {
        $request = self::request($target, $message);

        if (NotificationTargets::validUrl($request['url']) === null) {
            throw new PermanentJobFailure('invalid address');
        }

        try {
            $status = $this->post !== null
                ? ($this->post)($request['url'], $request['headers'], $request['body'])
                : self::post($request['url'], $request['headers'], $request['body']);
        } catch (Throwable) {
            throw new RuntimeException('unreachable');
        }

        if ($status >= 200 && $status < 300) {
            return;
        }

        if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
            throw new PermanentJobFailure('HTTP ' . $status);
        }

        throw new RuntimeException('HTTP ' . $status);
    }

    /**
     * @param array{kind: string, url: string, topic: string, token: string, secret: string} $target
     * @param array<string, mixed>                                                            $message
     *
     * @return array{url: string, headers: array<string, string>, body: string}
     */
    public static function request(array $target, array $message): array
    {
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'PersonalMediaServer-notifications'];

        if ($target['kind'] === 'ntfy') {
            $body = [
                'topic'   => $target['topic'],
                'title'   => (string) ($message['title'] ?? ''),
                'message' => (string) ($message['text'] ?? ''),
                'tags'    => [match ($message['event'] ?? '') {
                    'titles'   => 'clapper',
                    'requests' => 'inbox_tray',
                    'updates'  => 'arrow_up',
                    default    => 'bell',
                }],
            ];

            if (($message['url'] ?? '') !== '') {
                $body['click'] = (string) $message['url'];
            }

            if ($target['token'] !== '') {
                $headers['Authorization'] = 'Bearer ' . $target['token'];
            }

            return ['url' => rtrim($target['url'], '/') . '/', 'headers' => $headers, 'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }

        $body = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers['X-PMS-Event'] = (string) ($message['event'] ?? '');

        if ($target['secret'] !== '') {
            $headers[self::SIGNATURE_HEADER] = self::signature($body, $target['secret']);
        }

        return ['url' => $target['url'], 'headers' => $headers, 'body' => $body];
    }

    /** What a receiver compares: `sha256=` and the hex HMAC-SHA256 of the raw body under the secret. */
    public static function signature(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /** @param array<string, string> $headers */
    private static function post(string $url, array $headers, string $body): int
    {
        $client = Services::curlrequest([
            'timeout'         => 10,
            'connect_timeout' => 5,
            'http_errors'     => false,
            'allow_redirects' => false,
        ], null, null, false);

        return $client->post($url, ['headers' => $headers, 'body' => $body])->getStatusCode();
    }
}
