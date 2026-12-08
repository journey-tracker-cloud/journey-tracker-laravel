<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\Enums\EventType;
use JourneyTracker\JourneyTrackerLaravel\Facades\JourneyTracker as JourneyTrackerFacade;
use JourneyTracker\JourneyTrackerLaravel\JourneyTracker;
use JourneyTracker\JourneyTrackerLaravel\Query\QueryBuilder;
use Livewire\LivewireManager;
use Mockery\MockInterface;

it('exposes a token during a tracked request', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->token() ?? 'null');

    expect($this->get('/blog')->getContent())->not->toBe('null');
});

it('returns the same token from two separately resolved instances', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->token() === app(JourneyTracker::class)->token()
        ? 'same'
        : 'different');

    expect($this->get('/blog')->getContent())->toBe('same');
});

it('has no token on a route excluded by dont-track', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => app(JourneyTracker::class)->token() ?? 'null');

    expect($this->get('/cs-adm/dashboard')->getContent())->toBe('null');
});

it('does not leak a token into a later request that never ran the middleware', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->token() ?? 'null');
    untrackedRoute('/standalone', fn (): string => app(JourneyTracker::class)->token() ?? 'null');

    expect($this->get('/blog')->getContent())->not->toBe('null')
        ->and($this->get('/standalone')->getContent())->toBe('null');
});

it('reports isTracking as true on a tracked route', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->isTracking() ? 'yes' : 'no');

    expect($this->get('/blog')->getContent())->toBe('yes');
});

it('reports isTracking as false on an excluded route', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => app(JourneyTracker::class)->isTracking() ? 'yes' : 'no');

    expect($this->get('/cs-adm/dashboard')->getContent())->toBe('no');
});

it('exposes the visit id of a tracked request', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->visitId() ?? 'null');

    expect($this->get('/blog')->getContent())->not->toBe('null');
});

it('has a null visit id when the request is not tracked', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => app(JourneyTracker::class)->visitId() ?? 'null');

    expect($this->get('/cs-adm/dashboard')->getContent())->toBe('null');
});

it('returns a query builder from query()', function (): void {
    expect(app(JourneyTracker::class)->query())->toBeInstanceOf(QueryBuilder::class);
});

it('tags the journey of a tracked request with the tracked visit id', function (): void {
    fakeAllEndpoints();

    trackedRoute('/checkout/complete', function (): string {
        JourneyTrackerFacade::tag('Shop Purchase');

        return app(JourneyTracker::class)->visitId() ?? 'null';
    });

    $visitId = $this->get('/checkout/complete')->getContent();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/tag')
        && $request->data() === ['session_id' => $visitId, 'tag' => 'Shop Purchase']);
});

it('tags from a post request using the visit already in the session', function (): void {
    fakeAllEndpoints();

    trackedRoute('/article', fn (): string => app(JourneyTracker::class)->visitId() ?? 'null');
    trackedPostRoute('/comments', function (): string {
        app(JourneyTracker::class)->tag('Comment Posted');

        return 'ok';
    });

    $visitId = $this->get('/article')->getContent();

    $this->post('/comments')->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/tag')
        && $request->data() === ['session_id' => $visitId, 'tag' => 'Comment Posted']);
});

it('tags nothing when the request is not being tracked', function (): void {
    fakeTagEndpoint();

    untrackedRoute('/checkout/complete', function (): string {
        app(JourneyTracker::class)->tag('Shop Purchase');

        return 'ok';
    });

    $this->get('/checkout/complete')->assertOk();

    Http::assertNothingSent();
});

it('tags identically whether called on the facade or the resolved instance', function (string $caller): void {
    fakeAllEndpoints();

    trackedRoute('/checkout/complete', function () use ($caller): string {
        $caller === 'facade'
            ? JourneyTrackerFacade::tag('Shop Purchase')
            : app(JourneyTracker::class)->tag('Shop Purchase');

        return 'ok';
    });

    $this->get('/checkout/complete');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/tag')
        && $request->data()['tag'] === 'Shop Purchase');
})->with(['facade', 'instance']);

it('passes the tag through verbatim', function (string $tag): void {
    fakeAllEndpoints();

    trackedRoute('/checkout/complete', function () use ($tag): string {
        app(JourneyTracker::class)->tag($tag);

        return 'ok';
    });

    $this->get('/checkout/complete');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/tag')
        && $request->data()['tag'] === $tag);
})->with([
    'Shop Purchase',
    'trial-started',
    'Café ☕ signup',
    'plan: "pro" & annual',
    '0',
]);

