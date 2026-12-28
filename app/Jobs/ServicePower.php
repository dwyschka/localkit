<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\ServicePowerMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ServicePower implements ShouldQueue
{
    use Queueable;

    public function __construct(protected Device $device, protected int $powerAction)
    {
    }

    public function handle(): void
    {
        Broker::devices()->send(ServicePowerMessage::send($this->device, $this->powerAction));
    }
}
