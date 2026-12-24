<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\Jobs\LogPageEventJob;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Event;
use JourneyTracker\JourneyTrackerLaravel\Enums\IngestType;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerBlocked;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerFailed;

it('posts the event payload to the api', function (): void {
    fakeEventEndpoint();

    new LogPageEventJob(queuedEventData())->handle();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->method() === 'POST'
        && $request->data() === [
            'session_id' => 'session-abc',
            'path' => 'blog/my-post',
            'event_type' => 'clicked',
            'event_identifier' => 'BlogDetailCard',
            'data' => ['id' => 7],
            'sensitive' => false,
            'timestamp' => 1787577135,
        ]);
});

it('does not throw when the api is unreachable', function (): void {
    Http::fake(fn () => throw new ConnectionException('offline'));

    new LogPageEventJob(queuedEventData())->handle();
})->throwsNoExceptions();

it('does not throw when the api returns a server error', function (): void {
    Http::fake(['*' => Http::response('boom', 500)]);

    new LogPageEventJob(queuedEventData())->handle();
})->throwsNoExceptions();

it('reports blocked ingest when the platform has paused it', function (): void {
    Event::fake();

    fakeEventEndpoint(402);

    new LogPageEventJob(queuedEventData())->handle();

    Event::assertDispatched(
        JourneyTrackerBlocked::class,
        fn (JourneyTrackerBlocked $event): bool => $event->type === IngestType::Event,
    );

    Event::assertNotDispatched(JourneyTrackerFailed::class);
});

it('reports a failed event with the status the platform returned once its retries are used up', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 500)]);

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::Event
            && $event->status === 500
            && $event->exception instanceof RequestException,
    );

    Event::assertNotDispatched(JourneyTrackerBlocked::class);
});

it('reports a failed event with no status once its retries for an unreachable api are used up', function (): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::Event
            && $event->status === null
            && $event->exception instanceof ConnectionException,
    );
});

it('reports nothing when the event is accepted', function (): void {
    Event::fake();

    fakeEventEndpoint();

    new LogPageEventJob(queuedEventData())->handle();

    Event::assertNothingDispatched();
});

it('puts the event back on the queue for as long as the platform asks when rate limited', function (): void {
    Event::fake();

    fakeRateLimitedResponse(retryAfter: 17);

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 17);

    Event::assertNothingDispatched();
});

it('puts the event back on the queue for a minute when rate limited without a retry after', function (): void {
    fakeRateLimitedResponse();

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 60);
});

it('retries the event for as long as the platform accepts its timestamp', function (): void {
    $this->travelTo('2026-12-14 12:00:00');

    expect(new LogPageEventJob(queuedEventData())->retryUntil())->toEqual(now()->addDays(30));
});

it('puts the event back on the queue after a server error', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 503)]);

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    $job->handle();

    $job->assertReleased(delay: $delay);

    Event::assertNothingDispatched();
})->with([
    'first attempt' => [1, 1],
    'second attempt' => [2, 5],
    'third attempt' => [3, 15],
    'fourth attempt' => [4, 30],
]);

it('puts the event back on the queue when the api is unreachable', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    $job->handle();

    $job->assertReleased(delay: $delay);

    Event::assertNothingDispatched();
})->with([
    'first attempt' => [1, 1],
    'second attempt' => [2, 5],
    'third attempt' => [3, 15],
    'fourth attempt' => [4, 30],
]);

it('does not retry a event the platform rejected as invalid', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response(status: 422)]);

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(JourneyTrackerFailed::class, fn (JourneyTrackerFailed $event): bool => $event->status === 422);
});

it('reports a failed event straight away when sending it fails for a reason other than the connection', function (): void {
    Event::fake();

    Http::fake(fn () => throw new RuntimeException('unexpected'));

    $job = new LogPageEventJob(queuedEventData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->status === null
            && $event->exception instanceof RuntimeException,
    );
});
