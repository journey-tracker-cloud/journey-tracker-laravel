<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Http\Controllers;

use Illuminate\Http\Response;
use JourneyTracker\JourneyTrackerLaravel\Http\Requests\EventStoreRequest;
use JourneyTracker\JourneyTrackerLaravel\JourneyTracker;

/**
 * @internal
 */
class EventStoreController
{
    public function __invoke(EventStoreRequest $request, JourneyTracker $journeyTracker): Response
    {
        $journeyTracker->dispatchEvent($request->toData());

        return response()->noContent();
    }
}
