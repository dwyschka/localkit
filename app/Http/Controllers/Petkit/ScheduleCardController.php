<?php

namespace App\Http\Controllers\Petkit;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Backend for the companion Home Assistant `localkit_schedule` services used
 * by cristianchelu/dispenser-schedule-card (OpenPetBowl protocol).
 *
 * The card reads the entity attributes Localkit publishes over MQTT; every
 * action call from the card lands here and updates the same schedule/skip
 * tables as the panel/app endpoints, which in turn pushes a fresh `feed`
 * payload to the device.
 */
class ScheduleCardController extends Controller
{
    protected function authorize(Request $request): ?JsonResponse
    {
        $token = config('localkit.schedule_card.token');
        if (filled($token) && ! hash_equals((string) $token, (string) $request->header('X-Localkit-Token', ''))) {
            return $this->error('unauthorized', 401);
        }

        return null;
    }

    public function show(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        $device = $this->resolveDevice($device);
        if (! $device) {
            return $this->error('device not found', 404);
        }

        return response()->json([
            'result' => $device->definition()->toScheduleCard(),
            'error' => null,
        ]);
    }

    public function setSchedule(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->mutate($request, $device, function (Device $device, array $rows) {
            $this->writeRows($device, $rows);
        });
    }

    public function addEntry(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->mutate($request, $device, function (Device $device, array $current, array $payload) {
            $rows = $this->rowsFromDetailed($device, $current);
            $rows[] = $this->rowFromPayload($payload, $device);
            $this->writeRows($device, $rows);
        });
    }

