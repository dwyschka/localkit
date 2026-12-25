<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\PropertySetMessage;
use App\MQTT\ServiceEndMessage;
use App\MQTT\ServiceStartMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ServiceEnd implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device, protected int $endAction)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Broker::devices()->send(ServiceEndMessage::send($this->device, $this->endAction));
    }
}
