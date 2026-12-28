<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\AddWaterResetMessage;
use App\MQTT\Broker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AddWaterReset implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Broker::devices()->send(AddWaterResetMessage::send($this->device));
    }
}
