<?php

namespace App\Jobs;

use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\PropertySetMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpMqtt\Client\Contracts\MqttClient;

class SetProperty implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(protected Device $device, protected array $changes)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (empty($this->changes)) {
            return;
        }

        // The 'feed' payload carries a countdown to the next feeding, so it is
        // rebuilt only once the connection is open: connecting (TLS handshake
        // included) can take hundreds of ms, and would otherwise make it stale.
        Broker::devices()->using(function (MqttClient $mqtt) {
            if (array_key_exists('feed', $this->changes) && method_exists($this->device->definition(), 'toFeed')) {
                $this->changes['feed'] = $this->device->definition()->toFeed($this->device);
            }

            // PropertySetMessage::send() already accepts a multi-key array and
            // builds one message from it - splitting into one publish per key
            // just meant the device saw N separate property_set messages for a
            // save that changed N properties at once, instead of the one
            // combined message the real app/device firmware expects (and that
            // BLE devices already send via a single setMode() write).
            $message = PropertySetMessage::send($this->device, $this->changes);

            // Temporary timing instrumentation: microsecond-precision pair with
            // the '[Feeder] Feed payload computed' line above (HandlesFeederSchedule::
            // toFeed()) - diff the two to see how much gap actually survives
            // between 't'/nextTick being computed and the payload going out on
            // the wire. Remove once the staleness hypothesis is confirmed or
            // ruled out.
            Log::debug('[Device] Publishing properties', [
                'device' => $this->device->id,
                'properties' => array_keys($this->changes),
                'at' => now()->format('H:i:s.u'),
            ]);

            $mqtt->publish($message->getTopic(), $message->getMessage());
        });
    }
}
