# Changelog

## 0.5.0

- `Webhook::verify()` documents the `email.received` event (mail arrived on one of your receiving hostnames) with its full array shape for static analysis.

## 0.4.0

Adds WhatsApp. Matches the Node SDK 0.7 and Python SDK 0.4.

- New `$outbox->whatsapp()` (`Outbox\WhatsApp`): `sendTemplate()`, `sendReply()`, `listMessages()`, `listConnections()`, `getConnection()`, `connect()`, `disconnect()`, `createOnboardingLink()`, `createTemplate()`, `listTemplates()`, `listTemplatesPage()` and `iterateTemplates()`. It shares the client's key, timeout and retries.
- WhatsApp sends carry their idempotency key (8-128 characters) in the request body, generated when you don't pass one. `disconnect()` and `createTemplate()` are not retried.
- `Webhook::verify()` documents the `whatsapp.message.received`, `whatsapp.message.status`, `whatsapp.message.echo`, `whatsapp.connection.created` and `whatsapp.connection.deleted` events.

## 0.3.0

Matches the Node SDK 0.6. Requires the matching API release for `message.suppressed` webhooks.

- `listMessages()`, `listMessagesPage()` and `iterateMessages()` take `stream` (`transactional` or `marketing`) as a new last parameter.
- `getMessage()` documents its shape for static analysis, including `events` and `problem` (the plain-language reason a message didn't arrive).
- Documents `message.suppressed` (held back, never sent; `reason` and `description`) and the `unverified` suppression reason. `removeSuppression()` removes `manual` and `unverified` suppressions.

## 0.2.1

Matches the Node SDK 0.5.

- Documents `message.deferred` (soft bounce or delivery delay, not final) and the bounce fields `bounce_type`, `bounce_subtype`, `diagnostic`, `reason`, `soft_bounce_count`, `suppressed` and `test` on `Webhook::verify()` and in the README. Runtime behaviour is unchanged: the new fields were already in the returned array.

## 0.2.0

Matches the Node SDK 0.4.0. Needs the API release with message paging and cancel (live on outboxstack.app).

**Added**
- Message paging: `listMessagesPage()` returns `['messages' => …, 'next' => …]`, `iterateMessages()` walks every page, and all three take `to` (recipient contains) and `after`.
- `cancelMessage($id)` stops a queued message; `errorCode()` is `not_cancellable` once sending has started. Safe to retry.
- Suppressions: `listSuppressions()`, `listSuppressionsPage()`, `iterateSuppressions()`, `addSuppression($email)`, `removeSuppression($email)` (not retried automatically). Need a full-access key.
- `ConnectionException` (`errorCode()` `timeout` or `connection_error`) when the API can't be reached after retries.
- Every exception from a request carries `idempotencyKey()`, so a failed send can be retried without sending twice.
- `ApiException::retryAfterMs()`.

**Changed**
- A 2xx response with an empty or unreadable body is retried with the same idempotency key; if it persists, `errorCode()` is `invalid_response`.
- `Retry-After` given as an HTTP date is honoured, not just seconds.
- `send()` and `sendBatch()` reject messages without valid content before any request: no content, a subject without a body, or a template mixed with `subject`/`html`/`text` (the template would have replaced them silently).

## 0.1.0

First release: `send`, `sendBatch`, `getMessage`, `listMessages`, attachments, retries with idempotency keys, and `Webhook::verify`.
