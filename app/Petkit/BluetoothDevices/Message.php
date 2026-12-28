<?php

namespace App\Petkit\BluetoothDevices;

use stdClass;
use App\Models\BluetoothDevice;
use Illuminate\Support\Facades\Log;

class Message
{

    public static function handleProxyMessage(stdClass $message)
    {
        Log::debug('[BLE] Message received', ['message' => $message]);
        $btDevice = BluetoothDevice::where('mac', $message->device->mac)->first();

        if(!$btDevice) {
            Log::warning('[BLE] Message from an unknown device ignored', ['mac' => $message->device->mac]);
            return;
        }
        if(!($btDevice->device() instanceof HasParserInterface)) {
            Log::warning('[BLE] No parser for this device, message ignored', ['bluetooth_device' => $btDevice->id]);
            return;
        }

        $btDevice->device()->handleMessage($message->payload[0]);
    }
}
