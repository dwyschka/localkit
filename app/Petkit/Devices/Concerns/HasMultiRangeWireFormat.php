<?php

namespace App\Petkit\Devices\Concerns;

use App\DTOs\MultiRangeDTO;

/**
 * Shared normalisation for MultiRangeDTO / admin-form ranges.
 *
 * The admin repeaters store ranges as {from,till} objects, the DTOs wrap them
 * under a `ranges` list, and older configs sometimes contain plain [from,till]
 * pairs. The firmware's dev_multi_config / dev_device_info payloads want plain
 * [from,till] pairs (or, for camera working time, `{enable,rpt,time}` objects).
 */
trait HasMultiRangeWireFormat
{
    protected function rangePairs(mixed $range): array
    {
        if (is_string($range)) {
            $range = json_decode($range, true);
        }

        if ($range instanceof MultiRangeDTO) {
            $range = $range->ranges;
        }

        if (is_array($range) && array_key_exists('ranges', $range)) {
            $range = $range['ranges'];
        }

        if (! is_array($range)) {
            return [];
        }

        $pairs = [];
        foreach ($range as $item) {
            if (is_array($item) && array_key_exists('from', $item) && array_key_exists('till', $item)) {
                $pairs[] = [(int) $item['from'], (int) $item['till']];
            } elseif (is_array($item) && array_key_exists(0, $item) && array_key_exists(1, $item)) {
                $pairs[] = [(int) $item[0], (int) $item[1]];
            }
        }

        return $pairs;
    }

    protected function firstRange(mixed $range, array $fallback = [0, 1440]): array
    {
        return $this->rangePairs($range)[0] ?? $fallback;
    }

    protected function cameraRangeObjects(mixed $range): array
    {
        if (is_string($range)) {
            $range = json_decode($range, true);
        }

        if ($range instanceof MultiRangeDTO) {
            $range = $range->ranges;
        }

        if (is_array($range) && array_key_exists('ranges', $range)) {
            $range = $range['ranges'];
        }

        if (! is_array($range)) {
            return [];
        }

        // Preserve the object shape (including its weekday rpt) if the stored
        // config still has it. Otherwise the admin form's simple from/till
        // pairs apply to every day.
        $objects = [];
        $hasObjectShape = false;
        foreach ($range as $item) {
            if (is_array($item) && (array_key_exists('time', $item) || array_key_exists('rpt', $item))) {
                $hasObjectShape = true;
                break;
            }
        }

        if ($hasObjectShape) {
            foreach ($range as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $objects[] = [
                    'enable' => (int) ($item['enable'] ?? 1),
                    'rpt' => (string) ($item['rpt'] ?? '1,2,3,4,5,6,7'),
                    'time' => $this->rangePairs($item['time'] ?? []),
                ];
            }

            return $objects;
        }

        $pairs = $this->rangePairs($range);

        return $pairs === [] ? [] : [[
            'enable' => 1,
            'rpt' => '1,2,3,4,5,6,7',
            'time' => $pairs,
        ]];
    }

    protected function wrappedRange(string $key, mixed $range): string
    {
        return json_encode([$key => $this->rangePairs($range)]);
    }

    protected function wrappedCameraRange(string $key, mixed $range): string
    {
        return json_encode([$key => $this->cameraRangeObjects($range)]);
    }
}
