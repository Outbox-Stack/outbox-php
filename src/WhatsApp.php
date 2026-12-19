<?php

declare(strict_types=1);

namespace Outbox;

use Outbox\Exception\OutboxException;

/**
 * WhatsApp sending and number management, reached through Client::whatsapp().
 *
 * `phoneNumberId` picks which connected number to use. Leave it out when only one number is connected;
 * with several the API answers 400 "multiple WhatsApp numbers connected; specify phoneNumberId".
 *
 * Sends carry an idempotency key in the request body (generated when you don't pass one), so a retry
 * never sends twice. disconnect() and createTemplate() are not retried automatically.
 *
 * @phpstan-type PhoneNumberId string
 * @phpstan-type Location array{latitude: float|int, longitude: float|int, name?: string, address?: string}
 * @phpstan-type TemplateMessage array{to: string, templateName: string, language: string, optInConfirmed: true, parameters?: list<string>, code?: string, phoneNumberId?: string, location?: Location, buttonParams?: list<string>}
 * @phpstan-type ReplyButton array{id: string, title: string}
 * @phpstan-type ReplyList array{buttonText: string, sections: list<array{title?: string, rows: list<array{id: string, title: string, description?: string}>}>}
 * @phpstan-type Reply array{to: string, text: string, replyTo?: string, header?: string, footer?: string, phoneNumberId?: string, buttons?: list<ReplyButton>, list?: ReplyList}
 * @phpstan-type SendResult array{id: string, status: string, providerId?: string}
 * @phpstan-type Connection array{wabaId: string, phoneNumberId: string, displayPhoneNumber: string, externalRef?: string, label?: string, coexistence?: bool}
 * @phpstan-type MessageRecord array{id: string, phone_number_id: string, kind: string, recipient: string, template_name: string, language: string, provider_id: string|null, status: string, error_code: string|null, created_at: string}
 * @phpstan-type TemplateInput array{name: string, language: string, category: string, body?: string, examples?: list<string>, header?: array{type: 'location'}, buttons?: list<array{type: 'url', text: string, url: string, example?: string}>, securityRecommendation?: bool, expiryMinutes?: int}
 * @phpstan-type Template array{id: string, name: string, status: string, category: string, language: string, components: list<array<string, mixed>>}
 * @phpstan-type TemplatePage array{templates: list<Template>, next: string|null}
 * @phpstan-type ConnectInput array{wabaId: string, phoneNumberId: string, accessToken: string, externalRef?: string, label?: string}
 * @phpstan-type OnboardingLinkOptions array{externalRef?: string, label?: string, redirectUrl?: string, coexistence?: bool, expiresInMinutes?: int}
 * @phpstan-type OnboardingLink array{token: string, url: string, expiresAt: string}
 */
final class WhatsApp
{
    private const PHONE_NUMBER_ID = '/^[0-9]{5,30}$/';

    /** @param \Closure(string, string, array<string, mixed>|null, bool): array<string, mixed> $request */
    public function __construct(private readonly \Closure $request)
    {
    }

    /**
     * Sends an approved template message. Set `optInConfirmed` to true to confirm the recipient agreed to
     * receive WhatsApp messages from your business; the API rejects the send otherwise. If the person has
     * replied STOP, the API answers 403 with errorCode() "recipient_opted_out".
     *
     * Fields: to (digits, international format, no +), templateName, language, optInConfirmed, parameters
     * (up to 10 strings for {{1}}, {{2}}...), code (authentication templates), location (templates with a
     * location header), buttonParams (up to 2 URL button suffixes), phoneNumberId.
     *
     * A replay of an earlier idempotency key returns the original id and status without `providerId`.
     *
     * @param TemplateMessage $message
     * @return SendResult
     */
    public function sendTemplate(array $message, ?string $idempotencyKey = null): array
    {
        return $this->send('/v1/whatsapp/messages', $message, $idempotencyKey);
    }

    /**
     * Sends free-form text, optionally with up to 3 reply buttons or one list menu (not both). Only works
     * inside the 24-hour window after the person last messaged you; outside it use sendTemplate().
     * `replyTo` is the inbound message_id you are answering. Text is 1-4096 characters, 1-1024 with buttons or a list.
     *
     * @param Reply $reply
     * @return SendResult
     */
    public function sendReply(array $reply, ?string $idempotencyKey = null): array
    {
        return $this->send('/v1/whatsapp/replies', $reply, $idempotencyKey);
    }

    /**
     * The newest messages sent through one connected number, most recent first.
     *
     * @return list<MessageRecord>
     */
    public function listMessages(?string $phoneNumberId = null): array
    {
        /** @var list<MessageRecord> */
        return ($this->request)('GET', '/v1/whatsapp/messages' . self::query(['phoneNumberId' => $phoneNumberId]), null, true)['messages'] ?? [];
    }

