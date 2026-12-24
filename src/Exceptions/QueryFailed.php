<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Exceptions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use RuntimeException;
use Throwable;

final class QueryFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status,
        public readonly ?string $requestId,
        Throwable $previous,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromRequestException(RequestException $exception): self
    {
        $response = $exception->response;
        $status = $response->status();
        $requestId = $response->header('X-Journey-Tracker-Request-Id') ?: null;

        $errors = $response->json('errors');
        $apiMessage = $response->json('message');

        $detail = match (true) {
            is_array($errors) && $errors !== [] => implode(' ', array_filter(Arr::flatten($errors), is_string(...))),
            is_string($apiMessage) && $apiMessage !== '' => $apiMessage,
            default => null,
        };

        $message = "Journey Tracker query failed with HTTP {$status}"
            . ($requestId === null ? '' : " (request {$requestId})")
            . ($detail === null ? '' : ": {$detail}");

        return new self($message, $status, $requestId, $exception);
    }

    public static function fromConnectionException(ConnectionException $exception): self
    {
        return new self(
            "Journey Tracker query failed: no response from the platform ({$exception->getMessage()})",
            null,
            null,
            $exception,
        );
    }
}
