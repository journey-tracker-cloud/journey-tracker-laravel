<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\DataObjects\QueuedConfirmationData;
use JourneyTracker\JourneyTrackerLaravel\Jobs\ConfirmPageViewJob;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Event;
use JourneyTracker\JourneyTrackerLaravel\Enums\IngestType;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerBlocked;
use JourneyTracker\JourneyTrackerLaravel\Events\JourneyTrackerFailed;

it('posts the confirmation to the api', function (): void {
    fakeConfirmEndpoint();

    new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->handle();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/page-view/confirm')
        && $request->method() === 'POST'
        && $request->data() === ['visit_id' => 'visit-abc']);
});

it('does not throw when the api is unreachable', function (): void {
    Http::fake(fn () => throw new ConnectionException('offline'));

    new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->handle();
})->throwsNoExceptions();

it('does not throw when the api returns a server error', function (): void {
    Http::fake(['*' => Http::response('boom', 500)]);

    new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->handle();
})->throwsNoExceptions();

it('reports blocked ingest when the platform has paused it', function (): void {
    Event::fake();

    fakeConfirmEndpoint(402);

    new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->handle();

    Event::assertDispatched(
        JourneyTrackerBlocked::class,
        fn (JourneyTrackerBlocked $event): bool => $event->type === IngestType::PageViewConfirmation,
    );

    Event::assertNotDispatched(JourneyTrackerFailed::class);
});

it('reports a failed confirmation with the status the platform returned once its retries are used up', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 500)]);

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::PageViewConfirmation
            && $event->status === 500
            && $event->exception instanceof RequestException,
    );

    Event::assertNotDispatched(JourneyTrackerBlocked::class);
});

it('reports a failed confirmation with no status once its retries for an unreachable api are used up', function (): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();
    $job->job->attempts = 5;

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->type === IngestType::PageViewConfirmation
            && $event->status === null
            && $event->exception instanceof ConnectionException,
    );
});

it('reports nothing when the confirmation is accepted', function (): void {
    Event::fake();

    fakeConfirmEndpoint();

    new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->handle();

    Event::assertNothingDispatched();
});

it('puts the confirmation back on the queue for as long as the platform asks when rate limited', function (): void {
    Event::fake();

    fakeRateLimitedResponse(retryAfter: 17);

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 17);

    Event::assertNothingDispatched();
});

it('puts the confirmation back on the queue for a minute when rate limited without a retry after', function (): void {
    fakeRateLimitedResponse();

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 60);
});

it('retries the confirmation for as long as the platform accepts its timestamp', function (): void {
    $this->travelTo('2026-12-14 12:00:00');

    expect(new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->retryUntil())->toEqual(now()->addDays(30));
});

it('puts the confirmation back on the queue after a server error', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(['*' => Http::response('boom', 503)]);

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();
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

it('puts the confirmation back on the queue when the api is unreachable', function (int $attempt, int $delay): void {
    Event::fake();

    Http::fake(fn () => throw new ConnectionException('offline'));

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();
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

it('does not retry a confirmation the platform rejected as invalid', function (): void {
    Event::fake();

    Http::fake(['*' => Http::response(status: 422)]);

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(JourneyTrackerFailed::class, fn (JourneyTrackerFailed $event): bool => $event->status === 422);
});

it('reports a failed confirmation straight away when sending it fails for a reason other than the connection', function (): void {
    Event::fake();

    Http::fake(fn () => throw new RuntimeException('unexpected'));

    $job = new ConfirmPageViewJob(new QueuedConfirmationData('visit-abc'))->withFakeQueueInteractions();

    $job->handle();

    $job->assertNotReleased();

    Event::assertDispatched(
        JourneyTrackerFailed::class,
        fn (JourneyTrackerFailed $event): bool => $event->status === null
            && $event->exception instanceof RuntimeException,
    );
});
