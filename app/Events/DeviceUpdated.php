<?php

namespace App\Events;

use App\Models\BluetoothDevice;
use App\Models\Device;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A device's stored state or configuration changed.
 */
class DeviceUpdated
{
    use Dispatchable;

    public function __construct(
        public Device|BluetoothDevice $device,
    ) {
    }
}
