<?php

namespace App\Petkit\Devices\Concerns;

use App\Helpers\Time;
use App\Events\DeviceActivity;
use App\Jobs\FeedRealtime;
use App\Jobs\ServiceStart;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\Petkit\DeviceStates;
use Illuminate\Support\Arr;

/**
 * Single source of truth for "how many hopper amounts does this feeder's
 * wire format carry". schedule.md's D4/D4SH cross-check (§4e) found the
 * single-vs-dual split hard-coded three different ways across the feeder
 * Device classes - a per-item 'a' vs 'a1'/'a2' key, a settings 'amount' vs
 * 'amount1'/'amount2' pair, and (in DeviceActions.php) an
 * `instanceof YumshareDual\Device` check to pick the Filament form - and
 * every single-hopper class had its own hand-copied toFeed(), ported
 * commit-by-commit from D4SH (see git log: "Port D4SH schedule fixes to
 * ...").
 *
 * nextTick is the *last* entry of Time::calculateLatest()'s results, not the
 * first/nearest - confirmed 2026-08-23 against a real app capture with 2
 * latest entries (today + tomorrow, for an every-day schedule): the app's
 * own nextTick equalled the *later* one (tomorrow's occurrence), not the
 * sooner one. This reverses an earlier "fix" (commit f0d2b9a, "reflect the
 * nearest upcoming feed, not the farthest") made without a multi-entry
 * capture to check it against - which had also overwritten FreshElement3
 * (D3)'s original last($latest), on the assumption that it was a bug rather
 * than what the real app does. A +1 bump on this value was tried twice
 * (commit 6c18e0e removed the first attempt; a second attempt on
 * 2026-08-23, stacked with a +1 also tried in Time::calculateLatest()'s 't'
 * offset, was removed again the same day in favor of testing SetProperty's
 * late-recompute fix instead - see its docblock) - nextTick is sent as the
 * raw value from Time::calculateLatest().
 *
 * calculateLatest() itself does *not* cap how many entries it returns (two
 * earlier attempts to cap it, at 3 then 2, were both guesses never checked
 * against a real multi-item schedule) - it returns exactly one entry per
 * schedule item, confirmed 2026-08-23 against a real capture of a 4-times-
 * daily schedule that produced 4 latest[] entries, each matching that one
 * item's own next occurrence to the second.
 *
 * Amounts are sent as-is, with no client-side factor multiplication -
 * an earlier scaleAmountsForWire() step (multiplying by settings.factor/
 * factor1/factor2 before sending, on the theory that the device divides by
 * its own persisted factor before dispensing) was tried and removed again
 * per direct instruction after live testing.
 *
 * A class using this trait need only declare `public const FEEDER_COUNT`
 * (1 for single-hopper, 2 for dual - schedule.md §4e independently
 * confirmed via the D4 firmware's own strings that D4/D4H/D3 are
 * single-hopper at the wire-protocol level; only D4SH is dual) and a
 * `protected DeviceModel $device` property (every feeder Device class
 * already has one, constructor-promoted) - toFeedGet()/startFeeding() read
 * settings off it directly, matching how the classes this was extracted
 * from already worked.
 */
trait HandlesFeederSchedule
{
    /** @return string[] the per-item amount keys this device's wire format uses: ['a'] or ['a1', 'a2']. */
    public static function amountKeys(): array
    {
        return static::FEEDER_COUNT > 1 ? ['a1', 'a2'] : ['a'];
    }

    /** @return array the shape of a 'latest[]' item, used when a schedule has no future occurrences at all. */
    private static function nextTickDefault(): array
    {
        return [...array_fill_keys(static::amountKeys(), 0), 'id' => '', 't' => 0];
    }

