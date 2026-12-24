<?php

declare(strict_types=1);

namespace Notideus\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use Notideus\NotideusException;

final class ApiClient
{
    private const DEFAULT_BASE_URL = 'https://api.notideus.io';
    private const VERSION = '2.2.0';

    private readonly Client $http;
    private readonly int $maxRetries;

    /**
     * @param array{
     *     base_url?: string,
     *     timeout?: float,
     *     max_retries?: int,
     *     handler?: callable|\GuzzleHttp\HandlerStack|null
     * } $options
     */
    public function __construct(
        private readonly ?string $apiKey = null,
        array $options = [],
    ) {
        $handler = $options['handler'] ?? null;
        $stack = $handler instanceof HandlerStack ? $handler : HandlerStack::create($handler);

        $this->maxRetries = (int) ($options['max_retries'] ?? 2);
        $this->http = new Client([
            'base_uri' => rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/') . '/',
            'timeout' => (float) ($options['timeout'] ?? 30.0),
            'handler' => $stack,
            'headers' => ['User-Agent' => 'notideus-php/' . self::VERSION],
            'http_errors' => true,
        ]);
    }

    /**
     * `idempotency_key` is sent as the Idempotency-Key header, for endpoints that
     * read it there; `idempotent` marks a POST the API makes safe to repeat in
     * some other way.
     *
     * @param array{
     *     query?: array<string, mixed>,
     *     body?: array<string, mixed>,
     *     authenticated?: bool,
     *     idempotency_key?: string|null,
     *     idempotent?: bool
     * } $options
     */
    public function request(string $method, string $path, array $options = []): mixed
    {
        $opts = [];
        if (($options['authenticated'] ?? true) && $this->apiKey !== null) {
            $opts['headers']['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        if (isset($options['query'])) {
            $opts['query'] = array_filter($options['query'], static fn ($value) => $value !== null);
        }
        if (isset($options['body'])) {
            $opts['json'] = $options['body'];
        }
        if (isset($options['idempotency_key'])) {
            $opts['headers']['Idempotency-Key'] = $options['idempotency_key'];
        }
        $repeatable = $method !== 'POST'
            || ($options['idempotent'] ?? false)
            || trim($options['idempotency_key'] ?? '') !== ''
            || ($options['body']['idempotency_key'] ?? null) !== null;

        $retries = 0;
        $lastFailure = null;

        while (true) {
            try {
                $response = $this->http->request($method, ltrim($path, '/'), $opts);

                if ($response->getStatusCode() === 204) {
                    return null;
                }
                $decoded = json_decode((string) $response->getBody(), true);

                return is_array($decoded) ? $decoded : null;
            } catch (ConnectException | RequestException $e) {
                $lastFailure = $e;
                if (!$this->shouldRetry($repeatable, $retries, $e)) {
                    throw self::toException($e);
                }
                $retries++;
                $delayMs = self::retryDelayMs($retries, $e);
                if ($delayMs > 0) {
                    usleep($delayMs * 1000);
                }
            } catch (\Throwable $e) {
                // A retry attempt died before any HTTP outcome (e.g. the transport
                // blew up mid-retry); report the last definite failure instead.
                if ($lastFailure !== null) {
                    throw self::toException($lastFailure);
                }

                throw $e;
            }
        }
    }

    /**
     * Downloads a binary endpoint (raw MIME, attachments, WhatsApp files). Returns the body
     * contents plus filename (from Content-Disposition) and content type.
     * No retries — binary payloads are not idempotent-safe to re-fetch
     * blindly, and callers can re-invoke cheaply.
     *
     * @return array{contents: string, filename: string, content_type: string}
     */
    public function requestBinary(string $path): array
    {
        $opts = [];
        if ($this->apiKey !== null) {
            $opts['headers']['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        try {
            $response = $this->http->request('GET', ltrim($path, '/'), $opts);
        } catch (ConnectException | RequestException $e) {
            throw self::toException($e);
        }

        return [
            'contents' => (string) $response->getBody(),
            'filename' => self::dispositionFilename($response->getHeaderLine('Content-Disposition')) ?? 'download',
            'content_type' => $response->getHeaderLine('Content-Type') ?: 'application/octet-stream',
        ];
    }

    private function shouldRetry(
        bool $repeatable,
        int $retries,
        ConnectException | RequestException $e,
    ): bool {
        if (!$repeatable || $retries >= $this->maxRetries) {
            return false;
        }
        if ($e instanceof ConnectException) {
            return true;
        }
        $response = $e->getResponse();

        return $response === null || $response->getStatusCode() === 429 || $response->getStatusCode() >= 500;
    }

    private static function retryDelayMs(int $retries, ConnectException | RequestException $e): int
    {
        $response = $e instanceof RequestException ? $e->getResponse() : null;
        if ($response !== null && $response->hasHeader('Retry-After')) {
            return (int) $response->getHeaderLine('Retry-After') * 1000;
        }

        return (int) min(1000 * 2 ** $retries, 8000) + random_int(0, 249);
    }

    private static function toException(ConnectException | RequestException $e): NotideusException
    {
        if ($e instanceof ConnectException) {
            return new NotideusException('network_error', $e->getMessage(), 0);
        }
        $response = $e->getResponse();
        if ($response === null) {
            return new NotideusException('network_error', $e->getMessage(), 0);
        }
        /**
         * @var array{error?: array{
         *     code?: string,
         *     message?: string,
         *     reason?: string,
         *     fields?: mixed,
         *     issues?: mixed,
         *     filename?: mixed,
         *     index?: mixed
         * }}|null $payload
         */
        $payload = json_decode((string) $response->getBody(), true);
        $code = is_array($payload) && isset($payload['error']['code'])
            ? (string) $payload['error']['code']
            : 'unknown_error';
        $message = is_array($payload) && isset($payload['error']['message'])
            ? (string) $payload['error']['message']
            : 'HTTP ' . $response->getStatusCode();
        $reason = is_array($payload) && isset($payload['error']['reason'])
            ? (string) $payload['error']['reason']
            : null;
        $fields = is_array($payload) ? self::parseFields($payload['error']['fields'] ?? null) : [];
        $issues = is_array($payload) ? self::parseIssues($payload['error']['issues'] ?? null) : [];
        $filename = is_array($payload) && is_string($payload['error']['filename'] ?? null)
            ? $payload['error']['filename']
            : null;
        $index = is_array($payload) && is_int($payload['error']['index'] ?? null)
            ? $payload['error']['index']
            : null;
        $retryAfter = $response->hasHeader('Retry-After')
            ? (int) $response->getHeaderLine('Retry-After')
            : null;

        return new NotideusException(
            $code,
            $message,
            $response->getStatusCode(),
            $retryAfter,
            $reason,
            $fields,
            $issues,
            $filename,
            $index,
            is_array($payload) ? self::parseDetails($payload['error'] ?? null) : [],
        );
    }

    /**
     * The name of a download. One with accents comes percent-encoded in
     * `filename*=` (RFC 6266), the others in `filename=`.
     */
    private static function dispositionFilename(string $header): ?string
    {
        if (preg_match("/filename\\*=utf-8''([^;\\s]+)/i", $header, $m) === 1) {
            $name = rawurldecode($m[1]);
            if (preg_match('//u', $name) === 1) {
                return $name;
            }
        }
        if (preg_match('/filename="((?:[^"\\\\]|\\\\.)+)"/i', $header, $m) === 1) {
            return (string) preg_replace('/\\\\(.)/', '$1', $m[1]);
        }

        return preg_match('/filename=([^";]+)/i', $header, $m) === 1 ? trim($m[1]) : null;
    }

    /**
     * What the envelope says beyond the getters of NotideusException, e.g.
     * `left` and `resets_at` on `wa_allowance_reached`.
     *
     * @return array<string, mixed>
     */
    private static function parseDetails(mixed $error): array
    {
        if (!is_array($error)) {
            return [];
        }

        return array_diff_key(
            $error,
            array_flip(['code', 'message', 'reason', 'fields', 'issues', 'filename', 'index']),
        );
    }

    /**
     * `error.fields` maps a request field to a stable code
     * (`{"conditions[0].operator": "invalid"}`); anything else is ignored.
     *
     * @return array<string, string>
     */
    private static function parseFields(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $fields = [];
        foreach ($raw as $field => $code) {
            if (is_scalar($code)) {
                $fields[(string) $field] = (string) $code;
            }
        }

        return $fields;
    }

    /**
     * `error.issues` lists the failed launch checks of `broadcast_not_ready`.
     *
     * @return list<string>
     */
    private static function parseIssues(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $issues = [];
        foreach ($raw as $issue) {
            if (is_string($issue)) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }
}
