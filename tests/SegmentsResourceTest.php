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

final class SegmentsResourceTest extends TestCase
{
    private const SEGMENT_ID = '01a2516d-047f-7d2a-b9c7-837d65c2b405';

    private const SEGMENT = '{"id":"01a2516d-047f-7d2a-b9c7-837d65c2b405","name":"Pro customers in France",'
        . '"match":"all","conditions":['
        . '{"field":"properties.plan","operator":"equals","value":"pro"},'
        . '{"field":"properties.country","operator":"equals","value":"FR"}],'
        . '"created_at":"2026-12-07T16:53:48.799767Z","updated_at":"2026-12-07T16:53:48.799767Z"}';

    private const SEGMENT_WITH_COUNTS = '{"id":"01a2516d-047f-7d2a-b9c7-837d65c2b405","name":"Pro customers in France",'
        . '"match":"all","conditions":['
        . '{"field":"properties.plan","operator":"equals","value":"pro"},'
        . '{"field":"properties.country","operator":"equals","value":"FR"}],'
        . '"contact_count":1,"subscribed_count":1,'
        . '"created_at":"2026-12-07T16:53:48.799767Z","updated_at":"2026-12-07T16:53:48.799767Z"}';

    private const CONDITIONS = [
        ['field' => 'properties.plan', 'operator' => 'equals', 'value' => 'pro'],
        ['field' => 'properties.country', 'operator' => 'equals', 'value' => 'FR'],
    ];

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
        $notideus = $this->client([new Response(200, [], '{"data":[' . self::SEGMENT . ']}')], $history);

        $segments = $notideus->segments()->list();

        self::assertCount(1, $segments);
        self::assertSame('Pro customers in France', $segments[0]['name']);
        self::assertArrayNotHasKey('contact_count', $segments[0]);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/segments', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testCreateSendsNameMatchAndConditions(): void
    {
        $history = [];
        $notideus = $this->client([new Response(201, [], self::SEGMENT)], $history);

        $segment = $notideus->segments()->create([
            'name' => 'Pro customers in France',
            'match' => 'all',
            'conditions' => self::CONDITIONS,
        ]);

        self::assertSame(self::SEGMENT_ID, $segment['id']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/segments', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        /** @var array{name: string, match: string, conditions: list<array<string, string>>} $body */
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('Pro customers in France', $body['name']);
        self::assertSame('all', $body['match']);
        self::assertSame(self::CONDITIONS, $body['conditions']);
    }

    public function testCreateConditionWithoutValue(): void
    {
        $history = [];
        $notideus = $this->client([new Response(201, [], self::SEGMENT)], $history);

        $notideus->segments()->create([
            'name' => 'Has a company',
            'conditions' => [['field' => 'properties.company', 'operator' => 'exists']],
        ]);

        self::assertSame(
            '{"name":"Has a company","conditions":[{"field":"properties.company","operator":"exists"}]}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testInvalidSegmentExposesFields(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(400, [], '{"error":{"code":"invalid_segment","fields":{"conditions[0].operator":"invalid"},'
                . '"message":"operator \"starts_with\" is not supported for field \"properties.plan\""}}'),
        ], $history);

        try {
            $notideus->segments()->create([
                'name' => 'Bad',
                'conditions' => [['field' => 'properties.plan', 'operator' => 'starts_with', 'value' => 'p']],
            ]);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('invalid_segment', $e->getErrorCode());
            self::assertSame(400, $e->getStatus());
            self::assertSame(['conditions[0].operator' => 'invalid'], $e->getFields());
            self::assertSame([], $e->getIssues());
        }
    }

    public function testGetIncludesCounts(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::SEGMENT_WITH_COUNTS)], $history);

        $segment = $notideus->segments()->get(self::SEGMENT_ID);

        self::assertSame(1, $segment['contact_count']);
        self::assertSame(1, $segment['subscribed_count']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/segments/' . self::SEGMENT_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testUpdateSendsTheWholeDefinition(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::SEGMENT)], $history);

        $notideus->segments()->update(self::SEGMENT_ID, [
            'name' => 'Pro customers in France or Belgium',
            'match' => 'any',
            'conditions' => [
                ['field' => 'properties.country', 'operator' => 'equals', 'value' => 'FR'],
                ['field' => 'properties.country', 'operator' => 'equals', 'value' => 'BE'],
            ],
        ]);

        self::assertSame('PATCH', $history[0]['request']->getMethod());
        self::assertSame('/v1/segments/' . self::SEGMENT_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame(
            '{"name":"Pro customers in France or Belgium","match":"any","conditions":['
                . '{"field":"properties.country","operator":"equals","value":"FR"},'
                . '{"field":"properties.country","operator":"equals","value":"BE"}]}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testDeleteResolvesNullOn204(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->segments()->delete(self::SEGMENT_ID);

        self::assertSame('DELETE', $history[0]['request']->getMethod());
        self::assertSame('/v1/segments/' . self::SEGMENT_ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testListContactsSerializesQueryAndReturnsPage(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], '{"data":[{"id":"01a2516d-046d-7632-8bc5-8c49933b61dc","email":"jane@example.com",'
                . '"status":"subscribed","properties":{"country":"FR","plan":"pro"},'
                . '"list_ids":["01a2516d-046a-7be3-b03b-f6ebbe35abe8"],"subscribed_topic_ids":[],'
                . '"created_at":"2026-12-07T16:53:48.779675Z","updated_at":"2026-12-07T16:53:48.779675Z"}],'
                . '"next_cursor":"20"}'),
        ], $history);

        $page = $notideus->segments()->listContacts(self::SEGMENT_ID, ['cursor' => '0', 'limit' => 20]);

        self::assertSame('jane@example.com', $page['data'][0]['email']);
        self::assertSame('20', $page['next_cursor']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame(
            '/v1/segments/' . self::SEGMENT_ID . '/contacts',
            $history[0]['request']->getUri()->getPath()
        );
        self::assertSame('cursor=0&limit=20', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }
}
