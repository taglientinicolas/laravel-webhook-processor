<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class InvalidWebhookException extends RuntimeException
{
    private function __construct(string $message, private readonly int $httpStatusCode)
    {
        parent::__construct($message);
    }

    public function getHttpStatusCode(): int
    {
        return $this->httpStatusCode;
    }

    // Authentication failures → 401
    public static function invalidSignature(): self
    {
        return new self('Webhook signature verification failed.', 401);
    }

    public static function missingHeader(string $header): self
    {
        return new self("Required webhook header '{$header}' is missing.", 401);
    }

    // Payload format errors → 400
    public static function malformedPayload(): self
    {
        return new self('Webhook payload could not be parsed.', 400);
    }

    public static function missingField(string $field): self
    {
        return new self("Required payload field '{$field}' is missing.", 400);
    }
}
