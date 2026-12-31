<?php

namespace App\Helpers;

use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class Time
{
    public static array $days = [
        1 => CarbonInterface::SUNDAY,
        2 => CarbonInterface::MONDAY,
        3 => CarbonInterface::TUESDAY,
        4 => CarbonInterface::WEDNESDAY,
        5 => CarbonInterface::THURSDAY,
        6 => CarbonInterface::FRIDAY,
        7 => CarbonInterface::SATURDAY,
    ];

    public static function toTimeFromMinutes(int $minutes)
    {
        if($minutes === 1440) {
            $minutes = 1439;
        }
        if ($minutes < 0 || $minutes >= 1441) {
            throw new InvalidArgumentException('Minutes must be between 0 and 1439 (24 hours)');
        }

        $hours = intval($minutes / 60);
        $mins = $minutes % 60;

        return sprintf('%02d:%02d', $hours, $mins);
    }

    public static function toSeconds(string $time)
    {
        $time = Carbon::parse($time);

        // Whole minutes, no seconds offset. A :18 offset was tried (commit
        // 2af4d36) to compensate the device's observed ~6s-early firing, and
        // it is what broke scheduled feeds on the D4SH: calculateLatest()
        // derives a 'latest' entry's countdown via toTimeFromSeconds(), which
        // truncates to H:i, so the countdown targeted HH:MM:00 while the item
        // it names said HH:MM:18. Confirmed against two live D4SH captures:
        //
        //   2026-08-25 (fired):     item t=50700, latest s_20260825_50700
        //                           countdown -> 14:05:00  (identical)
        //   2026-10-22 (never fired): item t=78318, latest s_20261022_78318
        //                           countdown -> 21:45:00  (18s apart)
        //
        // and the device echoed the split straight back in feed_over:
        // "id":"s_20261019_54018" with "time":54000, fired at 15:00:01, then
        // result:8 / err_code:10 / real_amount1:0 / real_amount2:0 - i.e. it
        // fires on the countdown and then finds no schedule item at that
        // second. Keep this a whole minute; every 't' the device has ever
        // reported back is a multiple of 60.
        return $time->hour * 3600 + $time->minute * 60;
    }

    public static function toMinutes(string $time)
    {
        $time = Carbon::createFromFormat('H:i', $time);
        return ($time->hour * 60) + $time->minute;
    }

    /**
     * Accepts the skip rows in a few convenient shapes (DeviceScheduleSkip
     * models, rows from Device::skippedScheduleOccurrences(), a plain list of
     * YYYYMMDD/YYYY-MM-DD days, or item_id => [days]) and flattens them into
     * ['item_id' => string, 't' => ?int, 'day' => YYYYMMDD].
     */
    public static function normalizeSkippedOccurrences(iterable $skipped): array
    {
        $normalized = [];

        $add = function (string $itemId, ?int $t, mixed $day) use (&$normalized) {
            $normalized[] = [
                'item_id' => $itemId,
                't' => $t,
                'day' => self::normalizeDayKey($day),
            ];
        };

        foreach ($skipped as $key => $entry) {
            if ($entry instanceof \App\Models\DeviceScheduleSkip) {
                $entry = $entry->only(['item_id', 't', 'day']);
            }

            if (is_array($entry) && (array_key_exists('day', $entry) || array_key_exists('date', $entry))) {
                $day = $entry['day'] ?? $entry['date'];
                $itemId = (string) ($entry['item_id'] ?? $entry['id'] ?? '');
                $t = array_key_exists('t', $entry) && $entry['t'] !== null && $entry['t'] !== ''
                    ? (int) $entry['t']
                    : null;
                $add($itemId, $t, $day);
                continue;
            }

            if (is_string($entry) || is_int($entry)) {
                if (self::looksLikeDayKey($entry)) {
                    // Plain list of days: skip every item on those days. If
                    // the key is a non-numeric item id, it scopes the skip.
                    $itemId = is_string($key) && ! is_numeric($key) && ! self::looksLikeDayKey($key)
                        ? $key
                        : '';
                    $add($itemId, null, $entry);
                } elseif (is_string($key) && self::looksLikeDayKey($key)) {
                    $add((string) $entry, null, $key);
                }
                continue;
            }

            if (is_array($entry) && is_string($key) && ! is_numeric($key)) {
                if (self::looksLikeDayKey($key)) {
                    // day => [item_id, ...]
                    foreach ($entry as $item) {
                        if (is_array($item)) {
                            $add((string) ($item['item_id'] ?? $item['id'] ?? ''), isset($item['t']) ? (int) $item['t'] : null, $key);
                        } else {
                            $add((string) $item, null, $key);
                        }
                    }
                } else {
                    // item_id => [day, ...]
                    foreach ($entry as $day) {
                        $add($key, null, $day);
                    }
                }
            }
        }

        return $normalized;
    }

    protected static function looksLikeDayKey(mixed $value): bool
    {
        if ($value instanceof \DateTimeInterface) {
            return true;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $value);

        return strlen($digits) === 8 && preg_match('/^(19|20)\d{6}$/', $digits) === 1;
    }

    protected static function normalizeDayKey(mixed $day): string
    {
        if ($day instanceof \DateTimeInterface) {
            return $day->format('Ymd');
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $day);

        if (strlen($digits) >= 8) {
            return substr($digits, 0, 8);
        }

        return Carbon::parse((string) $day)->format('Ymd');
    }

    /**
     * Whether this schedule item's occurrence on $date is temporarily
     * disabled. Matches both the wire-level item id (n_60780) and the app's
     * synthetic daily id (d60780), as well as t-only rows.
     */
    public static function isOccurrenceSkipped(array $item, mixed $date, iterable $skips): bool
    {
        $day = self::normalizeDayKey($date);
        $itemId = (string) ($item['id'] ?? '');
        $itemT = (int) ($item['t'] ?? 0);
        $ids = array_unique(array_filter([
            $itemId,
            'd' . $itemT,
            'n_' . $itemT,
            (string) $itemT,
        ], fn ($value) => $value !== ''));

        foreach (self::normalizeSkippedOccurrences($skips) as $skip) {
            if ($skip['day'] !== $day) {
                continue;
            }

            $skipId = (string) $skip['item_id'];
            $skipT = $skip['t'];

            if ($skipId === '') {
                if ($skipT === null || (int) $skipT === $itemT) {
                    return true;
                }
                continue;
            }

            if (in_array($skipId, $ids, true)) {
                return true;
            }

            if (preg_match('/^[dn]?_?(\d+)$/', $skipId, $m) && (int) $m[1] === $itemT) {
                if ($skipT === null || (int) $skipT === $itemT) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * One 'latest[]' entry per schedule item - each item's own next future
     * occurrence, not a globally-sorted "soonest N across everything" list.
     * Corrected 2026-08-23 against a real capture from the actual Petkit
     * app/cloud (real product key in the topic, not localkit's own): a
     * 4-times-a-day schedule (00:00/06:00/12:00/18:00) produced exactly 4
     * 'latest[]' entries, one per item, each 't' matching that specific
     * item's own next occurrence to the second. This ruled out every earlier
     * take(N) guess (3, then 2) - there's no fixed cap at all, it's simply
     * "however many items the schedule has, over all its groups".
     */
    public static function calculateLatest(array $schedules, array $skipped = [])
    {
        $current = Carbon::now();
        $latest = [];
        $skips = self::normalizeSkippedOccurrences($skipped);

        foreach ($schedules as $schedule) {
            $days = array_filter(array_map('trim', explode(',', (string) ($schedule['re'] ?? ''))));

            foreach ($schedule['it'] as $item) {
                [$hour, $minute] = explode(':', self::toTimeFromSeconds($item['t']));

                // This item's own soonest future occurrence across all the
                // weekdays its 're' mask matches - not the soonest across
                // the whole schedule.
                $next = null;
                foreach ($days as $day) {
                    if (! isset(self::$days[$day])) {
                        continue;
                    }

                    $date = $current->copy()->next(self::$days[$day]);
                    if (self::$days[$day] == $current->dayOfWeek) {
                        $date = $current->copy();
                    }
                    $date->setTime((int) $hour, (int) $minute);

                    // Today's occurrence of this weekday already passed -
                    // roll to next week's, rather than dropping this weekday
                    // as a candidate entirely (another weekday in the same
                    // 're' mask might still be closer than that, so both
                    // stay in the running below).
                    if ($date->lessThanOrEqualTo($current)) {
                        $date->addWeek();
                    }

                    // Temporarily disabled ("skip once") occurrences are
                    // simply skipped in the `latest[]` list - identical to
                    // what the PetKit cloud sends after removeDailyFeed.
                    // Keep advancing by whole weeks for as long as the
                    // resulting date is skipped.
                    $guard = 0;
                    while (self::isOccurrenceSkipped($item, $date, $skips) && $guard++ < 520) {
                        $date->addWeek();
                    }

                    if ($next === null || $date->lessThan($next)) {
                        $next = $date;
                    }
                }

                if ($next === null) {
                    continue;
                }

                // Single-hopper devices key the dispensed amount as 'a'; dual-hopper
                // devices (e.g. D4SH) split it into 'a1'/'a2' - pass through whichever
                // of these the schedule item actually carries.
                $amounts = array_map(fn ($amount) => (int)$amount, Arr::only($item, ['a', 'a1', 'a2']));

                $latest[] = [
                    ...$amounts,
                    // Reverted 2026-08-24: the 's%d_%d' shortening here was
                    // the 'latest' counterpart of the same now-disproven
                    // hypothesis reverted in the per-device UI.php files (see
                    // their comments) - a live side-by-side test against the
                    // real app showed the real app sending the full 16-byte
                    // unterminated 's_%d_%d' form and firing fine on it,
                    // while localkit's schedule item id shortening (the
                    // actual cause) silently failed to fire. Reverting this
                    // matching 'latest' id shortening too, on the same
                    // evidence, even though it wasn't independently tested.
                    'id' => sprintf('s_%d_%d', $next->format('Ymd'), $item['t']),
                    // cJSON's valueint is fine with a float-looking JSON number, but
                    // schedule.md's own §3d warning (wrong JSON type is worse than a
                    // missing field) is reason enough to not rely on that leniency -
                    // round() returns a float, so cast explicitly to a genuine int.
                    // Floored at 1, not 0 (changed 2026-08-24, on request): a t of 0
                    // means "fire immediately", which - given the countdown only
                    // starts once the device has actually received and parsed the
                    // message - risks landing before the schedule is even armed if
                    // $next is under 1s away by the time this runs. 1 guarantees the
                    // device always has at least one real tick to count down before
                    // firing, rather than racing the message's own delivery. A
                    // negative t would hit a different (verbatim-store) on-device code
                    // path for 'latest' items per schedule.md §3b - not what's
                    // intended here either.
                    //
                    // No longer subtracting an extra 1s here (removed 2026-08-27):
                    // that subtraction made every 'latest'/'nextTick' countdown land
                    // one second short of the real target (12:00:00 -> 43199 ->
                    // resolves to 11:59:59). diffInSeconds() already returns the
                    // true remaining seconds to $next.
                    't' => max(1, (int) round($current->diffInSeconds($next, true)))
                ];
            }
        }

        // HandlesFeederSchedule::toFeed()/toFeedGet() take nextTick as the
        // *last* entry here (the farthest-out occurrence, per schedule.md
        // §4h's live-capture evidence) - sort ascending by 't' so that holds
        // regardless of the order items happen to be stored in, the same
        // guarantee the old ksort()-before-take(N) version gave for free.
        usort($latest, fn(array $a, array $b) => $a['t'] <=> $b['t']);

        return $latest;
    }

    /**
     * The device's on-device parser (pk_schmg_parse_schedule, per schedule.md
     * §3c) copies a schedule group's 're' verbatim into a 20-byte stack
     * buffer via strcpy with no length check, then scans all 20 buffer
     * positions independently, setting a bit for each '1'-'7' digit found -
     * non-digit characters (e.g. the comma our stored/editable representation
     * uses) are just skipped in place, not a parse-stopping delimiter. So
     * "1,2,3" and "123" produce the identical mask on-device either way -
     * but the comma is kept here (only genuinely invalid characters are
     * stripped) since it's the readable form the app itself sends and what
     * shows up in captures/logs; a bare "1267" is correct but confusing to
     * read back. The 20-char buffer is still the hard constraint - a 're' at
     * or over ~20 chars overflows that stack buffer on-device (crash risk,
     * not just a rejected write) - so length stays capped regardless.
     */
    public static function toWireRepeatDays(string $re): string
    {
        return substr(preg_replace('/[^1-7,]/', '', $re), 0, 19);
    }

    /**
     * schedule.md §3d: the device reads 'id'/'re' via cJSON's valuestring
     * (no NULL check - a JSON number in that slot instead of a string is a
     * NULL-pointer deref, i.e. a crash, not a graceful rejection) and
     * 'a'/'a1'/'a2'/'t' via valueint (a JSON string there just silently
     * reads as 0, no error). Storage already casts these correctly on save,
     * but that's a UI-layer guarantee, not a wire-format one - this
     * re-asserts the right native JSON type for every field right before a
     * schedule group is serialized onto the wire, so a stray untyped value
     * from any other write path can't reach the device as one of these.
     */
    public static function normalizeScheduleGroupForWire(array $schedule): array
    {
        return [
            ...$schedule,
            're' => self::toWireRepeatDays((string) $schedule['re']),
            'it' => array_map(fn(array $item) => [
                ...$item,
                'id' => (string) $item['id'],
                ...(array_key_exists('a', $item) ? ['a' => (int) $item['a']] : []),
                ...(array_key_exists('a1', $item) ? ['a1' => (int) $item['a1']] : []),
                ...(array_key_exists('a2', $item) ? ['a2' => (int) $item['a2']] : []),
                't' => (int) $item['t'],
            ], $schedule['it']),
        ];
    }

    public static function toTimeFromSeconds(int $seconds)
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $time = sprintf('%02d:%02d', $hours, $minutes);
        return $time;
    }
}
