<?php

declare(strict_types=1);

namespace Notideus\Resources;

use Notideus\Http\ApiClient;

final class ContactsResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * @param array{cursor?: string, limit?: int, email?: string, status?: string} $params
     * @return array<string, mixed>
     */
    public function list(array $params = []): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/contacts', ['query' => $params]);

        return $result;
    }

    /**
     * Creates a subscribed contact. `list_ids` adds it to those lists (400
     * `list_not_found` when one is not the team's).
     *
     * @param array{
     *     email: string,
     *     properties?: array<string, string>,
     *     list_ids?: list<string>,
     *     topic_ids?: list<string>
     * } $params
     * @return array<string, mixed> the contact, with its `list_ids` and `subscribed_topic_ids`
     */
    public function create(array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/contacts', ['body' => $params]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function get(string $email): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/contacts/' . rawurlencode($email));

        return $result;
    }

    /**
     * Only the fields present change. `properties` replaces the whole map;
     * `list_ids` replaces the contact's lists (`[]` removes it from all of
     * them); `topic_ids` replaces the subscribed topics.
     *
     * @param array{
     *     properties?: array<string, string>,
     *     list_ids?: list<string>,
     *     topic_ids?: list<string>
     * } $params
     * @return array<string, mixed>
     */
    public function update(string $email, array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('PATCH', '/v1/contacts/' . rawurlencode($email), ['body' => $params]);

        return $result;
    }

    public function delete(string $email): void
    {
        $this->api->request('DELETE', '/v1/contacts/' . rawurlencode($email));
    }

    /**
     * Upserts up to 1000 contacts. Existing contacts keep their status;
     * `list_ids` only adds memberships (a bulk upsert never takes a contact
     * out of a list), and an item naming another team's list fails alone
     * with `list_not_found`.
     *
     * @param list<array{email: string, properties?: array<string, string>, list_ids?: list<string>}> $contacts
     * @return list<array{index: int, id?: string, error?: array{code: string, message: string}}>
     */
    public function bulk(array $contacts): array
    {
        /** @var array{data?: mixed} $result */
        $result = $this->api->request('POST', '/v1/contacts/bulk', ['body' => ['contacts' => $contacts]]);

        /** @var list<array{index: int, id?: string, error?: array{code: string, message: string}}> */
        return (array) ($result['data'] ?? []);
    }

    /** @return array<string, mixed> */
    public function unsubscribe(string $email): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/contacts/' . rawurlencode($email) . '/unsubscribe');

        return $result;
    }

    /** @return array<string, mixed> */
    public function resubscribe(string $email): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/contacts/' . rawurlencode($email) . '/resubscribe');

        return $result;
    }
}
