<?php

declare(strict_types=1);

use JourneyTracker\JourneyTrackerLaravel\Query\QueryResponse;

it('returns the value for a given alias via get()', function (): void {
    $response = new QueryResponse(['signups' => 42]);

    expect($response->get('signups'))->toBe(42);
});

it('returns the same value via magic __get', function (): void {
    $response = new QueryResponse(['signups' => 42]);

    expect($response->signups)->toBe(42);
});

it('returns the full data array via all()', function (): void {
    $data = ['signups' => 42, 'clicks' => 100];
    $response = new QueryResponse($data);

    expect($response->all())->toBe($data);
});

it('returns daily breakdown via all() as date-keyed rows', function (): void {
    $daily = [
        ['date' => '2024-01-01', 'clicks' => 5, 'views' => 10],
        ['date' => '2024-01-02', 'clicks' => 3, 'views' => 7],
    ];
    $response = new QueryResponse($daily);

    expect($response->all())->toBe($daily);
});

it('names the counts it does carry when asked for one it does not', function (): void {
    $response = new QueryResponse(['page_views' => 42, 'signups' => 7]);

    expect(fn (): int => $response->get('views'))
        ->toThrow(LogicException::class, 'This query has no count named [views]. It has: page_views, signups.');
});

it('names the counts it does carry when an unknown one is read as a property', function (): void {
    $response = new QueryResponse(['signups' => 7]);

    expect(fn (): int => $response->views)
        ->toThrow(LogicException::class, 'This query has no count named [views]. It has: signups.');
});

it('blows up when an alias is read off a daily response', function (): void {
    $response = new QueryResponse([
        ['date' => '2024-01-01', 'signups' => 5],
    ]);

    expect(fn (): int => $response->get('signups'))
        ->toThrow(LogicException::class, "get() can't read a daily result, use all() to read each day's row.");
});

it('still exposes daily rows through all()', function (): void {
    $rows = [['date' => '2024-01-01', 'signups' => 5]];

    expect(new QueryResponse($rows)->all())->toBe($rows);
});
