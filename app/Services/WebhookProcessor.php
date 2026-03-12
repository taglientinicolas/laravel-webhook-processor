<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class WebhookProcessor
{
    /**
     * Process a webhook event identified by its unique event ID.
     *
     * The status transition (pending → processing → processed) is handled
     * within a database transaction to prevent race conditions in environments
     * with multiple queue workers consuming the same event concurrently.
     */
    public function process(string $eventId, array $payload): void
    {
        DB::transaction(function () use ($eventId, $payload) {
            // Lock the row for update to prevent concurrent workers
            // from processing the same event simultaneously.
            $event = WebhookEvent::where('event_id', $eventId)
                ->lockForUpdate()
                ->firstOrFail();

            // A second layer of idempotency at the processing stage.
            // The controller prevents duplicate queuing, but this guard
            // protects against edge cases where the job is retried after
            // a partial success or the event was somehow queued twice.
            if ($event->status === 'processed') {
                Log::info('Webhook event already processed, skipping.', ['event_id' => $eventId]);
                return;
            }

            $event->update(['status' => 'processing']);

            $this->route($payload['type'], $payload);

            $event->update(['status' => 'processed']);
        });
    }

    /**
     * Route the event to the appropriate handler based on its type.
     * Unknown event types are logged and skipped rather than failing,
     * since providers may introduce new types over time.
     */
    private function route(string $eventType, array $payload): void
    {
        match ($eventType) {
            'payment.succeeded' => $this->handlePaymentSucceeded($payload),
            'payment.failed'    => $this->handlePaymentFailed($payload),
            'payment.refunded'  => $this->handlePaymentRefunded($payload),
            default             => $this->handleUnknownEvent($eventType),
        };
    }

    private function handlePaymentSucceeded(array $payload): void
    {
        $orderId = $payload['data']['object']['metadata']['order_id'] ?? null;

        if ($orderId === null) {
            Log::warning('payment.succeeded event missing order_id in metadata.', [
                'event_id' => $payload['id'],
            ]);
            return;
        }

        $order = Order::find($orderId);

        if ($order === null) {
            Log::warning('payment.succeeded: order not found.', [
                'order_id' => $orderId,
                'event_id' => $payload['id'],
            ]);
            return;
        }

        // Guard: do not mark as paid if already in a terminal state.
        if (in_array($order->status, ['paid', 'fulfilled', 'cancelled'], strict: true)) {
            Log::info('payment.succeeded: order already in terminal state, skipping.', [
                'order_id' => $orderId,
                'status'   => $order->status,
            ]);
            return;
        }

        $order->update(['status' => 'paid']);

        Log::info('Order marked as paid via webhook.', ['order_id' => $orderId]);
    }

    private function handlePaymentFailed(array $payload): void
    {
        $orderId = $payload['data']['object']['metadata']['order_id'] ?? null;

        if ($orderId === null) {
            Log::warning('payment.failed event missing order_id in metadata.', [
                'event_id' => $payload['id'],
            ]);
            return;
        }

        $order = Order::find($orderId);

        if ($order === null) {
            Log::warning('payment.failed: order not found.', [
                'order_id' => $orderId,
                'event_id' => $payload['id'],
            ]);
            return;
        }

        if ($order->status !== 'pending') {
            Log::info('payment.failed: order not in pending state, skipping.', [
                'order_id' => $orderId,
                'status'   => $order->status,
            ]);
            return;
        }

        $order->update(['status' => 'payment_failed']);

        Log::info('Order marked as payment_failed via webhook.', ['order_id' => $orderId]);
    }

    private function handlePaymentRefunded(array $payload): void
    {
        $orderId = $payload['data']['object']['metadata']['order_id'] ?? null;

        if ($orderId === null) {
            Log::warning('payment.refunded event missing order_id in metadata.', [
                'event_id' => $payload['id'],
            ]);
            return;
        }

        $order = Order::find($orderId);

        if ($order === null) {
            Log::warning('payment.refunded: order not found.', [
                'order_id' => $orderId,
                'event_id' => $payload['id'],
            ]);
            return;
        }

        if (in_array($order->status, ['refunded', 'cancelled'], strict: true)) {
            Log::info('payment.refunded: order already in terminal state, skipping.', [
                'order_id' => $orderId,
                'status'   => $order->status,
            ]);
            return;
        }

        $order->update(['status' => 'refunded']);

        Log::info('Order marked as refunded via webhook.', ['order_id' => $orderId]);
    }

    private function handleUnknownEvent(string $eventType): void
    {
        Log::info('Received unhandled webhook event type.', ['type' => $eventType]);
    }
}
