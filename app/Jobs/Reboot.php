<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\RebootMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class Reboot implements ShouldQueue
{
    use Queueable;

    public function __construct(protected Device $device)
    {
    }

    public function handle(): void
    {
        Broker::devices()->send(RebootMessage::send($this->device));
    }
}