    public function toFeed(DeviceModel $device): string
    {
        // configuration['schedule'] is now just a pointer (['key'=>..,
        // 'checksum'=>..]) - the actual day-groups live in
        // device_schedules/device_schedule_items, see Device::scheduleGroups().
        $key = $device->configuration['schedule']['key'] ?? 'default';
        $schedule = $device->scheduleGroups($key);
        $skipped = method_exists($device, 'skippedScheduleOccurrences')
            ? $device->skippedScheduleOccurrences($key)
            : [];

        $latest = Time::calculateLatest($schedule, $skipped);
        // calculateLatest() returns one entry per schedule item, sorted
        // ascending by proximity; nextTick is the *last* (farthest) of them
        // - see the trait-level docblock for the live-capture evidence.
        $nextTick = last($latest) ?: static::nextTickDefault();

        return json_encode([
            'schedule' => array_map(
                fn(array $s) => Time::normalizeScheduleGroupForWire($s),
                $schedule
            ),
            'nextTick' => $nextTick['t'],
            'latest' => $latest,
        ]);
    }

    /**
     * The `/dev_feed_get` GET-style response (schedule.md §1's "feed_get"
     * re-pull path) - built the same way as toFeed()'s push payload, plus a
     * synthetic all-remaining-days-off group so the app can render every day
     * of the week, and a raw 'itemJsonString' per group for whatever consumes
     * this response pre-decoded. Available to every class using this trait,
     * not just YumshareSolo/YumshareDual as an earlier version of this
     * comment claimed - corrected 2026-08-27 after finding the literal
     * string `d4/dev_feed_get` in the plain D4's own ESP32 firmware
     * (userbin.bin), confirming the D4 (FreshElementSolo) firmware calls
     * this endpoint too, not only D4SH. Folded into the trait rather than
     * copied because it shared the exact same amountKeys()-shaped nextTick
     * default as toFeed() did.
     */
    public function toFeedGet(): array
    {
        $unusedDays = [1, 2, 3, 4, 5, 6, 7];
        $key = $this->device->configuration['schedule']['key'] ?? 'default';
        $schedules = $this->device->scheduleGroups($key);
        $skipped = method_exists($this->device, 'skippedScheduleOccurrences')
            ? $this->device->skippedScheduleOccurrences($key)
            : [];
        $latest = Time::calculateLatest($schedules, $skipped);
        // calculateLatest() returns one entry per schedule item, sorted
        // ascending by proximity; nextTick is the *last* (farthest) of them
        // - see the trait-level docblock for the live-capture evidence.
        $nextTick = last($latest) ?: static::nextTickDefault();

        foreach ($schedules as &$schedule) {
            $schedule['itemJsonString'] = json_encode($schedule['it']);

            foreach (explode(',', $schedule['re']) as $re) {
                unset($unusedDays[intval($re) - 1]);
            }
        }
        unset($schedule);

        if (!empty($unusedDays)) {
            $schedules[] = [
                're' => implode(',', $unusedDays),
                'it' => [],
                'itemJsonString' => '[]',
            ];
        }

        $schedules = array_map(
            fn(array $schedule) => Time::normalizeScheduleGroupForWire($schedule),
            $schedules
        );

        return [
            'schedule' => $schedules,
            'nextTick' => $nextTick['t'],
            'latest' => $latest,
        ];
    }

    /**
     * Merges a follow-up event's content into the History row created for
     * the event it belongs to (found by messageId - the same event_id
     * feed_start/feed_over and error_start/error_over share). Used to fold
     * feed_over's result/err_code/real_amount(1/2)/completed_at - and
     * error_over's resolution - into the row the paired *_start event
     * already created, instead of that data being silently dropped.
     *
     * A scheduled (device-triggered) feed never sends feed_start at all -
     * only feed_over fires (confirmed via live D4 and D4SH captures, both
     * carrying content.manual=0 with no preceding feed_start event_id ever
     * seen) - so with no $type given, this used to silently drop the whole
     * feed. Passing $type lets a caller opt into creating the row itself
     * from feed_over's own content when no feed_start row exists yet;
     * callers that don't pass it keep the old silently-do-nothing behavior.
     */
    protected function mergeHistory(?string $messageId, ?string $rawContent, ?string $type = null): void
    {
        if ($messageId === null) {
            return;
        }

        $content = json_decode($rawContent ?? '{}', true) ?? [];
        $history = History::where('messageId', $messageId)->first();

        if ($history === null) {
            if ($type === null) {
                return;
            }

            History::create([
                'messageId' => $messageId,
                'pet_id' => null,
                'type' => $type,
                'parameters' => $content,
                'device_id' => $this->device->id,
            ]);

            return;
        }

        $history->update([
            'parameters' => [
                ...$history->parameters,
                ...$content,
            ],
        ]);
    }

