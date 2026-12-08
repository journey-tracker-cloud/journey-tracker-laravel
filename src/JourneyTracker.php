<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel;

use Illuminate\Http\Request;
use JourneyTracker\JourneyTrackerLaravel\DataObjects\QueuedEventData;
use JourneyTracker\JourneyTrackerLaravel\DataObjects\QueuedTagData;
use JourneyTracker\JourneyTrackerLaravel\Enums\EventType;
use JourneyTracker\JourneyTrackerLaravel\Jobs\AssignTagJob;
use JourneyTracker\JourneyTrackerLaravel\Jobs\LogPageEventJob;
use JourneyTracker\JourneyTrackerLaravel\Query\QueryBuilder;
use JourneyTracker\JourneyTrackerLaravel\Support\RouteResolver;
use JourneyTracker\JourneyTrackerLaravel\Support\TrackedRequest;
use JourneyTracker\JourneyTrackerLaravel\Support\TrackingPolicy;
use JourneyTracker\JourneyTrackerLaravel\Support\VisitKey;
use Livewire\LivewireManager;

class JourneyTracker
{
    public function __construct(
        protected TrackedRequest $trackedRequest,
        protected VisitKey $visitKey,
        protected Request $request,
        protected TrackingPolicy $trackingPolicy,
        protected RouteResolver $routeResolver,
    ) {
        //
    }

    public function isTracking(): bool
    {
        return $this->trackedRequest->isTracking();
    }

    public function visitId(): ?string
    {
        return $this->trackedRequest->visitId();
    }

    public function token(): ?string
    {
        return $this->trackedRequest->visitToken();
    }

    public function tag(string $tag): void
    {
        $visitId = $this->currentVisitId();

        if ($visitId === null) {
            return;
        }

        AssignTagJob::dispatch(new QueuedTagData($visitId, $tag))->onQueue($this->queue());
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function event(EventType $type, string $identifier, array $data = [], bool $sensitive = false): void
    {
        $visitId = $this->currentVisitId();

        if ($visitId === null) {
            return;
        }

        $path = $this->pagePath();
        $route = $this->routeResolver->resolve($path, $this->request->getHost());

        if ( ! $this->trackingPolicy->shouldTrackPath($path, $route->name, $route->uri)) {
            return;
        }

        $this->dispatchEvent(new QueuedEventData(
            visitId: $visitId,
            path: $path,
            eventType: $type,
            eventIdentifier: $identifier,
            data: $data,
            sensitive: $sensitive,
            timestamp: time(),
        ));
    }

    /**
     * @internal
     */
    public function dispatchEvent(QueuedEventData $data): void
    {
        LogPageEventJob::dispatch($data)->onQueue($this->queue());
    }

    public function query(): QueryBuilder
    {
        return new QueryBuilder();
    }

    /**
     * @internal
     */
    public function queue(): ?string
    {
        $queue = config('journey-tracker-laravel.queue');

        return is_string($queue) ? $queue : null;
    }

    protected function currentVisitId(): ?string
    {
        return $this->visitId() ?? $this->visitKey->stored()?->id;
    }

    protected function pagePath(): string
    {
        if (class_exists(LivewireManager::class)) {
            $livewire = app(LivewireManager::class);
            $livewirePath = $livewire->isLivewireRequest() ? $livewire->originalPath() : null;

            if (is_string($livewirePath)) {
                return ltrim($livewirePath, '/');
            }
        }

        return $this->request->path();
    }
}