    /**
     * Every WhatsApp number connected to your account.
     *
     * @return list<Connection>
     */
    public function listConnections(): array
    {
        /** @var list<Connection> */
        return ($this->request)('GET', '/v1/whatsapp/connections', null, true)['connections'] ?? [];
    }

    /**
     * One connected number, or null when none is connected.
     *
     * @return Connection|null
     */
    public function getConnection(?string $phoneNumberId = null): ?array
    {
        $connection = ($this->request)('GET', '/v1/whatsapp/connection' . self::query(['phoneNumberId' => $phoneNumberId]), null, true)['connection'] ?? null;
        /** @var Connection|null */
        return is_array($connection) ? $connection : null;
    }

    /**
     * Connects a number with a Meta system-user access token you already hold. Most partners should use
     * createOnboardingLink() instead, so each customer connects their own number with their own Meta account.
     *
     * @param ConnectInput $input
     * @return array{ok: true}
     */
    public function connect(array $input): array
    {
        /** @var array{ok: true} */
        return ($this->request)('PUT', '/v1/whatsapp/connection', $input, true);
    }

    /**
     * Disconnects one number. Not retried automatically: a retry after a lost response would report not_found.
     *
     * @return array{ok: true, disconnected: true, phoneNumberId: string}
     */
    public function disconnect(string $phoneNumberId): array
    {
        if (preg_match(self::PHONE_NUMBER_ID, $phoneNumberId) !== 1) {
            throw new OutboxException('phoneNumberId must be 5 to 30 digits');
        }
        /** @var array{ok: true, disconnected: true, phoneNumberId: string} */
        return ($this->request)('DELETE', '/v1/whatsapp/connections/' . $phoneNumberId, null, false);
    }

    /**
     * Creates a link to send to your customer. They connect their own number with their own Meta account,
     * and you receive a `whatsapp.connection.created` webhook carrying your `externalRef`.
     * `expiresInMinutes` is 5-1440, default 60.
     *
     * @param OnboardingLinkOptions $options
     * @return OnboardingLink
     */
    public function createOnboardingLink(array $options = []): array
    {
        /** @var OnboardingLink */
        return ($this->request)('POST', '/v1/whatsapp/onboarding-links', $options, true);
    }

    /**
     * Submits a template to Meta for review. Returns Meta's response as is, typically id, status and
     * category. Not retried automatically: Meta may create the template twice or report a duplicate name.
     *
     * @param TemplateInput $template
     * @return array{id?: string, status?: string, category?: string, ...<string, mixed>}
     */
    public function createTemplate(array $template, ?string $phoneNumberId = null): array
    {
        /** @var array{id?: string, status?: string, category?: string, ...<string, mixed>} */
        return ($this->request)('POST', '/v1/whatsapp/templates' . self::query(['phoneNumberId' => $phoneNumberId]), $template, false);
    }

    /**
     * The first page of templates. For more use listTemplatesPage() or iterateTemplates().
     *
     * @return list<Template>
     */
    public function listTemplates(?string $phoneNumberId = null, ?string $after = null): array
    {
        return $this->listTemplatesPage($phoneNumberId, $after)['templates'];
    }

    /**
     * One page of templates. Pass `next` back as $after until it is null.
     *
     * @return TemplatePage
     */
    public function listTemplatesPage(?string $phoneNumberId = null, ?string $after = null): array
    {
        $page = ($this->request)('GET', '/v1/whatsapp/templates' . self::query(['phoneNumberId' => $phoneNumberId, 'after' => $after]), null, true);
        $next = $page['nextCursor'] ?? null;
        /** @var TemplatePage */
        return ['templates' => $page['templates'] ?? [], 'next' => is_string($next) && $next !== '' ? $next : null];
    }

    /**
     * Every template, fetched a page at a time.
     *
     * @return \Generator<int, Template>
     */
    public function iterateTemplates(?string $phoneNumberId = null, ?string $after = null): \Generator
    {
        do {
            $page = $this->listTemplatesPage($phoneNumberId, $after);
            yield from $page['templates'];
            $after = $page['next'];
        } while ($after !== null);
    }

    /**
     * @param array<string, mixed> $message
     * @return SendResult
     */
    private function send(string $path, array $message, ?string $idempotencyKey): array
    {
        if ($idempotencyKey !== null && (trim($idempotencyKey) === '' || strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 128)) {
            throw new OutboxException('idempotencyKey must contain 8-128 characters');
        }
        $idempotencyKey ??= Client::uuid();
        try {
            $message['idempotencyKey'] = $idempotencyKey;
            /** @var SendResult */
            return ($this->request)('POST', $path, $message, true);
        } catch (OutboxException $e) {
            throw $e->withIdempotencyKey($idempotencyKey);
        }
    }

    /** @param array<string, string|null> $params */
    private static function query(array $params): string
    {
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        return $params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
