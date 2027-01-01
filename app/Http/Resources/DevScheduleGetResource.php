<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class DevScheduleGetResource extends PetkitHttpResource
{
    public static $wrap = 'result';

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $definition = $this->resource->definition();

        // Device types that model their own schedule (currently the T5,
        // whose ctrl uses flat id/type/time/repeats rows) answer this
        // themselves. Everything else has no stored schedule to report -
        // answer empty rather than inventing placeholder feeding times.
        if (method_exists($definition, 'toScheduleGet')) {
            return $definition->toScheduleGet();
        }

        return [];
    }
}
