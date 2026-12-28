<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\PropertySetMessage;
use App\MQTT\ServiceStartMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ServiceStart implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device, protected int $startAction)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Broker::devices()->send(ServiceStartMessage::send($this->device, $this->startAction));
    }
}
