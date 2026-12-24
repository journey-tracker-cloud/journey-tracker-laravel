<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Concerns;

use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\Enums\IngestType;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerBlocked;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerFailed;
use Throwable;

/**
 * @internal
 */
trait SendsToJourneyTracker
{
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(30);
    }

    /** @param array<string, mixed> $payload */
    protected function send(IngestType $type, string $path, array $payload): ?Response
    {
        try {
            return Http::journeyTracker()->throw()->post($path, $payload);
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status === 429) {
                $this->release((int) ($exception->response->header('Retry-After') ?: 60));

                return null;
            }

            if ($exception->response->serverError() && $this->retryAfterTransientFailure()) {
                return null;
            }

            event($status === 402
                ? new JourneyTrackerBlocked($type)
                : new JourneyTrackerFailed($type, $status, $exception));

            return null;
        } catch (ConnectionException $exception) {
            if ( ! $this->retryAfterTransientFailure()) {
                event(new JourneyTrackerFailed($type, null, $exception));
            }

            return null;
        } catch (Throwable $exception) {
            event(new JourneyTrackerFailed($type, null, $exception));

            return null;
        }
    }

    private function retryAfterTransientFailure(): bool
    {
        $delay = [1, 5, 15, 30][$this->attempts() - 1] ?? null;

        if ($delay === null) {
            return false;
        }

        $this->release($delay);

        return true;
    }
}
