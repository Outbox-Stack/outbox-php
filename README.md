# getoutbox/outbox-php

PHP client for [Outbox Stack](https://outboxstack.app) transactional email. PHP 8.2+. Using Laravel? Install [`getoutbox/outbox-laravel`](https://github.com/Outbox-Stack/outbox-laravel) instead; it includes this client.

```sh
composer require getoutbox/outbox-php
```

Create a **Sending only** API key under Developers in the dashboard and set it as `OUTBOX_API_KEY`.

## Send

```php
use Outbox\Client;

$outbox = new Client(); // reads OUTBOX_API_KEY; base URL defaults to https://outboxstack.app

$result = $outbox->send([
    'from' => 'billing@your-verified-domain.com',
    'fromName' => 'Your app',
    'to' => 'Ada Obi <ada@example.com>',          // or a list
    'bcc' => 'archive@your-verified-domain.com',
    'replyTo' => 'support@your-verified-domain.com',
    'subject' => 'Your invoice',
    'html' => '<p>Invoice attached.</p>',
    'attachments' => [['path' => '/tmp/invoice.pdf']],   // or ['filename' => ..., 'content' => $rawBytes]
    'metadata' => ['invoice_id' => 'inv_123'],
], idempotencyKey: "invoice:{$invoice->id}");

$result['id'];          // first recipient's message id
$result['recipients'];  // one entry per recipient when there is more than one
```

Fields match the [API](https://outboxstack.app/openapi.json): `to`, `cc`, `bcc` (string or list, 50 recipients in total), `fromName`, `toName`, `replyTo`, `subject`, `html`, `text`, `template` + `data`, `headers` (20), `metadata` (10 strings), `attachments` (10 files, 10 MB). Attachment `content` is **raw bytes**; the client encodes it.

Each recipient becomes its own message with its own id, status and bounce tracking. `send()` returns once the message is queued, not delivered.

Content is either `subject` with `html` and/or `text`, or a `template` (with optional `data`). Anything else (no content, a subject without a body, or a template mixed with subject/html/text) throws `OutboxException` before any request is made.

Also: `sendBatch($messages)` (1-100 messages; each may carry `idempotencyKey`) and `getMessage($id)`.

## Find messages

```php
$recent = $outbox->listMessages(status: 'bounced', limit: 100);   // newest 100

foreach ($outbox->iterateMessages(status: 'bounced', to: '@example.com') as $m) {
    echo $m['id'], ' ', $m['to_email'], ' ', $m['created_at'], PHP_EOL;   // every match, a page at a time
}
```

`listMessages()` returns one page (up to 200). `iterateMessages()` follows the cursor for you; to page by hand, call `listMessagesPage()` and pass its `next` back as `after` until it is `null`. `to` matches recipients containing the text, case-insensitively.

## Cancel a message

```php
try {
    $outbox->cancelMessage($id);
} catch (ApiException $e) {
    if ($e->errorCode() !== 'not_cancellable') {
        throw $e;
    }
    // already sending or finished
}
```

Only a **queued** message can be cancelled. Each recipient of a multi-recipient send has its own id. Cancelling twice succeeds, so retries are safe, and managed-sending usage for a cancelled message is refunded.

## Suppressions

Suppressed addresses are never sent to. Bounces, complaints and unsubscribes are added automatically, and so are addresses that Amazon's pre-send check judged very unlikely to exist (reason `unverified`). You can add your own.

```php
$outbox->addSuppression('ada@example.com');                     // reason "manual"
foreach ($outbox->iterateSuppressions() as $s) {
    echo $s['email'], ' ', $s['reason'], PHP_EOL;
}
$outbox->removeSuppression('ada@example.com');                  // manual and unverified suppressions only
```

Suppression calls need a **full-access** API key; sending keys get `forbidden`. Removing an `unverified` suppression also skips Amazon's check for that address from then on. Removing a bounce, complaint or unsubscribe gives `conflict`. `removeSuppression()` is not retried automatically: a retry after a lost response would report `not_found` for an address that was removed.

## WhatsApp

`$outbox->whatsapp()` sends WhatsApp messages and manages the numbers behind them. It uses the same API key, timeout and retries as email. If you have several connected numbers, pass `phoneNumberId` to say which one to use. With one number you can leave it out.

Send an approved template. `optInConfirmed` must be `true`: it says the recipient agreed to get WhatsApp messages from your business. Every send carries an idempotency key in the request body, generated when you don't pass one, so a retry never sends twice.

```php
$result = $outbox->whatsapp()->sendTemplate([
    'to' => '2348012345678',        // digits, international format, no +
    'templateName' => 'order_update',
    'language' => 'en_US',
    'optInConfirmed' => true,
    'parameters' => ['Ada', '#1042'],
], idempotencyKey: 'order-1042-shipped');
// ['id' => '...', 'status' => 'queued', 'providerId' => 'wamid...']
```

Reply with buttons. Free-form replies only work inside the 24-hour window after the person last messaged you. Outside it, send a template.

```php
$outbox->whatsapp()->sendReply([
    'to' => '2348012345678',
    'replyTo' => $event['data']['message_id'],
    'text' => 'Is this a good time to call?',
    'buttons' => [['id' => 'yes', 'title' => 'Yes'], ['id' => 'later', 'title' => 'Later']],
]);
```

Onboard a customer's number. Create a link, send `url` to your customer, and let them connect their own number with their own Meta account. You get a `whatsapp.connection.created` webhook carrying your `externalRef`.

```php
$link = $outbox->whatsapp()->createOnboardingLink(['externalRef' => 'customer_42', 'label' => 'Acme Store']);
// $link['url'], $link['expiresAt']

$event = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('OUTBOX_WEBHOOK_SECRET'));
if ($event['type'] === 'whatsapp.connection.created') {
    $event['data']['external_ref'];      // "customer_42"
    $event['data']['phone_number_id'];
}
```

`connect()` is for platforms that already hold a Meta system-user access token. Most partners should use onboarding links.

List templates, and submit new ones for review:

```php
foreach ($outbox->whatsapp()->iterateTemplates() as $template) {
    echo $template['name'], ' ', $template['status'], "\n";
}
$outbox->whatsapp()->createTemplate(['name' => 'order_update', 'language' => 'en_US', 'category' => 'UTILITY', 'body' => 'Hi {{1}}, order {{2}} shipped.', 'examples' => ['Ada', '#1042']]);
```

Other methods: `listMessages()`, `listConnections()`, `getConnection()`, `disconnect()`, `listTemplates()` and `listTemplatesPage()`. A person who replied STOP gives `recipient_opted_out` (403). `disconnect()` and `createTemplate()` are not retried automatically, because a retry after a lost response would report `not_found` or create a duplicate.

Incoming messages and delivery status arrive as webhooks: `whatsapp.message.received`, `whatsapp.message.status`, `whatsapp.message.echo`, `whatsapp.connection.created` and `whatsapp.connection.deleted`. Switch on `$event['type']`.

## Retries and idempotency

Timeouts, connection errors, 408, 429, 5xx and 2xx responses with an unreadable body are retried up to `maxRetries` times (default 2), honouring `Retry-After` (seconds or an HTTP date). 4xx errors are never retried. Every `send()` carries an idempotency key, generated when you don't pass one, so a retry never sends twice. Pass your own key, derived from the event that triggered the email, to stay safe across job retries too.

## Errors

```php
use Outbox\Exception\ApiException;
use Outbox\Exception\ConnectionException;
use Outbox\Exception\OutboxException;

try {
    $outbox->send($message);
} catch (ApiException $e) {
    $e->status();      // 422
    $e->errorCode();   // "domain_not_verified": branch on this, not the message
    $e->requestId();   // quote to support
} catch (ConnectionException $e) {
    $e->errorCode();       // "timeout" or "connection_error": the request may have reached us
    $e->idempotencyKey();  // retry with this key and nothing is sent twice
} catch (OutboxException $e) {
    // invalid message or configuration
}
```

## Webhooks

```php
use Outbox\Webhook;
use Outbox\Exception\WebhookVerificationException;

try {
    $event = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('OUTBOX_WEBHOOK_SECRET'));
} catch (WebhookVerificationException) {
    http_response_code(400);
    exit;
}
// $event['type'] === 'message.bounced', $event['data']['to'], $event['data']['metadata']
```

Pass the raw body exactly as received. Signatures follow Standard Webhooks; timestamps older than 5 minutes are rejected.

`message.bounced` is a final hard bounce. `message.deferred` is a soft bounce or delivery delay and is not final, so don't give up on the address. Both carry `bounce_type`, `bounce_subtype`, `diagnostic` and `soft_bounce_count`, and `suppressed` says whether the event added the address to your suppressions. Events from test API keys have `test` set to `true`.

`message.suppressed` means the message was held back and never sent. `reason` is the suppression list reason (`bounce`, `complaint`, `unsubscribe`, `manual` or `unverified`) or `known_dead_address`, and `description` says why in plain words.

### Incoming email

`email.received` carries the mail that arrived on your receiving hostname. Give each conversation its own reply address (such as `r-abc123@reply.example.com`) and read the token back from `to`:

```php
try {
    $event = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('OUTBOX_WEBHOOK_SECRET'));
} catch (WebhookVerificationException) {
    http_response_code(400);
    exit;
}
// Never answer an auto-reply or a bounce, or two systems can mail each other forever.
if ($event['type'] === 'email.received' && !$event['data']['auto_reply']['detected']) {
    $token = explode('@', $event['data']['to'][0] ?? '')[0];
    saveReply($token, $event['data']['from']['address'], $event['data']['text']);
}
```

Anyone can write to your hostname, so check that the token exists. `$event['data']['html']` is exactly what the sender wrote: sanitize it before you show it. An event can be larger than 512 KB, so keep your server's request size limit above that.

## Development

```sh
composer install
composer test
composer analyse
```
