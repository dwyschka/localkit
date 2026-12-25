<?php

namespace App\Http\Controllers\Api;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DeviceConnectedController
{

    public function __invoke(Request $request, string $serialNumber)
    {
        $device = Device::where('serial_number', $serialNumber)->firstOrFail();

        $connected = $request->json('connected') ?? 0;

        Log::info('[MQTT] Connection state reported', [
            'device' => $device->id,
            'connected' => (bool) $connected,
        ]);

        $device->update(['mqtt_connected' => (int)$connected]);

        return response()->noContent(200);
    }
}
