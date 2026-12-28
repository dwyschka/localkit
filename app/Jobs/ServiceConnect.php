<?php

namespace App\Jobs;

use App\Models\BluetoothDevice;
use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\PropertySetMessage;
use App\MQTT\ServiceConnectMessage;
use App\MQTT\ServiceStartMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ServiceConnect implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device, protected BluetoothDevice $bluetoothDevice)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Broker::devices()->send(ServiceConnectMessage::send($this->device, $this->bluetoothDevice));
    }
}