    /**
     * Published from feed_over, not feed_start - a scheduled feed only ever
     * sends feed_over (see mergeHistory() above), so it's the one event
     * every dispense produces. content.manual marks the device's own button;
     * 'r_' ids are the ones Localkit generates for feed_realtime; a scheduled
     * feed comes back as either a 'latest' id (s_<date>_<t>) or the schedule
     * item's own id (n_<t>), depending on which the device fired from.
     */
    protected function publishDispenseEvent(DeviceModel $device, ?string $rawContent): void
    {
        $content = json_decode($rawContent ?? '{}', true) ?? [];

        DeviceActivity::dispatch($device, 'dispense', [
            'source' => match (true) {
                (int) ($content['manual'] ?? 0) === 1 => 'manual',
                str_starts_with((string) ($content['id'] ?? ''), 'r_') => 'remote',
                default => 'schedule',
            },
            'success' => (int) ($content['result'] ?? 0) === 0,
            ...Arr::only($content, ['real_amount', 'real_amount1', 'real_amount2', 'result', 'err_code']),
        ]);
    }

    /**
     * OpenPetBowl protocol payload for the Dispenser Schedule Card
     * (https://github.com/cristianchelu/dispenser-schedule-card).
     *
     * The card discovers an entity on the Home Assistant device whose
     * attributes include `device_id`, `capabilities` and `schedule`. Localkit
     * publishes this under `feeding_schedule` in the device state JSON (see
     * App\Homeassistant\ScheduleCardEntity for the MQTT discovery config).
     */
    public function toScheduleCard(): array
    {
        $device = $this->device;
        $key = $device->configuration['schedule']['key'] ?? 'default';
        $groups = $device->scheduleGroups($key);
        $skips = method_exists($device, 'skippedScheduleOccurrences')
            ? $device->skippedScheduleOccurrences($key)
            : [];

        $now = \Illuminate\Support\Carbon::now();
        $dayKey = $now->format('Ymd');
        $isoToday = $now->dayOfWeekIso;
        $nowSeconds = $now->hour * 3600 + $now->minute * 60 + $now->second;

        $histories = History::query()
            ->where('device_id', $device->id)
            ->where('type', DeviceStates::WORKING->value)
            ->whereDate('created_at', $now->toDateString())
            ->get();

        $rows = [];
        $rowMap = [];

        foreach ($groups as $groupIndex => $group) {
            $weekdays = self::petkitDaysToIsoWeekdays((string) ($group['re'] ?? ''));

            foreach ($group['it'] as $item) {
                $t = (int) ($item['t'] ?? 0);
                $hour = intdiv($t, 3600);
                $minute = intdiv($t % 3600, 60);
                $values = static::FEEDER_COUNT > 1
                    ? [(int) ($item['a1'] ?? 0), (int) ($item['a2'] ?? 0)]
                    : [(int) ($item['a'] ?? 0)];

                $baseKey = ! empty($item['id']) ? (string) $item['id'] : 'n_' . $t;
                $rowKey = $baseKey;
                $suffix = 2;
                while (isset($rowMap[$rowKey])) {
                    $rowKey = $baseKey . '#' . $suffix++;
                }

                $runsToday = empty($weekdays) || in_array($isoToday, $weekdays, true);
                [$status, $nativeStatus] = $this->scheduleCardStatus(
                    $item,
                    $t,
                    $runsToday,
                    $skippedToday = Time::isOccurrenceSkipped($item, $dayKey, $skips),
                    $histories,
                    $nowSeconds,
                    $now,
                    $dayKey,
                );

                $row = [
                    'key' => $rowKey,
                    'hour' => $hour,
                    'minute' => $minute,
                    'values' => $values,
                    'weekdays' => $weekdays,
                    'today' => $runsToday,
                    'enabled' => true,
                    'status' => $status,
                ];

                if ($nativeStatus !== null) {
                    $row['native_status'] = $nativeStatus;
                }

                // Internal metadata used by the companion Home Assistant
                // services (add/edit/remove/skip); stripped from the card
                // visible schedule below.
                $rowMap[$rowKey] = [
                    'row' => $row,
                    'item_id' => (string) ($item['id'] ?? ''),
                    't' => $t,
                    'weekdays' => $weekdays,
                ];
            }
        }

        $rows = array_map(fn (array $entry) => $entry['row'], array_values($rowMap));
        usort($rows, fn ($a, $b) => [$a['hour'], $a['minute'], $a['key']] <=> [$b['hour'], $b['minute'], $b['key']]);

        // Next scheduled occurrence for a useful sensor state.
        $latest = Time::calculateLatest($groups, $skips);
        $next = ! empty($latest)
            ? $now->copy()->addSeconds((int) min(array_column($latest, 't')))->format('Y-m-d H:i')
            : 'idle';

        return [
            'state' => $next,
            'attributes' => [
                'device_id' => (string) ($device->serial_number ?: $device->petkit_id),
                'capabilities' => $this->scheduleCardCapabilities(count($rows)),
                'schedule' => $rows,
            ],
        ];
    }

