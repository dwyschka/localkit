<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\DiscernMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishDiscernUpdate implements ShouldQueue
{
    use Queueable;

    /**
     * Device types with a pet_discern/post MQTT handler (see
     * DevDiscernPicController's docblock - confirmed on both D4SH and W7H).
     */
    public const DISCERN_CAPABLE_DEVICE_TYPES = ['d4sh', 'w7h', 't5', 't6'];

    public function __construct(protected Device $device)
    {
    }

    public function handle(): void
    {
        Broker::devices()->send(DiscernMessage::send($this->device));
    }

    /**
     * Dispatched whenever a pet gets a new photo (see Pet::syncImages()) so
     * every discern-capable device re-fetches dev_discern_pic instead of
     * waiting for its own periodic refresh. Sent right away, as no queue
     * worker runs; a dead broker must not fail saving the pet.
     */
    public static function dispatchForAllDevices(): void
    {
        try {
            Device::query()
                ->whereIn('device_type', self::DISCERN_CAPABLE_DEVICE_TYPES)
                ->each(fn (Device $device) => self::dispatchSync($device));
        } catch (Throwable $e) {
            Log::error('[Device] Announcing new pet photos failed', ['exception' => $e]);
        }
    }
}
