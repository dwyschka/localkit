<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\ServiceContinueMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ServiceContinue implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device, protected int $continueAction)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Broker::devices()->send(ServiceContinueMessage::send($this->device, $this->continueAction));
    }
}
