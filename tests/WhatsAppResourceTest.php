<?php

declare(strict_types=1);

namespace Notideus\Tests;

use DateTimeImmutable;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Notideus\NotideusClient;
use Notideus\NotideusException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WhatsAppResourceTest extends TestCase
{
    private const MESSAGE = '{"id":"wm-1","conversation_id":"wc-1","status":"queued","type":"template",'
        . '"created_at":"2026-12-22T09:14:03.512Z","delivered_at":null,"read_at":null}';
    private const BUSY = '{"error":{"code":"rate_limited","message":"slow"}}';

    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @param list<Response> $responses */
    private function client(array $responses): NotideusClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new NotideusClient('nt_live_k', ['handler' => $stack]);
    }

    private function body(int $call = 0): string
    {
        return (string) $this->history[$call]['request']->getBody();
    }

    public function testSendsATemplateWithTheIdempotencyKeyInItsHeader(): void
    {
        $message = $this->client([new Response(202, [], self::MESSAGE)])->whatsapp()->messages()->send([
            'to' => '+33612345678',
            'name' => 'Jane Doe',
            'template' => [
                'name' => 'order_shipped',
                'language' => 'en',
                'variables' => ['order_number' => '1042'],
                'media' => ['url' => 'https://acme.com/1042.pdf'],
            ],
            'idempotency_key' => 'order-1042-shipped',
        ]);

        self::assertSame('wm-1', $message['id']);
        self::assertSame('queued', $message['status']);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/whatsapp/messages', $request->getUri()->getPath());
        self::assertSame('Bearer nt_live_k', $request->getHeaderLine('Authorization'));
        self::assertSame('order-1042-shipped', $request->getHeaderLine('Idempotency-Key'));
        self::assertJsonStringEqualsJsonString(
            '{"to":"+33612345678","name":"Jane Doe","template":{"name":"order_shipped","language":"en",'
            . '"variables":{"order_number":"1042"},"media":{"url":"https://acme.com/1042.pdf"}}}',
            $this->body(),
        );
    }

    /** @param array<string> $variables */
    #[DataProvider('variables')]
    public function testVariablesAreAlwaysAnObject(array $variables, string $expected): void
    {
        $this->client([new Response(202, [], self::MESSAGE)])->whatsapp()->messages()->send([
            'to' => '+33612345678',
            'template' => ['name' => 'hello', 'variables' => $variables],
        ]);

        self::assertStringContainsString('"variables":' . $expected, $this->body());
    }

    /** @return iterable<string, array{array<string>, string}> */
    public static function variables(): iterable
    {
        yield 'none' => [[], '{}'];
        yield 'numbered blanks' => [['1' => 'Jane', '2' => '1042'], '{"1":"Jane","2":"1042"}'];
    }

    public function testSendsEveryOtherKindAsItIsGiven(): void
    {
        $sent = [
            ['document' => ['url' => 'https://acme.com/1', 'filename' => 'Facture.pdf', 'caption' => 'Voici']],
            [
                'text' => 'Quand ?',
                'image' => ['content' => 'aGVsbG8=', 'content_type' => 'image/png'],
                'buttons' => ['Matin', 'Soir'],
            ],
            ['audio' => ['url' => 'https://acme.com/a.ogg', 'voice' => true], 'reply_to' => 'wm-0'],
            ['location' => ['latitude' => 0, 'longitude' => 9.7, 'name' => 'Boutique']],
            ['contacts' => [['name' => 'Ada', 'phones' => ['+33611111111'], 'company' => 'Acme']]],
        ];
        $messages = $this->client(array_fill(0, count($sent), new Response(202, [], self::MESSAGE)))
            ->whatsapp()->messages();
        foreach ($sent as $i => $params) {
            $params['to'] = '+33612345678';
            $messages->send($params);
            self::assertEquals($params, json_decode($this->body($i), true));
            self::assertFalse($this->history[$i]['request']->hasHeader('Idempotency-Key'));
        }
    }

    public function testRepeatsASendOnlyWithAnIdempotencyKey(): void
    {
        $busy = new Response(429, ['Retry-After' => '0'], self::BUSY);
        $params = ['to' => '+33612345678', 'text' => 'Hi'];

        $this->client([$busy, new Response(202, [], self::MESSAGE)])
            ->whatsapp()->messages()->send($params + ['idempotency_key' => 'k-1']);
        self::assertCount(2, $this->history);
        self::assertSame('k-1', $this->history[1]['request']->getHeaderLine('Idempotency-Key'));

        foreach ([null, '  '] as $key) {
            try {
                $this->client([$busy])->whatsapp()->messages()->send($params + ['idempotency_key' => $key]);
                self::fail('expected an exception');
            } catch (NotideusException $e) {
                self::assertSame('rate_limited', $e->getErrorCode());
                self::assertCount(1, $this->history);
            }
        }
    }

    public function testGetsAMessageWithTheReasonOfAFailure(): void
    {
        $failed = str_replace('"queued"', '"failed"', rtrim(self::MESSAGE, '}'))
            . ',"error":{"code":131026,"message":"This number is not on WhatsApp"}}';
        $message = $this->client([new Response(200, [], $failed)])->whatsapp()->messages()->get('wm/1');

        self::assertSame('failed', $message['status']);
        self::assertSame(131026, $message['error']['code'] ?? null);
        self::assertSame('GET', $this->history[0]['request']->getMethod());
        self::assertSame('/v1/whatsapp/messages/wm%2F1', $this->history[0]['request']->getUri()->getPath());
    }

    public function testReactsAndTakesTheReactionBack(): void
    {
        $messages = $this->client([
            new Response(200, [], '{"id":"wm-1","emoji":"👍"}'),
            new Response(200, [], '{"id":"wm-1","emoji":""}'),
        ])->whatsapp()->messages();

        self::assertSame(['id' => 'wm-1', 'emoji' => '👍'], $messages->react('wm-1', '👍'));
        $messages->react('wm-1', '');
        self::assertSame('POST', $this->history[0]['request']->getMethod());
        self::assertSame('/v1/whatsapp/messages/wm-1/react', $this->history[0]['request']->getUri()->getPath());
        self::assertSame(['emoji' => ''], json_decode($this->body(1), true));
    }

    #[DataProvider('dispositions')]
    public function testDownloadsTheFileOfAMessage(string $disposition, string $filename): void
    {
        $file = $this->client([new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
        ], '%PDF')])->whatsapp()->messages()->file('wm-1');

        self::assertSame(['contents' => '%PDF', 'filename' => $filename, 'content_type' => 'application/pdf'], $file);
        self::assertSame('/v1/whatsapp/messages/wm-1/file', $this->history[0]['request']->getUri()->getPath());
    }

    /** @return iterable<string, array{string, string}> */
    public static function dispositions(): iterable
    {
        yield 'accents' => ["inline; filename*=utf-8''facture%20%C3%A9t%C3%A9.pdf", 'facture été.pdf'];
        yield 'quotes' => ['inline; filename="Invoice 1042.pdf"', 'Invoice 1042.pdf'];
        yield 'escaped quotes' => ['inline; filename="a \"b\"; c.pdf"', 'a "b"; c.pdf'];
        yield 'bare' => ['inline; filename=photo.jpg', 'photo.jpg'];
        yield 'broken encoding' => ["inline; filename*=utf-8''%E9; filename=plain.pdf", 'plain.pdf'];
        yield 'none' => ['inline', 'download'];
    }

    public function testErrorsSayWhenToComeBackAndWhatIsLeft(): void
    {
        try {
            $this->client([
                new Response(409, ['Retry-After' => '5'], '{"error":{"code":"wa_media_pending","message":"soon"}}'),
            ])->whatsapp()->messages()->file('wm-1');
            self::fail('expected an exception');
        } catch (NotideusException $e) {
            self::assertSame('wa_media_pending', $e->getErrorCode());
            self::assertSame(5, $e->getRetryAfter());
            self::assertSame([], $e->getDetails());
        }

        try {
            $this->client([
                new Response(402, [], '{"error":{"code":"wa_allowance_reached","message":"no","left":0,'
                    . '"included":250,"needed":1,"resets_at":"2027-01-01T00:00:00Z"}}'),
            ])->whatsapp()->messages()->send(['to' => '+33612345678', 'text' => 'Hi']);
            self::fail('expected an exception');
        } catch (NotideusException $e) {
            self::assertSame(
                ['left' => 0, 'included' => 250, 'needed' => 1, 'resets_at' => '2027-01-01T00:00:00Z'],
                $e->getDetails(),
            );
        }
    }

    public function testRecordsASale(): void
    {
        $sales = $this->client([
            new Response(201, [], '{"sale":{"id":"ws-1","amount":89.9,"currency":"EUR","reference":"1042","note":"",'
                . '"person_id":"wp-1","campaign_id":null,"sold_at":"2026-12-22T09:38:12Z"},"created":true}'),
            new Response(200, [], '{"sale":null,"created":false}'),
        ])->whatsapp()->sales();

        $result = $sales->record([
            'to' => '+33612345678',
            'amount' => 89.9,
            'currency' => 'EUR',
            'reference' => '1042',
            'sold_at' => new DateTimeImmutable('2026-12-22T10:38:12+01:00'),
            'campaign_id' => '',
        ]);
        self::assertTrue($result['created']);
        self::assertSame('ws-1', $result['sale']['id'] ?? null);
        self::assertSame('/v1/whatsapp/sales', $this->history[0]['request']->getUri()->getPath());
        self::assertJsonStringEqualsJsonString(
            '{"to":"+33612345678","amount":89.9,"currency":"EUR","reference":"1042",'
            . '"sold_at":"2026-12-22T09:38:12Z","campaign_id":""}',
            $this->body(),
        );

        $unknown = $sales->record(['to' => '+33612345678', 'amount' => 5000, 'currency' => 'XOF']);
        self::assertSame(['sale' => null, 'created' => false], $unknown);
    }

    public function testRepeatsASaleOnlyWithAReference(): void
    {
        $busy = new Response(429, ['Retry-After' => '0'], self::BUSY);
        $sale = ['to' => '+33612345678', 'amount' => 5, 'currency' => 'EUR'];

        $this->client([$busy, new Response(200, [], '{"sale":null,"created":false}')])
            ->whatsapp()->sales()->record($sale + ['reference' => '1042']);
        self::assertCount(2, $this->history);

        try {
            $this->client([$busy])->whatsapp()->sales()->record($sale);
            self::fail('expected an exception');
        } catch (NotideusException) {
            self::assertCount(1, $this->history);
        }
    }
}
