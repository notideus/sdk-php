<?php

declare(strict_types=1);

namespace Notideus\Tests;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Notideus\NotideusClient;
use Notideus\NotideusException;
use PHPUnit\Framework\TestCase;

final class BroadcastsResourceTest extends TestCase
{
    private const ID = '01a2516d-0486-778f-b746-bd19d4830f2b';
    private const LIST_ID = '01a2516d-046a-7be3-b03b-f6ebbe35abe8';
    private const SEGMENT_ID = '01a2516d-047f-7d2a-b9c7-837d65c2b405';

    private const BROADCAST = '{"id":"01a2516d-0486-778f-b746-bd19d4830f2b","name":"December newsletter",'
        . '"subject":"What\'s new in December","from":"Acme <news@acme.com>","reply_to":"support@acme.com",'
        . '"html":"<p>Hello {{first_name}}</p><p><a href=\"{{unsubscribe_url}}\">Unsubscribe</a></p>",'
        . '"template_id":null,"list_ids":["01a2516d-046a-7be3-b03b-f6ebbe35abe8"],'
        . '"segment_ids":["01a2516d-047f-7d2a-b9c7-837d65c2b405"],"topic_ids":[],"status":"draft",'
        . '"scheduled_at":null,"track_opens":true,"track_clicks":true,"recipient_count":0,"sent_count":0,'
        . '"failed_count":0,"created_at":"2026-12-07T16:53:48.806326Z","updated_at":"2026-12-07T16:53:48.806326Z"}';

    private const HTML = '<p>Hello {{first_name}}</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>';

