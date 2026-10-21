<?php

declare(strict_types=1);

namespace Outbox\Tests;

use Outbox\Exception\WebhookVerificationException;
use Outbox\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    // Shared vector: the Go signer and the JS verifier are tested against the same values.
    private const SECRET = 'whsec_b3V0Ym94LXNoYXJlZC10ZXN0LXZlY3Rvci1rZXktMzI=';
    private const BODY = '{"type":"message.delivered","created_at":"2026-10-06T16:00:00Z","data":{"message_id":"11111111-1111-4111-8111-111111111111","to":"ada@example.com","metadata":{"order_id":"42"}}}';
    private const HEADERS = ['Webhook-Id' => 'msg_2Lrf8Kq', 'webhook-timestamp' => ['1791300000'], 'webhook-signature' => 'v0,bogus v1,MCdWC/xo85YYQTUvU1t7W9dodNDOfd581ZfFQByu58U='];
    private const NOW = 1791300060;

    public function testAcceptsTheSharedVector(): void
    {
        $event = Webhook::verify(self::BODY, self::HEADERS, self::SECRET, now: self::NOW);
        self::assertSame('message.delivered', $event['type']);
        self::assertSame('42', $event['data']['metadata']['order_id']);
    }

    public function testDeferredEventKeepsTheBounceDetail(): void
    {
        $body = '{"type":"message.deferred","created_at":"2026-10-08T10:00:00Z","data":{"to":"ada@example.com","bounce_type":"soft","reason":"soft_bounce","soft_bounce_count":2,"suppressed":false,"test":true}}';
        $key = base64_decode(substr(self::SECRET, 6), true);
        $signature = base64_encode(hash_hmac('sha256', 'msg_3.1791300000.' . $body, (string) $key, true));
        $event = Webhook::verify($body, ['webhook-id' => 'msg_3', 'webhook-timestamp' => '1791300000', 'webhook-signature' => 'v1,' . $signature], self::SECRET, now: self::NOW);
        self::assertSame('message.deferred', $event['type']);
        self::assertSame(['soft', 'soft_bounce', 2, false, true], [$event['data']['bounce_type'], $event['data']['reason'], $event['data']['soft_bounce_count'], $event['data']['suppressed'], $event['data']['test']]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, int}> */
    public static function rejected(): iterable
    {
        yield 'tampered body' => [str_replace('42', '43', self::BODY), self::HEADERS, self::SECRET, self::NOW];
        yield 'stale timestamp' => [self::BODY, self::HEADERS, self::SECRET, self::NOW + 600];
        yield 'wrong secret' => [self::BODY, self::HEADERS, 'whsec_' . base64_encode('another-secret-another-secret!!'), self::NOW];
        yield 'missing headers' => [self::BODY, ['webhook-id' => 'x'], self::SECRET, self::NOW];
        yield 'non-numeric timestamp' => [self::BODY, ['webhook-timestamp' => '1e9'] + self::HEADERS, self::SECRET, self::NOW];
    }

    /** @param array<string, mixed> $headers */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejected')]
    public function testRejects(string $body, array $headers, string $secret, int $now): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify($body, $headers, $secret, now: $now);
    }
}
