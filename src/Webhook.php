<?php

declare(strict_types=1);

namespace Outbox;

use Outbox\Exception\WebhookVerificationException;

/**
 * Verifies Standard Webhooks signatures on Outbox Stack webhooks. Email and WhatsApp events use the same scheme.
 *
 * @phpstan-type EmailReceived array{type: 'email.received', created_at: string, data: array{inbound_id: string, received_at: string, from: array{address: string, name: string}, to: list<string>, cc: list<string>, reply_to: list<string>, subject: string, text: string, html: string, headers: list<array{name: string, value: string}>, header_message_id: string, in_reply_to: string, references: list<string>, auto_reply: array{detected: bool, reason?: 'auto_submitted'|'x_autoreply'|'ms_auto_response'|'precedence'|'bounce'|'mailing_list'}, verdicts: array{spam: ?string, virus: ?string, spf: ?string, dkim: ?string, dmarc: ?string}, attachments: list<array{filename: string, content_type: string, size: int}>, truncated: bool}}
 * @phpstan-type WhatsAppReceived array{type: 'whatsapp.message.received', created_at: string, data: array{message_id: string, from: string, profile_name: string, type: string, text: string, reply_id: string, timestamp: string, phone_number_id: string, waba_id: string, external_ref?: string, interactive_type?: 'button_reply'|'list_reply', interactive_id?: string, interactive_description?: string, media_id?: string, mime_type?: string, caption?: string, filename?: string}}
 * @phpstan-type WhatsAppStatus array{type: 'whatsapp.message.status', created_at: string, data: array{message_id: string, status: 'sent'|'delivered'|'read'|'failed', error_code: string, waba_id: string, phone_number_id: string, recipient: string, timestamp: string, external_ref?: string}}
 * @phpstan-type WhatsAppEcho array{type: 'whatsapp.message.echo', created_at: string, data: array{message_id: string, from: string, to: string, type: string, text: string, timestamp: string, phone_number_id: string, waba_id: string, external_ref?: string, media_id?: string, mime_type?: string, caption?: string, filename?: string}}
 * @phpstan-type WhatsAppConnectionCreated array{type: 'whatsapp.connection.created', created_at: string, data: array{waba_id: string, phone_number_id: string, display_phone_number: string, external_ref: string, label: string, coexistence: bool}}
 * @phpstan-type WhatsAppConnectionDeleted array{type: 'whatsapp.connection.deleted', created_at: string, data: array{waba_id: string, phone_number_id: string, external_ref: string}}
 */
final class Webhook
{
    /**
     * Returns the decoded event, or throws WebhookVerificationException.
     * Pass the raw request body exactly as received, not re-encoded JSON.
     *
     * message.bounced is a final hard bounce. message.deferred is a soft bounce or delivery delay and is
     * not final: `data.bounce_type` is "soft" for a soft bounce and null for a delay. message.suppressed was
     * never sent: `data.reason` is a suppression reason or "known_dead_address", and `data.description` says
     * why in plain words. Message events may also carry `bounce_subtype`, `diagnostic`, `reason`,
     * `soft_bounce_count`, `suppressed` and, on test API keys, `test`.
     *
     * email.received is mail that arrived on one of your receiving hostnames. `to` holds only the recipients on
     * that hostname; `text` and `html` are cut at 256 KB (`truncated`), and `html` is unsanitized. `auto_reply.detected`
     * marks auto-replies and bounces. Attachments are metadata only.
     *
     * WhatsApp events: whatsapp.message.received (someone messaged a connected number; `reply_id` is "" when
     * they didn't reply to a message), whatsapp.message.status (`message_id` matches the send result's
     * `providerId`; `error_code` is "" when none), whatsapp.message.echo (the business replied from the
     * WhatsApp Business app on a coexistence number), whatsapp.connection.created and
     * whatsapp.connection.deleted. Switch on `type` to know which `data` shape you have.
     *
     * @param array<string, string|string[]> $headers
     * @return EmailReceived|WhatsAppReceived|WhatsAppStatus|WhatsAppEcho|WhatsAppConnectionCreated|WhatsAppConnectionDeleted|array{type: string, created_at: string, data: array<string, mixed>}
     */
    public static function verify(string $payload, array $headers, string $secret, int $toleranceSeconds = 300, ?int $now = null): array
    {
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = self::header($headers, 'webhook-signature');
        if ($id === null || $timestamp === null || $signatures === null) {
            throw new WebhookVerificationException('Missing webhook-id, webhook-timestamp or webhook-signature header');
        }
        if (!ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            throw new WebhookVerificationException('Webhook timestamp is outside the allowed tolerance');
        }
        $key = base64_decode(preg_replace('/^whsec_/', '', $secret) ?? '', true);
        if ($key === false || $key === '') {
            throw new WebhookVerificationException('Webhook secret is not valid base64');
        }
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $payload, $key, true));
        foreach (explode(' ', $signatures) as $candidate) {
            $parts = explode(',', $candidate, 2);
            if (count($parts) === 2 && $parts[0] === 'v1' && hash_equals($expected, $parts[1])) {
                $event = json_decode($payload, true);
                if (!is_array($event)) {
                    throw new WebhookVerificationException('Webhook body is not a JSON object');
                }
                /** @var EmailReceived|WhatsAppReceived|WhatsAppStatus|WhatsAppEcho|WhatsAppConnectionCreated|WhatsAppConnectionDeleted|array{type: string, created_at: string, data: array<string, mixed>} $event */
                return $event;
            }
        }
        throw new WebhookVerificationException('No matching webhook signature');
    }

    /** @param array<string, string|string[]> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;
                return $value === null || $value === '' ? null : (string) $value;
            }
        }
        return null;
    }
}
