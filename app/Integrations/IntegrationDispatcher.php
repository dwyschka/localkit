<?php

namespace App\Integrations;

use App\Events\DeviceActivity;
use App\Events\DeviceUpdated;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fans device events out to every enabled integration. Each integration runs
 * isolated: one that is misconfigured or unreachable is logged and skipped,
 * and neither the others nor the device handling that fired the event are
 * affected.
 */
class IntegrationDispatcher
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            DeviceUpdated::class => 'deviceUpdated',
            DeviceActivity::class => 'deviceActivity',
        ];
    }

    public function deviceUpdated(DeviceUpdated $event): void
    {
        $this->each(fn (Integration $integration) => $integration->deviceUpdated($event));
    }

    public function deviceActivity(DeviceActivity $event): void
    {
        $this->each(fn (Integration $integration) => $integration->deviceActivity($event));
    }

    private function each(callable $call): void
    {
        foreach (config('localkit.integrations', []) as $class) {
            try {
                $integration = app($class);

                if ($integration->enabled()) {
                    $call($integration);
                }
            } catch (Throwable $e) {
                Log::error('[Integration] Handling an event failed', [
                    'integration' => $class,
                    'exception' => $e,
                ]);
            }
        }
    }
}
