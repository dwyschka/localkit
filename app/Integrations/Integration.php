<?php

namespace App\Integrations;

use App\Events\DeviceActivity;
use App\Events\DeviceUpdated;

/**
 * An optional smart-home integration (Home Assistant, Homey, ...).
 *
 * Integrations are listed in config('localkit.integrations') and only ever
 * called through IntegrationDispatcher, which skips disabled ones and contains
 * anything they throw - an integration may fail, the core never notices.
 */
interface Integration
{
    /** Configured and switched on. Should be cheap: checked on every event. */
    public function enabled(): bool;

    public function deviceUpdated(DeviceUpdated $event): void;

    public function deviceActivity(DeviceActivity $event): void;
}
