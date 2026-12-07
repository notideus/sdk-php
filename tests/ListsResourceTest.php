<?php

declare(strict_types=1);

namespace Notideus\Tests;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Notideus\NotideusClient;
use Notideus\NotideusException;
use PHPUnit\Framework\TestCase;

final class ListsResourceTest extends TestCase
{
    private const LIST_ID = '01a2516d-046a-7be3-b03b-f6ebbe35abe8';

    private const LIST = '{"id":"01a2516d-046a-7be3-b03b-f6ebbe35abe8","name":"Beta testers","contact_count":2,'
        . '"created_at":"2026-12-07T16:53:48.778721Z"}';

    private const CONTACT = '{"id":"01a2516d-0473-717b-a5f8-e0c60a3b145b","email":"john@example.com",'
        . '"status":"subscribed","properties":{"country":"FR","plan":"free"},'
        . '"list_ids":["01a2516d-046a-7be3-b03b-f6ebbe35abe8"],"subscribed_topic_ids":[],'
        . '"created_at":"2026-12-07T16:53:48.786866Z","updated_at":"2026-12-07T16:53:48.786866Z"}';

    /** @param list<Response> $responses */
    private function client(array $responses, array &$history): NotideusClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new NotideusClient('k', ['handler' => $stack]);
    }

    public function testListUnwrapsData(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], '{"data":[' . self::LIST . ']}')], $history);

        $lists = $notideus->lists()->list();

        self::assertCount(1, $lists);
        self::assertSame('Beta testers', $lists[0]['name']);
        self::assertSame(2, $lists[0]['contact_count']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testCreate(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(201, [], str_replace('"contact_count":2', '"contact_count":0', self::LIST)),
        ], $history);

        $list = $notideus->lists()->create(['name' => 'Beta testers']);

        self::assertSame(self::LIST_ID, $list['id']);
        self::assertSame(0, $list['contact_count']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('{"name":"Beta testers"}', (string) $history[0]['request']->getBody());
    }

    public function testCreateDuplicateNameThrowsListExists(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(409, [], '{"error":{"code":"list_exists","message":"a list with this name already exists"}}'),
        ], $history);

        try {
            $notideus->lists()->create(['name' => 'Beta testers']);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('list_exists', $e->getErrorCode());
            self::assertSame(409, $e->getStatus());
        }
    }

    public function testGet(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::LIST)], $history);

        $list = $notideus->lists()->get(self::LIST_ID);

        self::assertSame('Beta testers', $list['name']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists/' . self::LIST_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testUpdate(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], str_replace('Beta testers', 'Early access', self::LIST)),
        ], $history);

        $list = $notideus->lists()->update(self::LIST_ID, ['name' => 'Early access']);

        self::assertSame('Early access', $list['name']);
        self::assertSame('PATCH', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists/' . self::LIST_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('{"name":"Early access"}', (string) $history[0]['request']->getBody());
    }

    public function testDeleteResolvesNullOn204(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->lists()->delete(self::LIST_ID);

        self::assertSame('DELETE', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists/' . self::LIST_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testListContactsSerializesQueryAndReturnsPage(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], '{"data":[' . self::CONTACT . '],"next_cursor":"1"}'),
        ], $history);

        $page = $notideus->lists()->listContacts(self::LIST_ID, [
            'cursor' => '0', 'limit' => 1, 'status' => 'subscribed',
        ]);

        self::assertCount(1, $page['data']);
        self::assertSame('john@example.com', $page['data'][0]['email']);
        self::assertSame([self::LIST_ID], $page['data'][0]['list_ids']);
        self::assertSame('1', $page['next_cursor']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists/' . self::LIST_ID . '/contacts', $history[0]['request']->getUri()->getPath());
        self::assertSame('cursor=0&limit=1&status=subscribed', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testListContactsWithoutParamsSendsNoQuery(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], '{"data":[]}')], $history);

        $page = $notideus->lists()->listContacts(self::LIST_ID);

        self::assertSame([], $page['data']);
        self::assertArrayNotHasKey('next_cursor', $page);
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
    }

    public function testAddContactsReturnsPerItemResults(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], '{"data":[{"index":0,"id":"01a2516d-0473-717b-a5f8-e0c60a3b145b"},'
                . '{"index":1,"error":{"code":"contact_not_found","message":"contact not found"}}]}'),
        ], $history);

        $results = $notideus->lists()->addContacts(self::LIST_ID, ['john@example.com', 'nobody@example.com']);

        self::assertSame(0, $results[0]['index']);
        self::assertSame('01a2516d-0473-717b-a5f8-e0c60a3b145b', $results[0]['id']);
        self::assertSame(1, $results[1]['index']);
        self::assertSame('contact_not_found', $results[1]['error']['code']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/lists/' . self::LIST_ID . '/contacts', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame(
            '{"emails":["john@example.com","nobody@example.com"]}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testAddContactsSendsAJsonArrayForNonListInput(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], '{"data":[]}')], $history);

        // array_unique() keeps the original keys: [0 => …, 2 => …].
        $notideus->lists()->addContacts(self::LIST_ID, array_unique([
            'john@example.com', 'john@example.com', 'jane@example.com',
        ]));

        self::assertSame(
            '{"emails":["john@example.com","jane@example.com"]}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testRemoveContactUrlEncodesEmail(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->lists()->removeContact(self::LIST_ID, 'john+news@example.com');

        self::assertSame('DELETE', $history[0]['request']->getMethod());
        self::assertSame(
            '/v1/lists/' . self::LIST_ID . '/contacts/john%2Bnews%40example.com',
            $history[0]['request']->getUri()->getPath()
        );
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testListIdIsUrlEncoded(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::LIST)], $history);

        $notideus->lists()->get('a/b');

        self::assertSame('/v1/lists/a%2Fb', $history[0]['request']->getUri()->getPath());
    }
}