    /** @param list<Response> $responses */
    private function client(array $responses, array &$history): NotideusClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new NotideusClient('k', ['handler' => $stack]);
    }

    private static function withStatus(string $status, string $scheduledAt = 'null'): string
    {
        return str_replace(
            ['"status":"draft"', '"scheduled_at":null'],
            ['"status":"' . $status . '"', '"scheduled_at":' . $scheduledAt],
            self::BROADCAST
        );
    }

    public function testListSerializesFiltersAndReturnsPage(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], '{"data":[' . self::BROADCAST . '],"next_cursor":"20"}'),
        ], $history);

        $page = $notideus->broadcasts()->list(['cursor' => '0', 'limit' => 20, 'status' => 'draft']);

        self::assertCount(1, $page['data']);
        self::assertSame(self::ID, $page['data'][0]['id']);
        self::assertSame('20', $page['next_cursor']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts', $history[0]['request']->getUri()->getPath());
        self::assertSame('cursor=0&limit=20&status=draft', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testCreate(): void
    {
        $history = [];
        $notideus = $this->client([new Response(201, [], self::BROADCAST)], $history);

        $params = [
            'name' => 'December newsletter',
            'subject' => "What's new in December",
            'from' => 'Acme <news@acme.com>',
            'reply_to' => 'support@acme.com',
            'html' => self::HTML,
            'list_ids' => [self::LIST_ID],
            'segment_ids' => [self::SEGMENT_ID],
            'track_clicks' => false,
        ];
        $broadcast = $notideus->broadcasts()->create($params);

        self::assertSame('draft', $broadcast['status']);
        self::assertSame(self::HTML, $broadcast['html']);
        self::assertNull($broadcast['template_id']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame($params, json_decode((string) $history[0]['request']->getBody(), true));
    }

    public function testGet(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::BROADCAST)], $history);

        $broadcast = $notideus->broadcasts()->get(self::ID);

        self::assertSame('December newsletter', $broadcast['name']);
        self::assertSame([self::LIST_ID], $broadcast['list_ids']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testUpdateSendsOnlyTheGivenFields(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::BROADCAST)], $history);

        $notideus->broadcasts()->update(self::ID, [
            'subject' => "What's new in December 🎄",
            'segment_ids' => [],
        ]);

        self::assertSame('PATCH', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame(
            ['subject' => "What's new in December 🎄", 'segment_ids' => []],
            json_decode((string) $history[0]['request']->getBody(), true)
        );
    }

    public function testUpdateSendsNullToClearFields(): void
    {
        $history = [];
        $cleared = str_replace('"reply_to":"support@acme.com"', '"reply_to":null', self::BROADCAST);
        $notideus = $this->client([new Response(200, [], $cleared)], $history);

        $broadcast = $notideus->broadcasts()->update(self::ID, [
            'reply_to' => null,
            'html' => null,
            'template_id' => null,
        ]);

        self::assertNull($broadcast['reply_to']);
        self::assertSame(
            '{"reply_to":null,"html":null,"template_id":null}',
            (string) $history[0]['request']->getBody()
        );
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertArrayHasKey('reply_to', $body);
        self::assertArrayHasKey('html', $body);
        self::assertArrayHasKey('template_id', $body);
        self::assertNull($body['reply_to']);
    }

    public function testEmptyUpdateReadsTheBroadcast(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::BROADCAST)], $history);

        $broadcast = $notideus->broadcasts()->update(self::ID, []);

        self::assertSame('December newsletter', $broadcast['name']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID, $history[0]['request']->getUri()->getPath());
    }

    public function testDeleteResolvesNullOn204(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->broadcasts()->delete(self::ID);

        self::assertSame('DELETE', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID, $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testSendReturnsTheBroadcastOn202(): void
    {
        $history = [];
        $notideus = $this->client([new Response(202, [], self::withStatus('sending'))], $history);

        $broadcast = $notideus->broadcasts()->send(self::ID);

        self::assertSame('sending', $broadcast['status']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/send', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testSendNotReadyExposesIssues(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(422, [], '{"error":{"code":"broadcast_not_ready","issues":["no_audience",'
                . '"missing_unsubscribe_link"],"message":"the broadcast cannot be sent yet: no_audience, '
                . 'missing_unsubscribe_link"}}'),
        ], $history);

        try {
            $notideus->broadcasts()->send(self::ID);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('broadcast_not_ready', $e->getErrorCode());
            self::assertSame(422, $e->getStatus());
            self::assertSame(['no_audience', 'missing_unsubscribe_link'], $e->getIssues());
            self::assertSame([], $e->getFields());
        }
    }

    public function testSendIncompleteExposesFields(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(422, [], '{"error":{"code":"broadcast_incomplete","message":"subject and from are required",'
                . '"fields":{"subject":"required","from":"required"}}}'),
        ], $history);

        try {
            $notideus->broadcasts()->send(self::ID);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('broadcast_incomplete', $e->getErrorCode());
            self::assertSame(['subject' => 'required', 'from' => 'required'], $e->getFields());
            self::assertSame([], $e->getIssues());
        }
    }

    public function testScheduleSendsStringAsIs(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], self::withStatus('scheduled', '"2030-01-15T09:00:00Z"')),
        ], $history);

        $broadcast = $notideus->broadcasts()->schedule(self::ID, '2030-01-15T10:00:00+01:00');

        self::assertSame('scheduled', $broadcast['status']);
        self::assertSame('2030-01-15T09:00:00Z', $broadcast['scheduled_at']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/schedule', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame(
            '{"scheduled_at":"2030-01-15T10:00:00+01:00"}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testScheduleFormatsDateTimeAsRfc3339Utc(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], self::withStatus('scheduled', '"2030-01-15T09:00:00Z"')),
        ], $history);

        $notideus->broadcasts()->schedule(
            self::ID,
            new DateTimeImmutable('2030-01-15 10:00:00', new DateTimeZone('Europe/Paris'))
        );

        self::assertSame('/v1/broadcasts/' . self::ID . '/schedule', $history[0]['request']->getUri()->getPath());
        self::assertSame('{"scheduled_at":"2030-01-15T09:00:00Z"}', (string) $history[0]['request']->getBody());
    }

    public function testScheduleDoesNotMutateAMutableDateTime(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], self::withStatus('scheduled', '"2030-07-01T16:30:45Z"')),
        ], $history);
        $at = new DateTime('2030-07-01 12:30:45.123456', new DateTimeZone('America/New_York'));

        $notideus->broadcasts()->schedule(self::ID, $at);

        self::assertSame('{"scheduled_at":"2030-07-01T16:30:45Z"}', (string) $history[0]['request']->getBody());
        self::assertSame('America/New_York', $at->getTimezone()->getName());
        self::assertSame('2030-07-01 12:30:45', $at->format('Y-m-d H:i:s'));
    }

    public function testUnschedule(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::BROADCAST)], $history);

        $broadcast = $notideus->broadcasts()->unschedule(self::ID);

        self::assertSame('draft', $broadcast['status']);
        self::assertNull($broadcast['scheduled_at']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/unschedule', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testUnscheduleNotScheduled(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(409, [], '{"error":{"code":"not_scheduled","message":"broadcast is not scheduled"}}'),
        ], $history);

        try {
            $notideus->broadcasts()->unschedule(self::ID);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('not_scheduled', $e->getErrorCode());
            self::assertSame(409, $e->getStatus());
        }
    }

    public function testCancel(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::withStatus('cancelled'))], $history);

        $broadcast = $notideus->broadcasts()->cancel(self::ID);

        self::assertSame('cancelled', $broadcast['status']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/cancel', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testTestWithOneAddress(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->broadcasts()->test(self::ID, 'you@acme.com');

        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/test', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('{"to":"you@acme.com"}', (string) $history[0]['request']->getBody());
    }

    public function testTestWithSeveralAddresses(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->broadcasts()->test(self::ID, ['marketing@acme.com', 'ceo@acme.com']);

        self::assertSame('/v1/broadcasts/' . self::ID . '/test', $history[0]['request']->getUri()->getPath());
        self::assertSame('{"to":["marketing@acme.com","ceo@acme.com"]}', (string) $history[0]['request']->getBody());
    }

    public function testTestSendsAJsonArrayForNonListInput(): void
    {
        $history = [];
        $notideus = $this->client([new Response(204)], $history);

        $notideus->broadcasts()->test(self::ID, [3 => 'marketing@acme.com', 7 => 'ceo@acme.com']);

        self::assertSame('{"to":["marketing@acme.com","ceo@acme.com"]}', (string) $history[0]['request']->getBody());
    }

    public function testStats(): void
    {
        $history = [];
        $notideus = $this->client([
            new Response(200, [], '{"recipient_count":1250,"sent_count":1250,"failed_count":0,"total":1250,'
                . '"sent":1250,"delivered":1238,"bounced":12,"complained":1,"opens":512,"clicks":97,'
                . '"unsubscribes":4,"open_rate":0.4136,"click_rate":0.0784,'
                . '"links":[{"url":"https://acme.com/december","clicks":81}],'
                . '"daily":[{"day":"2026-12-08T00:00:00Z","opens":431,"clicks":85}]}'),
        ], $history);

        $stats = $notideus->broadcasts()->stats(self::ID);

        self::assertSame(1238, $stats['delivered']);
        self::assertSame(0.4136, $stats['open_rate']);
        self::assertSame([['url' => 'https://acme.com/december', 'clicks' => 81]], $stats['links']);
        self::assertSame('GET', $history[0]['request']->getMethod());
        self::assertSame('/v1/broadcasts/' . self::ID . '/stats', $history[0]['request']->getUri()->getPath());
        self::assertSame('', $history[0]['request']->getUri()->getQuery());
        self::assertSame('', (string) $history[0]['request']->getBody());
    }

    public function testIdIsUrlEncoded(): void
    {
        $history = [];
        $notideus = $this->client([new Response(200, [], self::BROADCAST)], $history);

        $notideus->broadcasts()->send('a/b');

        self::assertSame('/v1/broadcasts/a%2Fb/send', $history[0]['request']->getUri()->getPath());
    }
}
