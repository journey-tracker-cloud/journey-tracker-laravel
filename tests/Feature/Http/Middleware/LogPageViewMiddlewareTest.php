<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use JourneyTracker\JourneyTrackerLaravel\Http\Middleware\LogPageViewMiddleware;
use JourneyTracker\JourneyTrackerLaravel\JourneyTracker;
use JourneyTracker\JourneyTrackerLaravel\Support\TrackerScript;

it('logs a page view carrying the full payload', function (): void {
    fakePageViewEndpoint();

    Route::middleware(['web', LogPageViewMiddleware::class])
        ->get('/blog/my-post', fn (): string => 'ok')
        ->name('blog.show');

    $this->withHeader('User-Agent', 'JourneyBot/1.0')->get('/blog/my-post')->assertOk();

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return $data['path'] === 'blog/my-post'
            && $data['route'] === 'blog.show'
            && $data['route_path'] === 'blog/my-post'
            && $data['user_agent'] === 'JourneyBot/1.0'
            && is_string($data['visit_id'])
            && $data['visit_id'] !== ''
            && is_int($data['timestamp']);
    });
});

it('sends only the allowed query string parameters', function (): void {
    config(['journey-tracker-laravel.track-query-strings' => ['page', 'freeFrom']]);

    fakePageViewEndpoint();

    trackedRoute('/recipes', fn (): string => 'ok');

    $this->get('/recipes?page=3&freeFrom[]=egg&freeFrom[]=dairy&fbclid=abc')->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->data()['path'] === 'recipes'
        && $request->data()['query'] === ['freeFrom' => ['egg', 'dairy'], 'page' => '3']);
});

it('sends a null query when the request has no allowed query string parameters', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/recipes', fn (): string => 'ok');

    $this->get('/recipes?utm_source=newsletter')->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->data()['query'] === null);
});

it('sends a null route but still sends the route path for an unnamed route', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog');

    Http::assertSent(fn (Request $request): bool => $request->data()['route'] === null
        && $request->data()['route_path'] === 'blog');
});

it('sends the route pattern as the route path, not the path that was visited', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog/{post}', fn (): string => 'ok');

    $this->get('/blog/my-post');

    Http::assertSent(fn (Request $request): bool => $request->data()['path'] === 'blog/my-post'
        && $request->data()['route_path'] === 'blog/{post}');
});

it('stamps the page view with the current time', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $before = time();

    $this->get('/blog');

    Http::assertSent(fn (Request $request): bool => $request->data()['timestamp'] >= $before
        && $request->data()['timestamp'] <= time());
});

it('logs nothing for a route excluded by dont-track', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    fakePageViewEndpoint();

    trackedRoute('/cs-adm/dashboard', fn (): string => 'ok');

    $this->get('/cs-adm/dashboard')->assertOk();

    Http::assertNothingSent();
});

it('logs nothing when tracking is disabled', function (): void {
    config(['journey-tracker-laravel.enabled' => false]);

    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog')->assertOk();

    Http::assertNothingSent();
});

it('logs nothing for a request that is not a GET', function (): void {
    fakePageViewEndpoint();

    Route::middleware(['web', LogPageViewMiddleware::class])->post('/blog', fn (): string => 'ok');

    $this->post('/blog')->assertOk();

    Http::assertNothingSent();
});

it('forwards the navigation headers the browser sent', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->withHeaders([
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-User' => '?1',
    ])->get('/blog')->assertOk();

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return $data['sec_fetch_mode'] === 'navigate'
            && $data['sec_fetch_dest'] === 'document'
            && $data['sec_fetch_user'] === '?1';
    });
});

it('sends the navigation headers as null when the browser sent none', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog')->assertOk();

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return $data['sec_fetch_mode'] === null
            && $data['sec_fetch_dest'] === null
            && $data['sec_fetch_user'] === null;
    });
});

it('logs nothing for a prerender, which sends the same navigation headers as a real visit', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->withHeaders([
        'Sec-Purpose' => 'prerender',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
    ])->get('/blog')->assertOk();

    Http::assertNothingSent();
});

it('logs nothing for a prefetch', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->withHeader('Purpose', 'prefetch')->get('/blog')->assertOk();

    Http::assertNothingSent();
});

