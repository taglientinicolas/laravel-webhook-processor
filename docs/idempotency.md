# Idempotency

## What it means

An operation is idempotent if executing it multiple times produces the same result as executing it once. In the context of webhook processing, this means: **receiving the same event twice must not cause the same action to be applied twice**.

---

## Why webhook deduplication is necessary

Webhook providers cannot guarantee exactly-once delivery. The typical delivery model is **at least once**: the provider sends the event and retries until it receives a successful HTTP response (`2xx`). This leads to duplicate delivery in several real scenarios:

- Your server accepted the event and dispatched the job, but responded with a `500` due to an unrelated error — the provider retries
- Your server processed the event but timed out before sending the response — the provider retries
- A network issue caused the provider's HTTP client to not receive the `200` — the provider retries
- The provider's own internal retry mechanism fires a second time due to a bug or configuration

If your application is not idempotent, these duplicates cause real consequences: a customer is charged twice, an order status is changed incorrectly, a confirmation email is sent multiple times.

---

## The two-layer approach used in this system

This implementation applies idempotency checks at two distinct points in the flow.

### Layer 1: At the controller (before queuing)

When the webhook arrives, the controller queries `webhook_events` for the incoming `event_id`:

```php
if (WebhookEvent::where('event_id', $eventId)->exists()) {
    return response()->noContent(); // 204 — acknowledge without re-queuing
}
```

If the event ID is already in the table, the controller acknowledges the request immediately without queuing a second job. The provider sees a success response and stops retrying.

This layer handles the most common case: the provider retries because the original request timed out or returned a non-success response.

### Layer 2: At the job (before processing)

Inside `WebhookProcessor::process()`, a row-level lock is acquired on the `webhook_events` record and the status is checked before any business logic runs:

```php
$event = WebhookEvent::where('event_id', $eventId)
    ->lockForUpdate()
    ->firstOrFail();

if ($event->status === 'processed') {
    return; // already done — skip silently
}
```

This layer protects against edge cases that bypass layer 1:
- The job was retried after a partial success (business logic ran but the status update failed)
- Two workers briefly consumed the same job before the queue marked it as reserved
- The event was somehow enqueued twice despite the controller guard

The `SELECT FOR UPDATE` lock ensures that only one worker can hold the lock at a time. The second worker, when it acquires the lock, sees `status = 'processed'` and returns immediately.

---

## Why both layers are necessary

Layer 1 alone is not sufficient because it does not protect against concurrent job execution. Two workers processing the same event simultaneously would both read `status = 'pending'` before either updates it.

Layer 2 alone is not sufficient as an entry point because it would allow duplicate jobs to be queued, adding unnecessary load to the queue even when the outcome is a no-op.

Together, they provide defence in depth: layer 1 handles the common case efficiently, layer 2 handles the edge cases safely.

---

## What "already received" vs "already processed" means

| Status | Meaning |
|---|---|
| Record does not exist | Event not yet seen |
| `pending` | Event received, job queued, not yet processed |
| `processing` | Job is currently running |
| `processed` | Business logic completed successfully |
| `failed` | All retry attempts exhausted |

The controller checks for record existence (any status). The service checks for `processed` specifically. A `pending` or `processing` event found in the service's lock means either a retry is in progress or a previous attempt partially failed — in both cases the job should continue.

---

## Limitations of this approach

**Clock-based deduplication is not used here.** Some implementations deduplicate by time window (reject events older than X seconds). This is not applied here because idempotency by event ID is strictly correct and does not require time-based assumptions.

**The `UNIQUE` constraint on `event_id` is the final safety net.** Even if two requests arrive simultaneously and both pass the `exists()` check, the database `UNIQUE` constraint will cause one of the two `INSERT` statements to fail. The controller catches this `QueryException`, checks the error code (MySQL `1062` / PostgreSQL `23505`), and returns `204` — treating the collision as a successful acknowledgement.

**This system does not handle out-of-order events.** If `payment.refunded` arrives before `payment.succeeded` for the same order, the refund handler will find the order in a non-refundable state. Handling event ordering is a separate, more complex problem and is not addressed here.