it('sends an event for the page being viewed', function (): void {
    fakeAllEndpoints();

    trackedRoute('/pricing', function (): string {
        JourneyTrackerFacade::event(EventType::Clicked, 'Pricing/PlanCard', ['title' => 'Starter'], sensitive: true);

        return app(JourneyTracker::class)->visitId() ?? 'null';
    });

    $visitId = $this->get('/pricing')->getContent();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->data()['session_id'] === $visitId
        && $request->data()['path'] === 'pricing'
        && $request->data()['event_type'] === 'clicked'
        && $request->data()['event_identifier'] === 'Pricing/PlanCard'
        && $request->data()['data'] === ['title' => 'Starter']
        && $request->data()['sensitive'] === true);
});

it('sends an event from a post request using the visit already in the session', function (): void {
    fakeAllEndpoints();

    trackedRoute('/article', fn (): string => app(JourneyTracker::class)->visitId() ?? 'null');
    trackedPostRoute('/comments', function (): string {
        app(JourneyTracker::class)->event(EventType::Typed, 'Comment/Body', ['value' => 'Nice post']);

        return 'ok';
    });

    $visitId = $this->get('/article')->getContent();

    $this->post('/comments')->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->data()['session_id'] === $visitId
        && $request->data()['path'] === 'comments');
});

it('sends no event when there is no visit', function (): void {
    fakeEventEndpoint();

    untrackedRoute('/pricing', function (): string {
        app(JourneyTracker::class)->event(EventType::Clicked, 'Pricing/PlanCard');

        return 'ok';
    });

    $this->get('/pricing')->assertOk();

    Http::assertNothingSent();
});

it('sends no event from a page excluded by dont-track', function (): void {
    fakeAllEndpoints();
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/blog', fn (): string => 'ok');
    trackedRoute('/cs-adm/dashboard', function (): string {
        app(JourneyTracker::class)->event(EventType::Clicked, 'Admin/Refresh');

        return 'ok';
    });

    $this->get('/blog')->assertOk();
    $this->get('/cs-adm/dashboard')->assertOk();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event'));
});

it('sends no event once tracking is switched off', function (): void {
    fakeAllEndpoints();

    trackedRoute('/article', fn (): string => 'ok');
    trackedPostRoute('/comments', function (): string {
        app(JourneyTracker::class)->event(EventType::Clicked, 'Comment/Submit');

        return 'ok';
    });

    $this->get('/article')->assertOk();

    config(['journey-tracker-laravel.enabled' => false]);

    $this->post('/comments')->assertOk();

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event'));
});

it('sends a livewire event against the page the component is on', function (): void {
    require_once __DIR__ . '/../Fixtures/LivewireManager.php';

    fakeAllEndpoints();

    trackedRoute('/article', fn (): string => 'ok');
    trackedPostRoute('/livewire/update', function (): string {
        app(JourneyTracker::class)->event(EventType::Clicked, 'Billing/ChangePlan');

        return 'ok';
    });

    $this->get('/article')->assertOk();

    $this->mock(LivewireManager::class, fn (MockInterface $mock) => $mock
        ->shouldReceive('isLivewireRequest')
        ->andReturnTrue()
        ->shouldReceive('originalPath')
        ->andReturn('/team/acme/billing'));

    $this->post('/livewire/update')->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->data()['path'] === 'team/acme/billing');
});

it('uses the request path when livewire is installed but this is not a livewire request', function (): void {
    require_once __DIR__ . '/../Fixtures/LivewireManager.php';

    fakeAllEndpoints();

    trackedRoute('/article', fn (): string => 'ok');
    trackedPostRoute('/comments', function (): string {
        app(JourneyTracker::class)->event(EventType::Clicked, 'Comment/Submit');

        return 'ok';
    });

    $this->get('/article')->assertOk();

    $this->mock(LivewireManager::class, fn (MockInterface $mock) => $mock
        ->shouldReceive('isLivewireRequest')
        ->andReturnFalse());

    $this->post('/comments')->assertOk();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->data()['path'] === 'comments');
});

it('sends events identically whether called on the facade or the resolved instance', function (string $caller): void {
    fakeAllEndpoints();

    trackedRoute('/pricing', function () use ($caller): string {
        $caller === 'facade'
            ? JourneyTrackerFacade::event(EventType::Clicked, 'Pricing/PlanCard')
            : app(JourneyTracker::class)->event(EventType::Clicked, 'Pricing/PlanCard');

        return 'ok';
    });

    $this->get('/pricing');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/event')
        && $request->data()['event_identifier'] === 'Pricing/PlanCard');
})->with(['facade', 'instance']);