it('logs nothing for an inertia partial reload', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->withHeader('X-Inertia-Partial-Component', 'Blog/Index')->get('/blog')->assertOk();

    Http::assertNothingSent();
});

it('lets the response through untouched when the request is not tracked', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => 'the page');

    $response = $this->get('/cs-adm/dashboard');

    expect($response->getContent())->toBe('the page')
        ->and($response->headers->has('X-Journey-Token'))->toBeFalse();
});

it('sends the identical token in the response header and the page body', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(JourneyTracker::class)->token() ?? 'null');

    $response = $this->get('/blog');

    expect($response->headers->get('X-Journey-Token'))->toBe($response->getContent());
});

it('sets a header that decrypts to the request visit and path even when nobody reads the token', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog/my-post', fn (): string => 'ok');

    $header = $this->get('/blog/my-post')->headers->get('X-Journey-Token');

    expect(Crypt::decrypt((string) $header))->toHaveKey('path', 'blog/my-post');
});

it('returns the same value from the deprecated middleware accessor', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => LogPageViewMiddleware::getToken() === app(JourneyTracker::class)->token()
        ? 'same'
        : 'different');

    expect($this->get('/blog')->getContent())->toBe('same');
});

it('returns null from the deprecated accessor when the request is not tracked', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => LogPageViewMiddleware::getToken() ?? 'null');

    expect($this->get('/cs-adm/dashboard')->getContent())->toBe('null');
});

it('does not consume the new visit key when it declines to count a request', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog', ['Purpose' => 'prefetch'])->assertOk();

    Http::assertNothingSent();

    $this->get('/blog')->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->data()['visit_key_was_new'] === true);
});

it('hands a token back on a request it declined to count', function (array $headers): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog')->assertOk();

    $response = $this->withHeaders($headers)->get('/blog');

    expect($response->headers->has('X-Journey-Token'))->toBeTrue();
})->with([
    'a prefetch' => [['Purpose' => 'prefetch']],
    'a prerender' => [['Sec-Purpose' => 'prerender']],
    'an inertia partial reload' => [['X-Inertia-Partial-Component' => 'Blog/Index']],
]);

it('still hands back no token for a path the app asked us not to track', function (): void {
    fakePageViewEndpoint();

    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/blog', fn (): string => 'ok');
    trackedRoute('/cs-adm/dashboard', fn (): string => 'ok');

    $this->get('/blog')->assertOk();

    expect($this->get('/cs-adm/dashboard')->headers->has('X-Journey-Token'))->toBeFalse();
});

it('reports the visit key as freshly minted on a first request and reused on the next', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog');
    $this->get('/blog');

    $recorded = Http::recorded();

    expect($recorded[0][0]->data()['visit_key_was_new'])->toBeTrue()
        ->and($recorded[1][0]->data()['visit_key_was_new'])->toBeFalse()
        ->and($recorded[1][0]->data()['visit_id'])->toBe($recorded[0][0]->data()['visit_id']);
});

it('tells the platform a confirmation is coming when the layout rendered the script', function (): void {
    fakePageViewEndpoint();

    Route::middleware(['web', LogPageViewMiddleware::class])
        ->get('/blog', fn (): string => app(TrackerScript::class)->render());

    $this->get('/blog');

    Http::assertSent(fn (Request $request): bool => $request->data()['confirmation_expected'] === true);
});

it('tells the platform no confirmation is coming when the layout has no script', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    $this->get('/blog');

    Http::assertSent(fn (Request $request): bool => $request->data()['confirmation_expected'] === false);
});

it('keeps the visit across a logout that invalidates the session', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');

    Route::middleware(['web', LogPageViewMiddleware::class])->get('/logout', function (): string {
        session()->invalidate();

        return 'ok';
    });

    $this->get('/blog');
    $this->get('/logout');
    $this->get('/blog');

    $recorded = Http::recorded();

    expect($recorded[2][0]->data()['visit_id'])->toBe($recorded[0][0]->data()['visit_id'])
        ->and($recorded[2][0]->data()['visit_key_was_new'])->toBeFalse();
});
