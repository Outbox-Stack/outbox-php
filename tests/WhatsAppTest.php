<?php

declare(strict_types=1);

namespace Outbox\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Outbox\Client;
use Outbox\Exception\ApiException;
use Outbox\Exception\OutboxException;
use Outbox\Webhook;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class WhatsAppTest extends TestCase
{
    private const BASE = 'https://mail.example.com';

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    /** @param list<Response|\Throwable> $responses */
    private function client(array $responses, int $maxRetries = 2): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Client(apiKey: 'test-key', baseUrl: self::BASE, maxRetries: $maxRetries, http: new Guzzle(['handler' => $stack]), sleep: static function (int $ms): void {
        });
    }

    private static function json(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($body));
    }

    private function url(int $i): string
    {
        return (string) $this->history[$i]['request']->getUri();
    }

    private function method(int $i): string
    {
        return $this->history[$i]['request']->getMethod();
    }

    private function body(int $i): array
    {
        return json_decode((string) $this->history[$i]['request']->getBody(), true);
    }

    private const TEMPLATE = ['to' => '2348012345678', 'templateName' => 'order_update', 'language' => 'en_US', 'optInConfirmed' => true, 'parameters' => ['Ada', '42']];

    public function testWhatsAppIsMemoised(): void
    {
        $client = $this->client([]);
        self::assertSame($client->whatsapp(), $client->whatsapp());
    }

    public function testSendTemplateGeneratesOneKeyIntoTheBodyAndRetriesWithIt(): void
    {
        $client = $this->client([
            self::json(['error' => 'busy', 'code' => 'unavailable'], 503, ['Retry-After' => '0']),
            self::json(['id' => 'm1', 'status' => 'queued', 'providerId' => 'wamid.1'], 202),
        ]);
        $result = $client->whatsapp()->sendTemplate(self::TEMPLATE + ['phoneNumberId' => '10987654321', 'location' => ['latitude' => 6.5, 'longitude' => 3.4, 'name' => 'Shop']]);
        self::assertSame(['id' => 'm1', 'status' => 'queued', 'providerId' => 'wamid.1'], $result);
        self::assertCount(2, $this->history);
        self::assertSame('POST', $this->method(0));
        self::assertSame(self::BASE . '/v1/whatsapp/messages', $this->url(0));
        $first = $this->body(0);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first['idempotencyKey']);
        self::assertSame($first, $this->body(1));
        self::assertSame(self::TEMPLATE['parameters'], $first['parameters']);
        self::assertSame('10987654321', $first['phoneNumberId']);
        self::assertSame(['latitude' => 6.5, 'longitude' => 3.4, 'name' => 'Shop'], $first['location']);
        self::assertFalse($this->history[0]['request']->hasHeader('Idempotency-Key'));
    }

    public function testCallerKeyIsUsedVerbatimAndReplayHasNoProviderId(): void
    {
        $client = $this->client([self::json(['id' => 'm1', 'status' => 'queued'])]);
        $result = $client->whatsapp()->sendTemplate(self::TEMPLATE, 'order-42-update');
        self::assertSame(['id' => 'm1', 'status' => 'queued'], $result);
        self::assertSame('order-42-update', $this->body(0)['idempotencyKey']);
    }

    public function testKeyLengthIsCheckedBeforeAnyRequest(): void
    {
        $client = $this->client([]);
        foreach (['short', str_repeat('k', 129), '        '] as $bad) {
            try {
                $client->whatsapp()->sendReply(['to' => '2348012345678', 'text' => 'hi'], $bad);
                self::fail('accepted a bad key');
            } catch (OutboxException $e) {
                self::assertStringContainsString('8-128', $e->getMessage());
            }
        }
        self::assertCount(0, $this->history);
    }

    public function testSendReplyWithButtons(): void
    {
        $client = $this->client([self::json(['id' => 'r1', 'status' => 'queued', 'providerId' => 'wamid.2'], 202)]);
        $reply = ['to' => '2348012345678', 'text' => 'Confirm?', 'replyTo' => 'wamid.in', 'footer' => 'Reply now', 'buttons' => [['id' => 'yes', 'title' => 'Yes'], ['id' => 'no', 'title' => 'No']]];
        self::assertSame('r1', $client->whatsapp()->sendReply($reply, 'reply-key-1')['id']);
        self::assertSame('POST', $this->method(0));
        self::assertSame(self::BASE . '/v1/whatsapp/replies', $this->url(0));
        self::assertSame($reply + ['idempotencyKey' => 'reply-key-1'], $this->body(0));
    }

    public function testOptedOutErrorCarriesCodeAndKey(): void
    {
        $client = $this->client([self::json(['error' => 'recipient opted out', 'code' => 'recipient_opted_out'], 403)]);
        try {
            $client->whatsapp()->sendTemplate(self::TEMPLATE, 'order-42-update');
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(403, $e->status());
            self::assertSame('recipient_opted_out', $e->errorCode());
            self::assertSame('order-42-update', $e->idempotencyKey());
        }
        self::assertCount(1, $this->history);
    }

    public function testListMessagesPassesPhoneNumberIdInTheQuery(): void
    {
        $client = $this->client([self::json(['messages' => [['id' => 'm1']]]), self::json(['messages' => null])]);
        self::assertSame([['id' => 'm1']], $client->whatsapp()->listMessages('10987654321'));
        self::assertSame(self::BASE . '/v1/whatsapp/messages?phoneNumberId=10987654321', $this->url(0));
        self::assertSame([], $client->whatsapp()->listMessages());
        self::assertSame(self::BASE . '/v1/whatsapp/messages', $this->url(1));
    }

    public function testConnections(): void
    {
        $connection = ['wabaId' => '1', 'phoneNumberId' => '10987654321', 'displayPhoneNumber' => '+234 801 234 5678'];
        $client = $this->client([self::json(['connections' => [$connection]]), self::json(['connection' => $connection]), self::json(['connection' => null])]);
        self::assertSame([$connection], $client->whatsapp()->listConnections());
        self::assertSame(self::BASE . '/v1/whatsapp/connections', $this->url(0));
        self::assertSame($connection, $client->whatsapp()->getConnection('10987654321'));
        self::assertSame(self::BASE . '/v1/whatsapp/connection?phoneNumberId=10987654321', $this->url(1));
        self::assertNull($client->whatsapp()->getConnection());
        self::assertSame(self::BASE . '/v1/whatsapp/connection', $this->url(2));
    }

    public function testConnectPutsTheInputAndIsRetried(): void
    {
        $client = $this->client([self::json(['error' => 'busy'], 503, ['Retry-After' => '0']), self::json(['ok' => true])]);
        $input = ['wabaId' => '1', 'phoneNumberId' => '10987654321', 'accessToken' => 'EAAG', 'externalRef' => 'cus_9'];
        self::assertSame(['ok' => true], $client->whatsapp()->connect($input));
        self::assertCount(2, $this->history);
        self::assertSame('PUT', $this->method(1));
        self::assertSame(self::BASE . '/v1/whatsapp/connection', $this->url(1));
        self::assertSame($input, $this->body(1));
    }

    public function testDisconnectRejectsNonNumericIdsWithoutARequest(): void
    {
        $client = $this->client([]);
        foreach (['../connections', '1234', '12345/x', '12345?x=1', ''] as $bad) {
            try {
                $client->whatsapp()->disconnect($bad);
                self::fail("accepted $bad");
            } catch (OutboxException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(0, $this->history);
    }

    public function testDisconnectIsNotRetried(): void
    {
        $client = $this->client([self::json(['error' => 'down'], 503, ['Retry-After' => '0'])]);
        try {
            $client->whatsapp()->disconnect('10987654321');
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->status());
        }
        self::assertCount(1, $this->history);
        self::assertSame('DELETE', $this->method(0));
        self::assertSame(self::BASE . '/v1/whatsapp/connections/10987654321', $this->url(0));
    }

    public function testDisconnectReturnsTheResult(): void
    {
        $client = $this->client([self::json(['ok' => true, 'disconnected' => true, 'phoneNumberId' => '10987654321'])]);
        self::assertSame(['ok' => true, 'disconnected' => true, 'phoneNumberId' => '10987654321'], $client->whatsapp()->disconnect('10987654321'));
    }

    public function testCreateOnboardingLink(): void
    {
        $link = ['token' => 't', 'url' => 'https://mail.example.com/whatsapp/connect/t', 'expiresAt' => '2026-12-19T10:00:00Z'];
        $client = $this->client([self::json($link, 201)]);
        self::assertSame($link, $client->whatsapp()->createOnboardingLink(['externalRef' => 'cus_9', 'expiresInMinutes' => 30]));
        self::assertSame('POST', $this->method(0));
        self::assertSame(self::BASE . '/v1/whatsapp/onboarding-links', $this->url(0));
        self::assertSame(['externalRef' => 'cus_9', 'expiresInMinutes' => 30], $this->body(0));
    }

    public function testCreateTemplateIsNotRetried(): void
    {
        $client = $this->client([self::json(['error' => 'down'], 503, ['Retry-After' => '0'])]);
        try {
            $client->whatsapp()->createTemplate(['name' => 'order_update', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'Hi {{1}}'], '10987654321');
            self::fail('expected ApiException');
        } catch (ApiException) {
            self::addToAssertionCount(1);
        }
        self::assertCount(1, $this->history);
        self::assertSame('POST', $this->method(0));
        self::assertSame(self::BASE . '/v1/whatsapp/templates?phoneNumberId=10987654321', $this->url(0));
        self::assertSame(['name' => 'order_update', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'Hi {{1}}'], $this->body(0));
    }

    public function testCreateTemplateReturnsMetaResponse(): void
    {
        $client = $this->client([self::json(['id' => 'tpl1', 'status' => 'PENDING', 'category' => 'UTILITY'], 201)]);
        self::assertSame(['id' => 'tpl1', 'status' => 'PENDING', 'category' => 'UTILITY'], $client->whatsapp()->createTemplate(['name' => 'a', 'language' => 'en', 'category' => 'UTILITY']));
    }

    public function testListTemplatesPageNormalisesTheWireShape(): void
    {
        $client = $this->client([
            self::json(['templates' => [['id' => 't1']], 'nextCursor' => 'cur1']),
            self::json(['templates' => null, 'nextCursor' => '']),
        ]);
        self::assertSame(['templates' => [['id' => 't1']], 'next' => 'cur1'], $client->whatsapp()->listTemplatesPage('10987654321', 'cur0'));
        self::assertSame(self::BASE . '/v1/whatsapp/templates?phoneNumberId=10987654321&after=cur0', $this->url(0));
        self::assertSame(['templates' => [], 'next' => null], $client->whatsapp()->listTemplatesPage());
        self::assertSame(self::BASE . '/v1/whatsapp/templates', $this->url(1));
    }

    public function testListTemplatesReturnsTheFirstPage(): void
    {
        $client = $this->client([self::json(['templates' => [['id' => 't1'], ['id' => 't2']], 'nextCursor' => 'more'])]);
        self::assertSame([['id' => 't1'], ['id' => 't2']], $client->whatsapp()->listTemplates());
        self::assertCount(1, $this->history);
    }

    public function testIterateTemplatesWalksEveryPage(): void
    {
        $client = $this->client([
            self::json(['templates' => [['id' => 't1']], 'nextCursor' => 'cur1']),
            self::json(['templates' => [['id' => 't2']], 'nextCursor' => '']),
        ]);
        $ids = [];
        foreach ($client->whatsapp()->iterateTemplates('10987654321') as $template) {
            $ids[] = $template['id'];
        }
        self::assertSame(['t1', 't2'], $ids);
        self::assertSame(self::BASE . '/v1/whatsapp/templates?phoneNumberId=10987654321', $this->url(0));
        self::assertSame(self::BASE . '/v1/whatsapp/templates?phoneNumberId=10987654321&after=cur1', $this->url(1));
    }

    public function testVerifyWebhookReturnsAWhatsAppEvent(): void
    {
        $secret = 'whsec_b3V0Ym94LXNoYXJlZC10ZXN0LXZlY3Rvci1rZXktMzI=';
        $body = '{"type":"whatsapp.message.received","created_at":"2026-12-19T10:00:00Z","data":{"message_id":"wamid.in","from":"2348012345678","profile_name":"Ada","type":"text","text":"hello","reply_id":"","timestamp":"1791300000","phone_number_id":"10987654321","waba_id":"1","external_ref":"cus_9"}}';
        $signature = base64_encode(hash_hmac('sha256', 'msg_9.1791300000.' . $body, (string) base64_decode(substr($secret, 6), true), true));
        $event = Webhook::verify($body, ['webhook-id' => 'msg_9', 'webhook-timestamp' => '1791300000', 'webhook-signature' => 'v1,' . $signature], $secret, now: 1791300060);
        self::assertSame('whatsapp.message.received', $event['type']);
        self::assertSame(['hello', 'cus_9', '10987654321'], [$event['data']['text'], $event['data']['external_ref'], $event['data']['phone_number_id']]);
    }
}