    public function editEntry(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->mutate($request, $device, function (Device $device, array $current, array $payload) {
            $key = (string) ($payload['key'] ?? '');
            $rows = $this->rowsFromDetailed($device, $current);
            $found = false;
            foreach ($rows as $index => $row) {
                if (($row['key'] ?? null) === $key) {
                    $rows[$index] = [
                        ...$this->rowFromPayload($payload, $device),
                        'key' => $key,
                    ];
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                throw ValidationException::withMessages(['key' => 'schedule entry not found']);
            }
            $this->writeRows($device, $rows);
        });
    }

    public function removeEntry(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->mutate($request, $device, function (Device $device, array $current, array $payload) {
            $key = (string) ($payload['key'] ?? '');
            $rows = $this->rowsFromDetailed($device, $current);
            $before = count($rows);
            $rows = array_values(array_filter($rows, fn ($row) => ($row['key'] ?? null) !== $key));
            if (count($rows) === $before) {
                throw ValidationException::withMessages(['key' => 'schedule entry not found']);
            }
            $this->writeRows($device, $rows);
        });
    }

    public function skipToday(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->toggleToday($request, $device, true);
    }

    public function unskipToday(Request $request, string $device): JsonResponse
    {
        if ($denied = $this->authorize($request)) {
            return $denied;
        }

        return $this->toggleToday($request, $device, false);
    }

    protected function toggleToday(Request $request, string $deviceKey, bool $skip): JsonResponse
    {
        $device = $this->resolveDevice($deviceKey);
        if (! $device) {
            return $this->error('device not found', 404);
        }

        $definition = $device->definition();
        if (! method_exists($definition, 'scheduleCardDetailedRows')) {
            return $this->error('device has no schedule', 400);
        }

        $key = (string) $request->input('key', '');
        $match = null;
        foreach ($definition->scheduleCardDetailedRows() as $row) {
            if ($row['key'] === $key) {
                $match = $row;
                break;
            }
        }

        if (! $match) {
            $t = Device::scheduleTimeFromId($key);
            if ($t === null) {
                return $this->error('schedule entry not found', 404);
            }
            $match = ['item_id' => '', 't' => $t];
        }

        $scheduleKey = $device->configuration['schedule']['key'] ?? 'default';
        $today = Carbon::now();

        if ($skip) {
            $device->skipScheduleOccurrence(
                (string) ($match['item_id'] ?? ''),
                (int) ($match['t'] ?? 0),
                $today,
                $scheduleKey,
            );
        } else {
            $device->restoreScheduleOccurrence(
                (string) ($match['item_id'] ?? ''),
                (int) ($match['t'] ?? 0),
                $today,
                $scheduleKey,
            );
        }

        return $this->success($device);
    }

    protected function mutate(Request $request, string $deviceKey, callable $callback): JsonResponse
    {
        $device = $this->resolveDevice($deviceKey);
        if (! $device) {
            return $this->error('device not found', 404);
        }

        $definition = $device->definition();
        if (! method_exists($definition, 'scheduleCardDetailedRows')) {
            return $this->error('device has no schedule', 400);
        }

        try {
            $current = $definition->scheduleCardDetailedRows();
            if ($request->has('schedule')) {
                $rows = $request->input('schedule');
                if (! is_array($rows)) {
                    throw ValidationException::withMessages(['schedule' => 'schedule must be a list']);
                }
                $this->writeRows($device, $rows);
            } else {
                $callback($device, $current, $request->all());
            }
        } catch (ValidationException $e) {
            return response()->json([
                'result' => null,
                'error' => ['msg' => implode(' ', $e->validator->errors()->all()), 'code' => 422],
            ], 422);
        }

        return $this->success($device->fresh());
    }

    protected function success(Device $device): JsonResponse
    {
        return response()->json([
            'result' => $device->definition()->toScheduleCard(),
            'error' => null,
        ]);
    }

    protected function error(string $message, int $status): JsonResponse
    {
        return response()->json(['result' => null, 'error' => ['msg' => $message, 'code' => $status]], $status);
    }

    protected function resolveDevice(string $identifier): ?Device
    {
        return Device::query()
            ->where('serial_number', $identifier)
            ->orWhere('petkit_id', $identifier)
            ->when(is_numeric($identifier), fn ($q) => $q->orWhere('id', (int) $identifier))
            ->first();
    }

    /**
     * Convert Localkit's detailed rows to OpenPetBowl rows for mutation.
     */
    protected function rowsFromDetailed(Device $device, array $detailed): array
    {
        return array_map(fn (array $row) => [
            'key' => $row['key'],
            'hour' => $row['hour'],
            'minute' => $row['minute'],
            'values' => $row['values'],
            'weekdays' => $row['weekdays'],
        ], $detailed);
    }

    protected function rowFromPayload(array $payload, Device $device): array
    {
        $hour = (int) ($payload['hour'] ?? -1);
        $minute = (int) ($payload['minute'] ?? -1);
        $compartments = (int) (new \ReflectionClass($device->definition()))->getConstant('FEEDER_COUNT');

        $values = array_values(array_map('intval', (array) ($payload['values'] ?? [])));
        if ($compartments === 2) {
            if (count($values) !== 2) {
                $values = [($values[0] ?? 0), ($values[1] ?? 0)];
            }
        } else {
            $values = isset($values[0]) ? [$values[0]] : [($payload['amount'] ?? 0)];
        }

        $weekdays = $payload['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7];
        if ($weekdays === null) {
            $weekdays = [1, 2, 3, 4, 5, 6, 7];
        }
        $weekdays = array_values(array_unique(array_map('intval', (array) $weekdays)));

        return [
            'key' => isset($payload['key']) && $payload['key'] !== '' ? (string) $payload['key'] : null,
            'hour' => $hour,
            'minute' => $minute,
            'values' => $values,
            'weekdays' => $weekdays,
        ];
    }

    protected function writeRows(Device $device, array $rows): void
    {
        $definition = $device->definition();
        if (! method_exists($definition, 'scheduleCardDetailedRows')) {
            throw ValidationException::withMessages(['device' => 'device has no schedule']);
        }

        $compartments = (int) (new \ReflectionClass($definition))->getConstant('FEEDER_COUNT');
        if (count($rows) > 10) {
            throw ValidationException::withMessages(['schedule' => 'at most 10 entries are allowed']);
        }

        $groups = [];
        $seenTimes = [];

        foreach ($rows as $row) {
            $hour = (int) ($row['hour'] ?? -1);
            $minute = (int) ($row['minute'] ?? -1);
            if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
                throw ValidationException::withMessages(['time' => 'invalid hour/minute']);
            }
            $t = $hour * 3600 + $minute * 60;
            if (isset($seenTimes[$t])) {
                throw ValidationException::withMessages(['time' => 'duplicate feeding times are not allowed']);
            }
            $seenTimes[$t] = true;

            $values = array_values(array_map('intval', (array) ($row['values'] ?? [])));
            if ($compartments === 2) {
                $v1 = max(0, min(50, (int) ($values[0] ?? 0)));
                $v2 = max(0, min(50, (int) ($values[1] ?? 0)));
                if ($v1 === 0 && $v2 === 0) {
                    throw ValidationException::withMessages(['values' => 'at least one hopper must be greater than 0']);
                }
            } else {
                $max = ($device->device_type ?? '') === 'd3' ? 100 : 50;
                $v1 = max(1, min($max, (int) ($values[0] ?? 1)));
            }

            $weekdays = $row['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7];
            if ($weekdays === null) {
                $weekdays = [1, 2, 3, 4, 5, 6, 7];
            }
            $weekdays = array_values(array_unique(array_filter(array_map('intval', (array) $weekdays), fn ($d) => $d >= 1 && $d <= 7)));
            if (empty($weekdays)) {
                throw ValidationException::withMessages(['weekdays' => 'at least one weekday is required']);
            }

            $re = \App\Petkit\Devices\Concerns\HandlesFeederSchedule::isoWeekdaysToPetkitDays($weekdays);

            $item = [
                'id' => 'n_' . $t,
                't' => $t,
            ];
            if ($compartments === 2) {
                $item['a1'] = $v1;
                $item['a2'] = $v2;
            } else {
                $item['a'] = $v1;
            }

            if (! isset($groups[$re])) {
                $groups[$re] = ['re' => $re, 'it' => []];
            }
            $groups[$re]['it'][] = $item;
        }

        foreach ($groups as &$group) {
            usort($group['it'], fn ($a, $b) => $b['t'] <=> $a['t']);
        }
        unset($group);

        $groups = array_values($groups);
        $key = $device->configuration['schedule']['key'] ?? 'default';
        $device->syncSchedule($groups, $key);

        $configuration = $device->configuration;
        $configuration['schedule'] = [
            'key' => $key,
            'checksum' => md5(json_encode($groups)),
        ];
        $device->update(['configuration' => $configuration]);
    }
}
