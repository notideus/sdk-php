<?php

declare(strict_types=1);

namespace Notideus\Resources;

use Notideus\Http\ApiClient;

/**
 * Lists are sets of contacts chosen one by one. Reads need the
 * `contacts:read` scope, changes need `contacts:write`.
 */
final class ListsResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Every list of the team (lists are few, so there is no pagination).
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        /** @var array{data: array<int, array<string, mixed>>} $result */
        $result = $this->api->request('GET', '/v1/lists');

        return $result['data'];
    }

    /**
     * Creates an empty list; 409 `list_exists` when the name is taken.
     *
     * @param array{name: string} $params
     * @return array<string, mixed>
     */
    public function create(array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/lists', ['body' => $params]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/lists/' . rawurlencode($id));

        return $result;
    }

    /**
     * Renames the list.
     *
     * @param array{name: string} $params
     * @return array<string, mixed>
     */
    public function update(string $id, array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('PATCH', '/v1/lists/' . rawurlencode($id), ['body' => $params]);

        return $result;
    }

    /**
     * Deletes the list; its contacts are kept.
     */
    public function delete(string $id): void
    {
        $this->api->request('DELETE', '/v1/lists/' . rawurlencode($id));
    }

    /**
     * The list's members, newest first, paginated like `contacts()->list()`.
     *
     * @param array{cursor?: string, limit?: int, status?: string} $params
     * @return array{data: array<int, array<string, mixed>>, next_cursor?: string}
     */
    public function listContacts(string $id, array $params = []): array
    {
        /** @var array{data: array<int, array<string, mixed>>, next_cursor?: string} $result */
        $result = $this->api->request('GET', '/v1/lists/' . rawurlencode($id) . '/contacts', ['query' => $params]);

        return $result;
    }

    /**
     * Adds existing contacts to the list by address (up to 1000). An address
     * with no contact fails alone with `contact_not_found`; adding a member
     * twice is a no-op. Keys are dropped, so the output of array_unique() or
     * array_filter() can be passed as is.
     *
     * @param array<string> $emails
     * @return list<array{index: int, id?: string, error?: array{code: string, message: string}}>
     */
    public function addContacts(string $id, array $emails): array
    {
        /** @var array{data?: mixed} $result */
        $result = $this->api->request('POST', '/v1/lists/' . rawurlencode($id) . '/contacts', [
            'body' => ['emails' => array_values($emails)],
        ]);

        /** @var list<array{index: int, id?: string, error?: array{code: string, message: string}}> */
        return (array) ($result['data'] ?? []);
    }

    /**
     * Takes one contact out of the list; the contact itself is kept.
     */
    public function removeContact(string $id, string $email): void
    {
        $this->api->request('DELETE', '/v1/lists/' . rawurlencode($id) . '/contacts/' . rawurlencode($email));
    }
}
