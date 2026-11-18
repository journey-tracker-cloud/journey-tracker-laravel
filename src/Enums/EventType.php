<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Enums;

enum EventType: string
{
    case ScrolledIntoView = 'scrolled_into_view';
    case Typed = 'typed';
    case Clicked = 'clicked';
    case Other = 'other';
}
