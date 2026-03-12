# Architecture

## Overview

The system is designed around a single principle: **acknowledge fast, process asynchronously**. The HTTP request cycle does the minimum necessary work — verify the source, check for duplicates, persist the raw event, dispatch a job — and returns a `204` immediately. All business logic runs in a queue worker.

---

## Request flow

```
POST /webhooks
     │
     ▼
1. WebhookController::handle()
     │
     ├── Read raw request body (before any parsing)
     ├── Verify HMAC-SHA256 signature             → 401 if invalid signature / missing header
     ├── Parse JSON payload                        → 400 if malformed
     ├── Check required fields (id, type)         → 400 if missing
     ├── Query webhook_events WHERE event_id = ?
     │     └── Already exists → 204 (skip; concurrent insert collision also returns 204)
     ├── INSERT webhook_events (status: pending)
     └── Dispatch ProcessWebhookEvent to queue    → 204
                    │
     (queue worker picks up the job)
                    ▼
2. ProcessWebhookEvent::handle()
     │
     └── Calls WebhookProcessor::process()
                    │
                    ▼
3. WebhookProcessor::process()
     │
     ├── BEGIN TRANSACTION
     ├── SELECT ... FOR UPDATE on webhook_events (prevents concurrent processing)
     ├── Check status === 'processed' → return early if true
     ├── UPDATE status → 'processing'
     ├── route() by event type
     │     ├── payment.succeeded  → handlePaymentSucceeded()
     │     ├── payment.failed     → handlePaymentFailed()
     │     ├── payment.refunded   → handlePaymentRefunded()
     │     └── (unknown)          → log and continue
     ├── UPDATE status → 'processed'
     └── COMMIT
```

---

## Components

### WebhookController

Responsible for:
- Reading the raw request body before Laravel parses it (necessary for correct HMAC computation)
- Verifying the HMAC-SHA256 signature using the configured secret
- Performing the first idempotency check at the record level
- Persisting the event with `status: pending`
- Dispatching `ProcessWebhookEvent` to the queue

The controller does not perform any business logic. It does not know what a payment is.

### ProcessWebhookEvent (Job)

A standard Laravel queued job. Configuration:
- `$tries = 5`: job will be retried up to 5 times before being moved to the failed jobs table
- `$backoff = [10, 30, 60, 120, 300]`: exponential backoff in seconds
- `$timeout = 60`: jobs running longer than 60 seconds are killed

The `failed()` method logs a structured error with the event ID and type when all retries are exhausted.

### WebhookProcessor (Service)

Owns all business logic. Responsibilities:
- Acquires a row-level lock (`SELECT FOR UPDATE`) to prevent race conditions with concurrent workers
- Performs the second idempotency check at the processing stage
- Routes the event to the correct private handler
- Updates the status from `pending → processing → processed`

Handler methods are intentionally kept small and focused. Each handler validates its own required fields and guards against invalid state transitions.

### InvalidWebhookException

Named constructor factory for HTTP-layer failures. Each constructor carries its own HTTP status code via `getHttpStatusCode()`:

- `invalidSignature()`, `missingHeader()` → `401` (authentication failures)
- `malformedPayload()`, `missingField()` → `400` (request format errors)

The global exception handler uses `getHttpStatusCode()` to return the correct status for each case.

---

## Database schema

The `webhook_events` table is the backbone of the idempotency and observability strategy.

```sql
CREATE TABLE webhook_events (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id   VARCHAR(255) NOT NULL UNIQUE,  -- provider's unique event identifier
    event_type VARCHAR(255) NOT NULL,
    payload    JSON NOT NULL,
    status     ENUM('pending', 'processing', 'processed', 'failed') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL
);
```

The `UNIQUE` constraint on `event_id` provides a database-level guard against duplicate inserts in the controller. The `status` column provides observability into the processing lifecycle.

As a Laravel migration:

```php
Schema::create('webhook_events', function (Blueprint $table) {
    $table->id();
    $table->string('event_id')->unique();
    $table->string('event_type');
    $table->json('payload');
    $table->enum('status', ['pending', 'processing', 'processed', 'failed'])->default('pending');
    $table->timestamps();

    $table->index('event_type');
    $table->index('status');
});
```

---

## Configuration

The webhook secret is read from `config('webhooks.secret')`. In a full application, this would be defined in `config/webhooks.php`:

```php
return [
    'secret' => env('WEBHOOK_SECRET'),
];
```

In environments with multiple webhook providers, the secret can be keyed by provider:

```php
return [
    'providers' => [
        'stripe'    => ['secret' => env('STRIPE_WEBHOOK_SECRET')],
        'paddle'    => ['secret' => env('PADDLE_WEBHOOK_SECRET')],
    ],
];
```

---

## Error handling

`InvalidWebhookException` is thrown in the controller for authentication and payload errors. The global exception handler should call `$e->getHttpStatusCode()` to return the correct status: `401` for signature/header failures, `400` for payload errors.

All other exceptions in the job bubble up to the queue worker, which applies the retry strategy. On final failure, `ProcessWebhookEvent::failed()` updates the event status to `failed` in the database and logs a structured error with the event ID and type. Failed events can be queried directly from `webhook_events` for manual review or reprocessing.

Unknown event types are **not** treated as errors. They are logged at `info` level and the event is marked as processed. This prevents new event types introduced by the provider from breaking the integration.
