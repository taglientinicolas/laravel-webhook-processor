# laravel-webhook-processor

A production-oriented webhook processing system built with Laravel.

Demonstrates how to safely receive, validate, queue, and process external webhook events — covering the concerns that matter in real integrations: signature verification, idempotency, queue-based processing, and clean separation of responsibilities.

---

## Why webhook processing is non-trivial

Webhook endpoints appear simple on the surface: receive a POST, do something with it. In practice, several failure modes require deliberate design:

- **Duplicate delivery**: providers retry on timeout or network failure; the same event can arrive multiple times
- **Slow processing**: doing real work inside the HTTP request cycle blocks the response and risks timeouts
- **Invalid or tampered payloads**: endpoints are publicly reachable and must verify the source
- **Unroutable events**: new event types are introduced over time and must be handled gracefully

This repository demonstrates one practical approach to each of these concerns.

---

## Architecture

```
POST /webhooks
     │
     ▼
WebhookController
  ├── Verify HMAC signature          → 401 if invalid signature / missing header
  ├── Validate payload fields        → 400 if malformed or missing required fields
  ├── Check idempotency (event ID)   → 204 if already received
  └── Dispatch ProcessWebhookEvent job → 204 immediately
                    │
                    ▼
          ProcessWebhookEvent (Queue Job)
                    │
                    ▼
          WebhookProcessor (Service)
            ├── Acquire row-level lock (SELECT FOR UPDATE)
            ├── Second idempotency check (status === 'processed')
            ├── Route by event type
            │     ├── payment.succeeded  → handlePaymentSucceeded()
            │     ├── payment.failed     → handlePaymentFailed()
            │     └── (unknown type)     → log and skip
            └── Mark event as processed
```

See [`docs/architecture.md`](./docs/architecture.md) for a detailed walkthrough.

---

## Concepts demonstrated

| Concept | Location |
|---|---|
| HMAC signature verification | `WebhookController` |
| Two-layer idempotency (controller + service) | `WebhookController` + `WebhookProcessor` |
| Race condition handling (duplicate key guard) | `WebhookController::recordEvent()` |
| Thin controller / queue dispatch | `WebhookController` |
| Queue job with exponential backoff | `ProcessWebhookEvent` |
| Row-level lock to prevent concurrent processing | `WebhookProcessor` |
| Service-based routing by event type | `WebhookProcessor` |
| Status lifecycle: pending → processing → processed → failed | `WebhookProcessor` + `ProcessWebhookEvent` |

---

## Project structure

```
laravel-webhook-processor/
├── routes/
│   └── api.php                          # Webhook endpoint definition
├── app/
│   ├── Http/Controllers/
│   │   └── WebhookController.php        # Receives, verifies, dispatches
│   ├── Jobs/
│   │   └── ProcessWebhookEvent.php      # Queue job with retry configuration
│   ├── Services/
│   │   └── WebhookProcessor.php         # Business logic per event type
│   └── Exceptions/
│       └── InvalidWebhookException.php  # Typed exception with HTTP status per case
├── docs/
│   ├── architecture.md                  # End-to-end request flow and DB schema
│   └── idempotency.md                   # Duplicate event handling explained
└── examples/
    └── sample-webhook-payload.json      # Example provider payload
```

---

## Scope

The examples assume a Stripe-style webhook convention: HMAC-SHA256 signature in a header, JSON payload, event type at `$.type`, and a unique event ID at `$.id`.

The idempotency mechanism relies on a `webhook_events` table. The migration is documented in [`docs/architecture.md`](./docs/architecture.md) rather than included as a runnable migration, to keep the focus on the patterns rather than application scaffolding.

This is a reference implementation, not a plug-and-play package.

**Related repositories**  
For structural application patterns that this system builds on, see [php-backend-architecture](https://github.com/taglientinicolas/php-backend-architecture).

---

## Author

**Nicolas Taglienti** — Backend Engineer, PHP / Laravel  
[linkedin.com/in/nicolastaglienti](https://www.linkedin.com/in/nicolastaglienti/)
