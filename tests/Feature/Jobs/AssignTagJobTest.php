<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\Jobs\AssignTagJob;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Event;
use JourneyTracker\JourneyTrackerLaravel\Enums\IngestType;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerBlocked;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerFailed;

it('posts the tag payload to the api', function (): void {
    fakeTagEndpoint();

    new AssignTagJob(queuedTagData())->handle();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/tag')
        && $request->method() === 'POST'
        && $request->data() === ['session_id' => 'session-abc', 'tag' => 'Shop Purchase']);
});

it('does not throw when the api is unreachable', function (): void {
    Http::fake(fn () => throw new ConnectionException('offline'));

    new AssignTagJob(queuedTagData())->handle();
})->throwsNoExceptions();

it('does not throw when the api returns a server error', function (): void {
    Http::fake(['*' => Http::response('boom', 500)]);

    new AssignTagJob(queuedTagData())->handle();
})->throwsNoExceptions();

it('reports blocked ingest when the platform has paused it', function (): void {
    Event::fake();

    fakeTagEndpoint(402);

    new AssignTagJob(queuedTagData())->handle();

    Event::assertDispatched(
        JourneyTrackerBlocked::class,
        fn (JourneyTrackerBlocked $event): bool => $event->type === IngestType::Tag,
    );

    Event::assertNotDispatched(JourneyTrackerFailed::class);
});

it('reports a failed tag with the status the platform returned once its retries are used up', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 500)]);

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::Tag
            && $event->status === 500
            && $event->exception instanceof RequestException,
    );

    Event::assertNotDispatched(JourneyTrackerBlocked::class);
});

it('reports a failed tag with no status once its retries for an unreachable api are used up', function (): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::Tag
            && $event->status === null
            && $event->exception instanceof ConnectionException,
    );
});

it('reports nothing when the tag is accepted', function (): void {
    Event::fake();

    fakeTagEndpoint();

    new AssignTagJob(queuedTagData())->handle();

    Event::assertNothingDispatched();
});

it('puts the tag back on the queue for as long as the platform asks when rate limited', function (): void {
    Event::fake();

    fakeRateLimitedResponse(retryAfter: 17);

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 17);

    Event::assertNothingDispatched();
});

it('puts the tag back on the queue for a minute when rate limited without a retry after', function (): void {
    fakeRateLimitedResponse();

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 60);
});

it('retries the tag for as long as the platform accepts its timestamp', function (): void {
    $this->travelTo('2026-12-14 12:00:00');

    expect(new AssignTagJob(queuedTagData())->retryUntil())->toEqual(now()->addDays(30));
});

it('puts the tag back on the queue after a server error', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 503)]);

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();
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

it('puts the tag back on the queue when the api is unreachable', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();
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

it('does not retry a tag the platform rejected as invalid', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response(status: 422)]);

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(JourneyTrackerFailed::class, fn (JourneyTrackerFailed $event): bool => $event->status === 422);
});

it('reports a failed tag straight away when sending it fails for a reason other than the connection', function (): void {
    Event::fake();

    Http::fake(fn () => throw new RuntimeException('unexpected'));

    $job = new AssignTagJob(queuedTagData())->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->status === null
            && $event->exception instanceof RuntimeException,
    );
});