    /**
     * The same detailed row list used internally by the HA service endpoints.
     *
     * @return array<int, array{key:string,item_id:string,t:int,hour:int,minute:int,values:array,weekdays:array,label:?string}>
     */
    public function scheduleCardDetailedRows(): array
    {
        $device = $this->device;
        $key = $device->configuration['schedule']['key'] ?? 'default';
        $groups = $device->scheduleGroups($key);
        $entries = [];
        $seen = [];

        foreach ($groups as $group) {
            $weekdays = self::petkitDaysToIsoWeekdays((string) ($group['re'] ?? ''));

            foreach ($group['it'] as $item) {
                $t = (int) ($item['t'] ?? 0);
                $values = static::FEEDER_COUNT > 1
                    ? [(int) ($item['a1'] ?? 0), (int) ($item['a2'] ?? 0)]
                    : [(int) ($item['a'] ?? 0)];

                $baseKey = ! empty($item['id']) ? (string) $item['id'] : 'n_' . $t;
                $rowKey = $baseKey;
                $suffix = 2;
                while (isset($seen[$rowKey])) {
                    $rowKey = $baseKey . '#' . $suffix++;
                }
                $seen[$rowKey] = true;

                $entries[] = [
                    'key' => $rowKey,
                    'item_id' => (string) ($item['id'] ?? ''),
                    't' => $t,
                    'hour' => intdiv($t, 3600),
                    'minute' => intdiv($t % 3600, 60),
                    'values' => $values,
                    'weekdays' => $weekdays,
                    'label' => null,
                ];
            }
        }

        usort($entries, fn ($a, $b) => [$a['hour'], $a['minute'], $a['key']] <=> [$b['hour'], $b['minute'], $b['key']]);

        return $entries;
    }

    protected function scheduleCardCapabilities(int $rowCount): array
    {
        $type = $this->device->device_type ?? '';
        $dual = static::FEEDER_COUNT > 1;

        return [
            'compartments' => static::FEEDER_COUNT,
            'amount' => [
                'min' => $dual ? 0 : 1,
                'max' => $type === 'd3' ? 100 : 50,
                'step' => 1,
                'unit' => $type === 'd3' ? 'g' : 'portions',
            ],
            'max_entries' => max(10, $rowCount),
            'weekly' => true,
            'today_skip' => true,
            'global_toggle' => false,
            'entry_toggle' => false,
            'labels' => false,
            'actions' => [
                'add' => 'rest_command.localkit_add_entry',
                'edit' => 'rest_command.localkit_edit_entry',
                'remove' => 'rest_command.localkit_remove_entry',
                'set' => 'rest_command.localkit_set_schedule',
                'skip_today' => 'rest_command.localkit_skip_today',
                'unskip_today' => 'rest_command.localkit_unskip_today',
            ],
        ];
    }

