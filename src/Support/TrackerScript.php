<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Support;

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Js;

/**
 * @internal
 */
class TrackerScript
{
    public function __construct(
        protected TrackedRequest $trackedRequest,
        protected TrackedQuery $trackedQuery,
        protected Vite $vite,
    ) {
        //
    }

    public function render(): string
    {
        $token = $this->trackedRequest->token();

        if ($token === null) {
            return '';
        }

        $this->trackedRequest->expectConfirmation();

        $config = Js::from([
            'token' => $token,
            'heartbeat' => '/' . config()->string('journey-tracker-laravel.heartbeat-endpoint', 'journey-tracker-api/heartbeat'),
            'confirm' => '/' . config()->string('journey-tracker-laravel.confirm-endpoint', 'journey-tracker-api/confirm'),
            'query' => $this->trackedQuery->scriptPatterns(),
        ]);

        $nonce = $this->vite->cspNonce();
        $nonceAttribute = $nonce === null ? '' : ' nonce="' . e($nonce) . '"';

        return "<script{$nonceAttribute}>" . self::source() . "({$config});</script>";
    }

    protected static function source(): string
    {
        return once(fn (): string => rtrim(File::get(__DIR__ . '/../../resources/dist/tracker.min.js'), ";\n"));
    }
}
