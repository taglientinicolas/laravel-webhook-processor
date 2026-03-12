<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\InvalidWebhookException;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

final class WebhookController extends Controller
{
    /**
     * The raw request body must be read before any framework parsing.
     * Laravel's Request::getContent() provides the raw body as a string,
     * which is required for correct HMAC computation.
     */
    public function handle(Request $request): Response
    {
        $rawBody   = $request->getContent();
        $signature = $request->header('X-Webhook-Signature');

        if ($signature === null) {
            throw InvalidWebhookException::missingHeader('X-Webhook-Signature');
        }

        $this->verifySignature($rawBody, $signature);

        $payload = json_decode($rawBody, associative: true);

        if (!is_array($payload)) {
            throw InvalidWebhookException::malformedPayload();
        }

        if (empty($payload['id'])) {
            throw InvalidWebhookException::missingField('id');
        }

        if (empty($payload['type'])) {
            throw InvalidWebhookException::missingField('type');
        }

        $eventId = $payload['id'];

        if ($this->alreadyReceived($eventId)) {
            Log::info('Webhook event already received, skipping.', ['event_id' => $eventId]);

            return response()->noContent();
        }

        if (!$this->recordEvent($eventId, $payload)) {
            // A concurrent request inserted the same event_id between the exists() check
            // and the insert. Acknowledge the request — the other request will process it.
            return response()->noContent();
        }

        ProcessWebhookEvent::dispatch($eventId, $payload);

        return response()->noContent();
    }

    /**
     * Verify the HMAC-SHA256 signature provided by the webhook source.
     *
     * hash_equals() is used for constant-time comparison to prevent timing attacks.
     */
    private function verifySignature(string $rawBody, string $signature): void
    {
        $secret   = config('webhooks.secret');
        $expected = hash_hmac('sha256', $rawBody, $secret);

        if (!hash_equals($expected, $signature)) {
            throw InvalidWebhookException::invalidSignature();
        }
    }

    private function alreadyReceived(string $eventId): bool
    {
        return WebhookEvent::where('event_id', $eventId)->exists();
    }

    /**
     * Persist the incoming event before dispatching the job.
     * Returns false if a concurrent request already inserted the same event_id,
     * which is handled as a successful acknowledgement by the caller.
     */
    private function recordEvent(string $eventId, array $payload): bool
    {
        try {
            WebhookEvent::create([
                'event_id'   => $eventId,
                'event_type' => $payload['type'],
                'payload'    => $payload,
                'status'     => 'pending',
            ]);

            return true;
        } catch (QueryException $e) {
            if ($this->isDuplicateKeyException($e)) {
                return false;
            }

            throw $e;
        }
    }

    private function isDuplicateKeyException(QueryException $e): bool
    {
        // MySQL/MariaDB: 1062. PostgreSQL: 23505.
        return in_array($e->errorInfo[1] ?? null, [1062, 23505], strict: true);
    }
}
