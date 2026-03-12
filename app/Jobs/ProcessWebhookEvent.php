<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\WebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProcessWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Maximum number of job-level retry attempts before the job is moved to
     * the failed jobs table. This is independent of the provider's HTTP retry
     * policy — the provider retries webhook delivery at the HTTP level, while
     * these retries apply to internal processing failures.
     */
    public int $tries = 5;

    /**
     * Backoff in seconds between retry attempts.
     * Exponential backoff reduces pressure on downstream systems during outages.
     */
    public array $backoff = [10, 30, 60, 120, 300];

    /**
     * Maximum seconds this job may run before it is considered timed out.
     */
    public int $timeout = 60;

    public function __construct(
        private readonly string $eventId,
        private readonly array  $payload,
    ) {}

    public function handle(WebhookProcessor $processor): void
    {
        $processor->process($this->eventId, $this->payload);
    }

    /**
     * Called when all retry attempts are exhausted.
     * Marks the event as failed in the database for observability and manual recovery.
     */
    public function failed(Throwable $exception): void
    {
        WebhookEvent::where('event_id', $this->eventId)
            ->update(['status' => 'failed']);

        Log::error('Webhook event processing failed after all retries.', [
            'event_id'   => $this->eventId,
            'event_type' => $this->payload['type'] ?? 'unknown',
            'exception'  => $exception->getMessage(),
        ]);
    }
}
