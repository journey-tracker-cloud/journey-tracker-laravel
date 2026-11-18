<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Enums;

enum IngestType: string
{
    case PageView = 'page_view';
    case PageViewConfirmation = 'page_view_confirmation';
    case Event = 'event';
    case Tag = 'tag';
}