    protected function scheduleCardStatus(
        array $item,
        int $t,
        bool $runsToday,
        bool $skippedToday,
        $histories,
        int $nowSeconds,
        \Illuminate\Support\Carbon $now,
        string $dayKey,
    ): array {
        $candidateIds = array_values(array_unique(array_filter([
            (string) ($item['id'] ?? ''),
            's_' . $dayKey . '_' . $t,
            'd' . $t,
            'n_' . $t,
        ], fn ($value) => $value !== '')));

        $history = null;
        foreach ($histories as $candidate) {
            $params = is_array($candidate->parameters) ? $candidate->parameters : [];
            $id = (string) ($params['id'] ?? '');
            if (in_array($id, $candidateIds, true)) {
                $history = $candidate;
                break;
            }
            if ((int) ($params['manual'] ?? 0) === 0
                && isset($params['time'])
                && (int) $params['time'] === $t) {
                $history = $candidate;
                break;
            }
        }

        if ($history !== null) {
            $params = is_array($history->parameters) ? $history->parameters : [];
            $result = (int) ($params['result'] ?? 0);
            $manual = (int) ($params['manual'] ?? 0);
            $id = (string) ($params['id'] ?? '');

            if ($result === 8) {
                return ['skipped', 'surplus_skipped'];
            }
            if ($result === 0) {
                $native = $manual === 1
                    ? 'dispensed_local'
                    : (str_starts_with($id, 'r_') ? 'dispensed_remote' : 'dispensed_schedule');
                return ['dispensed', $native];
            }
            if ($result === 7) {
                return ['skipped', 'cancelled'];
            }

            return ['failed', 'error'];
        }

        if ($skippedToday) {
            return ['skipped', 'cancelled'];
        }

        if ($runsToday && $t <= $nowSeconds) {
            return ['unknown', 'past_unknown'];
        }

        return ['pending', null];
    }

    /** PetKit weekday mask ("1"=Sunday .. "7"=Saturday) to ISO weekdays (1=Monday .. 7=Sunday). */
    public static function petkitDaysToIsoWeekdays(string $re): array
    {
        $map = ['1' => 7, '2' => 1, '3' => 2, '4' => 3, '5' => 4, '6' => 5, '7' => 6];
        $days = [];
        foreach (preg_split('/[^1-7]+/', $re, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $day) {
            if (isset($map[$day])) {
                $days[$map[$day]] = (int) $map[$day];
            }
        }
        if (empty($days)) {
            return [1, 2, 3, 4, 5, 6, 7];
        }
        sort($days);

        return array_values(array_unique($days));
    }

    /** ISO weekdays (1=Monday .. 7=Sunday) to PetKit weekday string ("1"=Sunday .. "7"=Saturday). */
    public static function isoWeekdaysToPetkitDays(array $weekdays): string
    {
        $map = [1 => '2', 2 => '3', 3 => '4', 4 => '5', 5 => '6', 6 => '7', 7 => '1'];
        $days = [];
        foreach ($weekdays as $day) {
            if (isset($map[(int) $day])) {
                $days[$map[(int) $day]] = $map[(int) $day];
            }
        }
        if (empty($days)) {
            return '1,2,3,4,5,6,7';
        }
        ksort($days);

        return implode(',', array_values($days));
    }

    public function startFeeding(DeviceModel $record, ?int $amount = null, ?int $amount2 = null): void
    {
        $settings = $this->device->configuration['settings'];

        if (static::FEEDER_COUNT > 1) {
            $amount ??= $settings['amount1'] ?? 1;
            $amount2 ??= $settings['amount2'] ?? 1;

            // Dual is a two-hopper feeder, so feed_realtime carries amount1/amount2.
            FeedRealtime::dispatchSync($record, $amount, $amount2);
            ServiceStart::dispatchSync($record, $amount + $amount2);

            return;
        }

        $amount ??= $settings['amount'] ?? 10;

        FeedRealtime::dispatchSync($record, $amount);
        ServiceStart::dispatchSync($record, $amount);
    }
}
