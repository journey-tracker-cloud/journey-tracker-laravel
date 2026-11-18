<?php

declare(strict_types=1);

use Illuminate\Foundation\Vite;
use JourneyTracker\JourneyTrackerLaravel\Support\TrackerScript;

it('renders nothing when the request is not tracked', function (): void {
    config(['journey-tracker-laravel.dont-track' => ['cs-adm/*']]);

    trackedRoute('/cs-adm/dashboard', fn (): string => app(TrackerScript::class)->render());

    expect($this->get('/cs-adm/dashboard')->getContent())->toBe('');
});

it('renders nothing on a page we saw but did not count, even though it has a token', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => 'ok');
    trackedRoute('/recipes', fn (): string => app(TrackerScript::class)->render());

    $this->get('/blog')->assertOk();

    $response = $this->get('/recipes', ['Purpose' => 'prefetch']);

    expect($response->headers->has('X-Journey-Token'))->toBeTrue()
        ->and($response->getContent())->toBe('');
});

it('wraps the script in a script tag', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect($this->get('/blog')->getContent())
        ->toStartWith('<script>')
        ->toEndWith('</script>');
});

it('calls the packaged script with its config', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    $packaged = rtrim((string) file_get_contents(__DIR__ . '/../../../resources/dist/tracker.min.js'), ";\n");

    expect($this->get('/blog')->getContent())
        ->toStartWith("<script>{$packaged}(JSON.parse('")
        ->toEndWith("'));</script>");
});

it('follows history changes, back navigation and restored pages', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect($this->get('/blog')->getContent())
        ->toContain('pushState')
        ->toContain('replaceState')
        ->toContain('popstate')
        ->toContain('pageshow');
});

it('passes the current request token', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    $response = $this->get('/blog');

    expect(trackerScriptConfig((string) $response->getContent())['token'])
        ->toBe($response->headers->get('X-Journey-Token'));
});

it('passes the packaged endpoints by default', function (): void {
    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect(trackerScriptConfig((string) $this->get('/blog')->getContent()))
        ->heartbeat->toBe('/journey-tracker-api/heartbeat')
        ->confirm->toBe('/journey-tracker-api/confirm');
});

it('passes the configured endpoints', function (): void {
    config([
        'journey-tracker-laravel.heartbeat-endpoint' => 'custom/beat',
        'journey-tracker-laravel.confirm-endpoint' => 'custom/confirm',
    ]);

    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect(trackerScriptConfig((string) $this->get('/blog')->getContent()))
        ->heartbeat->toBe('/custom/beat')
        ->confirm->toBe('/custom/confirm');
});

it('falls back to the packaged endpoints when the published config predates the keys', function (): void {
    $config = config()->array('journey-tracker-laravel');

    unset($config['heartbeat-endpoint'], $config['confirm-endpoint']);

    config(['journey-tracker-laravel' => $config]);

    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect(trackerScriptConfig((string) $this->get('/blog')->getContent()))
        ->heartbeat->toBe('/journey-tracker-api/heartbeat')
        ->confirm->toBe('/journey-tracker-api/confirm');
});

it('passes the tracked query string patterns', function (): void {
    config(['journey-tracker-laravel.track-query-strings' => ['page', '*Page']]);

    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect(trackerScriptConfig((string) $this->get('/blog')->getContent())['query'])
        ->toBe(['^page$', '^.*Page$']);
});

it('adds the csp nonce to the script tag when one is set', function (): void {
    app(Vite::class)->useCspNonce('a1b2c3');

    fakePageViewEndpoint();

    trackedRoute('/blog', fn (): string => app(TrackerScript::class)->render());

    expect($this->get('/blog')->getContent())->toStartWith('<script nonce="a1b2c3">');
});
