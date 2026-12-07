<?php

declare(strict_types=1);

namespace Notideus\Resources;

use Notideus\Http\ApiClient;

/**
 * Segments are audiences defined by rules on contact data, evaluated live.
 * Reads need the `contacts:read` scope, changes need `contacts:write`.
 */
final class SegmentsResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Every segment of the team, newest first, without counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        /** @var array{data: array<int, array<string, mixed>>} $result */
        $result = $this->api->request('GET', '/v1/segments');

        return $result['data'];
    }

    /**
     * `match` is `all` (default) or `any`; 1 to 20 conditions. `value` is
     * always a string and is omitted for `exists` / `not_exists`.
     *
     * @param array{
     *     name: string,
     *     match?: string,
     *     conditions: list<array{field: string, operator: string, value?: string}>
     * } $params
     * @return array<string, mixed>
     */
    public function create(array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/segments', ['body' => $params]);

        return $result;
    }

    /**
     * The segment with `contact_count` and `subscribed_count`, counted now.
     *
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/segments/' . rawurlencode($id));

        return $result;
    }

    /**
     * Replaces the whole definition: send `name`, `match` and `conditions`
     * as for a create.
     *
     * @param array{
     *     name: string,
     *     match?: string,
     *     conditions: list<array{field: string, operator: string, value?: string}>
     * } $params
     * @return array<string, mixed>
     */
    public function update(string $id, array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('PATCH', '/v1/segments/' . rawurlencode($id), ['body' => $params]);

        return $result;
    }

    /**
     * Deletes the segment and removes it from every draft or scheduled
     * broadcast; contacts are untouched.
     */
    public function delete(string $id): void
    {
        $this->api->request('DELETE', '/v1/segments/' . rawurlencode($id));
    }

    /**
     * The contacts matching now, in any status, newest first.
     *
     * @param array{cursor?: string, limit?: int} $params
     * @return array{data: array<int, array<string, mixed>>, next_cursor?: string}
     */
    public function listContacts(string $id, array $params = []): array
    {
        /** @var array{data: array<int, array<string, mixed>>, next_cursor?: string} $result */
        $result = $this->api->request('GET', '/v1/segments/' . rawurlencode($id) . '/contacts', ['query' => $params]);

        return $result;
    }
}
