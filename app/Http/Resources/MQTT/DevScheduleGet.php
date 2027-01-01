<?php

namespace App\Http\Resources\MQTT;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DevScheduleGet extends JsonResource
{
    public function toArray(Request $request)
    {
        $definition = $this->resource->definition();

        // The T5 models its own flat schedule (id/type/time/repeats); other
        // devices have no stored schedule here and must not be sent
        // placeholder feeding times.
        $schedule = method_exists($definition, 'toScheduleGet')
            ? $definition->toScheduleGet()
            : [];

        return [
            'msgType' => 0,
            'payload' => [
                'schedule' => $schedule,
                'dataType' => 'dev_schedule_get',
            ],
            'type' => sprintf('%s_data_get', $this->resource->device_type),
            'timestamp' => time(),
        ];
    }
}
