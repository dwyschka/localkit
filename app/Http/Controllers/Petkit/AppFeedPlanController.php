<?php

namespace App\Http\Controllers\Petkit;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * PetKit app (cloud) daily-feed endpoints, mirroring the shapes the Android
 * app calls on d3/d4/d4h/d4sh (`removeDailyFeed`, `restoreDailyFeed` and the
 * dailyFeeds list).
 *
 * The actual device protocol has no "skip" flag: the cloud only changes the
 * `latest[]` countdown list it pushes in the `feed` property (and returns
 * from /dev_feed_get). Localkit keeps the skipped occurrences in
 * device_schedule_skips and excludes them in Time::calculateLatest(), so the
 * device skips exactly one occurrence and future days keep their schedule.
 */
class AppFeedPlanController extends Controller
{
    public function removeDailyFeed(Request $request, string $deviceType = ''): JsonResponse
    {
        return $this->toggleDailyFeed($request, $deviceType, true);
    }

    public function restoreDailyFeed(Request $request, string $deviceType = ''): JsonResponse
    {
        return $this->toggleDailyFeed($request, $deviceType, false);
    }

    protected function toggleDailyFeed(Request $request, string $deviceType, bool $skip): JsonResponse
    {
        $device = $this->resolveDevice($request->input('deviceId'), $deviceType);
        if (! $device) {
            return response()->json(['result' => null, 'error' => ['msg' => 'device not found', 'code' => 404]]);
        }

        $id = (string) $request->input('id', '');
        $day = $request->input('day');
        if (($day === null || $day === '') && preg_match('/^s_(\d{8})_\d+$/', $id, $m)) {
            $day = $m[1];
        }
        $day = Device::normalizeScheduleDay($day ?: Carbon::now());

        $key = $device->configuration['schedule']['key'] ?? 'default';
        $item = $device->findScheduleItem($id, $key, $day);

        if (! $item) {
            return response()->json(['result' => null, 'error' => ['msg' => 'schedule item not found', 'code' => 404]]);
        }

        $itemId = (string) ($item['id'] ?? '');
        $t = (int) ($item['t'] ?? 0);

        if ($skip) {
            $device->skipScheduleOccurrence($itemId, $t, $day, $key);
        } else {
            $device->restoreScheduleOccurrence($itemId, $t, $day, $key);
        }

        return response()->json(['result' => 'success', 'error' => null]);
    }

    public function dailyFeeds(Request $request, string $deviceType = ''): JsonResponse
    {
        $device = $this->resolveDevice($request->input('deviceId'), $deviceType);
        if (! $device) {
            return response()->json(['result' => null, 'error' => ['msg' => 'device not found', 'code' => 404]]);
        }

        $day = Device::normalizeScheduleDay($request->input('day') ?: Carbon::now());
        $date = Carbon::createFromFormat('Ymd', $day)->startOfDay();
        $weekday = ($date->dayOfWeek + 1) . '';
        $key = $device->configuration['schedule']['key'] ?? 'default';
        $skips = $device->skippedScheduleOccurrences($key);

        $items = [];
        foreach ($device->scheduleGroups($key) as $group) {
            $days = array_filter(array_map('trim', explode(',', (string) ($group['re'] ?? ''))));
            if (! in_array($weekday, $days, true)) {
                continue;
            }

            foreach ($group['it'] as $item) {
                $t = (int) ($item['t'] ?? 0);
                $skipped = \App\Helpers\Time::isOccurrenceSkipped($item, $day, $skips);

                $payload = [
                    'id' => 'd' . $t,
                    'time' => $t,
                    'src' => 2,
                    'status' => $skipped ? 1 : 0,
                    'isExecuted' => 0,
                    'isNeedUploadVideo' => 0,
                    'recordType' => 'feed',
                    'startTime' => $date->copy()->addSeconds($t)->timestamp,
                ];

                if (array_key_exists('a', $item)) {
                    $payload['amount'] = (int) $item['a'];
                }
                if (array_key_exists('a1', $item)) {
                    $payload['amount1'] = (int) $item['a1'];
                }
                if (array_key_exists('a2', $item)) {
                    $payload['amount2'] = (int) $item['a2'];
                }

                $items[] = $payload;
            }
        }

        usort($items, fn ($a, $b) => $a['time'] <=> $b['time']);

        return response()->json([
            'result' => [
                'feed' => [[
                    'day' => (int) $day,
                    'items' => $items,
                ]],
                'eat' => [],
                'pet' => [],
                'move' => [],
                'compare' => [],
            ],
            'error' => null,
        ]);
    }

    protected function resolveDevice(mixed $deviceId, string $deviceType = ''): ?Device
    {
        if ($deviceId === null || $deviceId === '') {
            return null;
        }

        $query = Device::query()->where(function ($q) use ($deviceId) {
            $q->where('petkit_id', $deviceId);
            if (is_numeric($deviceId)) {
                $q->orWhere('id', (int) $deviceId);
            }
        });

        $device = $query->first();

        if ($device && $deviceType !== '' && $device->device_type !== $deviceType) {
            return null;
        }

        return $device;
    }
}
