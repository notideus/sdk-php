<?php

declare(strict_types=1);

namespace Notideus\Resources;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Notideus\Http\ApiClient;

/**
 * Broadcasts are marketing emails sent to any mix of lists, segments and
 * topics. Scopes: `broadcasts:read` (list, get, stats), `broadcasts:write`
 * (create, edit and delete drafts) and `broadcasts:send` (send, schedule,
 * unschedule, cancel, test; edit or delete a scheduled broadcast).
 *
 * Sending or scheduling a broadcast that fails the launch check throws a
 * 422 `broadcast_not_ready` NotideusException whose getIssues() lists the
 * failed checks; a missing subject or `from` is 422 `broadcast_incomplete`
 * with getFields().
 */
final class BroadcastsResource
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Broadcasts, newest first, one page at a time.
     *
     * @param array{cursor?: string, limit?: int, status?: string} $params
     * @return array{data: array<int, array<string, mixed>>, next_cursor?: string}
     */
    public function list(array $params = []): array
    {
        /** @var array{data: array<int, array<string, mixed>>, next_cursor?: string} $result */
        $result = $this->api->request('GET', '/v1/broadcasts', ['query' => $params]);

        return $result;
    }

    /**
     * Creates a draft (which may be incomplete), or a scheduled broadcast when
     * `scheduled_at` (a future RFC 3339 time) is set, which needs
     * `broadcasts:send`. Set either `html` or `template_id`, not both.
     *
     * @param array{
     *     name?: string,
     *     subject?: string,
     *     from?: string,
     *     reply_to?: string,
     *     html?: string,
     *     template_id?: string,
     *     list_ids?: list<string>,
     *     segment_ids?: list<string>,
     *     topic_ids?: list<string>,
     *     track_opens?: bool,
     *     track_clicks?: bool,
     *     scheduled_at?: string
     * } $params
     * @return array<string, mixed>
     */
    public function create(array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/broadcasts', ['body' => $params]);

        return $result;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/broadcasts/' . rawurlencode($id));

        return $result;
    }

    /**
     * Changes only the fields present. A `null` value is sent as JSON null and
     * clears `reply_to`, `html` or `template_id`; `list_ids` / `segment_ids` /
     * `topic_ids` replace the current targets. Use schedule() to change the
     * send time.
     *
     * @param array{
     *     name?: string,
     *     subject?: string,
     *     from?: string,
     *     reply_to?: string|null,
     *     html?: string|null,
     *     template_id?: string|null,
     *     list_ids?: list<string>,
     *     segment_ids?: list<string>,
     *     topic_ids?: list<string>,
     *     track_opens?: bool,
     *     track_clicks?: bool
     * } $params
     * @return array<string, mixed>
     */
    public function update(string $id, array $params): array
    {
        if ($params === []) {
            // Nothing to change; an empty array would also encode as [] where
            // the API expects a JSON object.
            return $this->get($id);
        }
        /** @var array<string, mixed> $result */
        $result = $this->api->request('PATCH', '/v1/broadcasts/' . rawurlencode($id), ['body' => $params]);

        return $result;
    }

    /**
     * Deletes a draft or scheduled broadcast.
     */
    public function delete(string $id): void
    {
        $this->api->request('DELETE', '/v1/broadcasts/' . rawurlencode($id));
    }

    /**
     * Starts sending now (202). Returns the broadcast, now `sending`.
     *
     * @return array<string, mixed>
     */
    public function send(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/broadcasts/' . rawurlencode($id) . '/send');

        return $result;
    }

    /**
     * Schedules a draft, or moves a scheduled broadcast. A DateTimeInterface
     * is sent as RFC 3339 in UTC (`2030-01-15T09:00:00Z`); a string is sent
     * as is.
     *
     * @return array<string, mixed>
     */
    public function schedule(string $id, string|DateTimeInterface $scheduledAt): array
    {
        if ($scheduledAt instanceof DateTimeInterface) {
            $scheduledAt = DateTimeImmutable::createFromInterface($scheduledAt)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/broadcasts/' . rawurlencode($id) . '/schedule', [
            'body' => ['scheduled_at' => $scheduledAt],
        ]);

        return $result;
    }

    /**
     * Puts a scheduled broadcast back to draft; 409 `not_scheduled` otherwise.
     *
     * @return array<string, mixed>
     */
    public function unschedule(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/broadcasts/' . rawurlencode($id) . '/unschedule');

        return $result;
    }

    /**
     * Cancels a draft or scheduled broadcast for good.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('POST', '/v1/broadcasts/' . rawurlencode($id) . '/cancel');

        return $result;
    }

    /**
     * Sends the broadcast to one address or up to 5, with `[Test]` before the
     * subject. Counts toward the daily send limit.
     *
     * @param string|array<string> $to
     */
    public function test(string $id, string|array $to): void
    {
        $this->api->request('POST', '/v1/broadcasts/' . rawurlencode($id) . '/test', [
            'body' => ['to' => is_array($to) ? array_values($to) : $to],
        ]);
    }

    /**
     * Delivery and engagement figures: recipient_count, sent_count,
     * failed_count, total, sent, delivered, bounced, complained, opens,
     * clicks, unsubscribes, open_rate, click_rate, links and daily.
     *
     * @return array<string, mixed>
     */
    public function stats(string $id): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->api->request('GET', '/v1/broadcasts/' . rawurlencode($id) . '/stats');

        return $result;
    }
}
