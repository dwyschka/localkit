<?php

namespace App\Petkit\Devices\Concerns;

use App\Helpers\Time;
use App\Events\DeviceActivity;
use App\Jobs\FeedRealtime;
use App\Jobs\ServiceStart;
use App\Jobs\SetProperty;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\Petkit\DeviceStates;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Throwable;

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
        $schedule = $this->groupsToSend($device);

        $latest = Time::calculateLatest($schedule);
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
        $schedules = $this->groupsToSend($this->device);
        $latest = Time::calculateLatest($schedules);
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
     * The day-groups with today's skipped feedings moved to a group of their
     * own that leaves out today. The firmware has no way to skip a single
     * feeding. Should restoreSkippedFeedings() never get through, the feeding
     * is only missed on this weekday instead of being gone for good.
     */
    private function groupsToSend(DeviceModel $device): array
    {
        $schedule = $device->configuration['schedule'] ?? [];
        $groups = $device->scheduleGroups($schedule['key'] ?? 'default');
        $skipped = self::skippedToday($device);

        if ($skipped === []) {
            return $groups;
        }

        $today = self::todayAsRepeatDay();
        $result = [];

        foreach ($groups as $group) {
            $days = explode(',', $group['re']);
            [$skip, $keep] = in_array($today, $days, true)
                ? Arr::partition($group['it'], fn(array $item) => in_array($item['id'], $skipped, true))
                : [[], $group['it']];
            $otherDays = array_diff($days, [$today]);

            if ($keep !== []) {
                $result[] = [...$group, 'it' => array_values($keep)];
            }

            if ($skip !== [] && $otherDays !== []) {
                $result[] = [...$group, 're' => implode(',', $otherDays), 'it' => array_values($skip)];
            }
        }

        return $result;
    }

    /** Today in the numbering of `re`: 1 is Sunday, see Time::$days. */
    private static function todayAsRepeatDay(): string
    {
        return (string) (Carbon::now()->dayOfWeek + 1);
    }

    /** @return string[] ids of the feedings skipped today; a skip from another day no longer counts. */
    private static function skippedToday(DeviceModel $device): array
    {
        $skip = $device->configuration['schedule']['skip'] ?? [];

        return ($skip['date'] ?? '') === Carbon::now()->toDateString()
            ? $skip['items'] ?? []
            : [];
    }

    /** @return array<string, array{t: int, amounts: int[], skipped: bool, past: bool}> today's feedings by id, in order. */
    public function feedingsToday(DeviceModel $device): array
    {
        $skipped = self::skippedToday($device);
        $now = Carbon::now()->secondsSinceMidnight();
        $feedings = [];

        foreach ($device->scheduleGroups($device->configuration['schedule']['key'] ?? 'default') as $group) {
            if (!in_array(self::todayAsRepeatDay(), explode(',', $group['re']), true)) {
                continue;
            }

            foreach ($group['it'] as $item) {
                $feedings[$item['id']] = [
                    't' => (int) $item['t'],
                    'amounts' => array_map('intval', array_values(Arr::only($item, static::amountKeys()))),
                    'skipped' => in_array($item['id'], $skipped, true),
                    'past' => $item['t'] <= $now,
                ];
            }
        }

        return Arr::sort($feedings, 't');
    }

    /**
     * Skips exactly these feedings for the rest of today. Feedings that are
     * already over keep their state. The plan itself is not touched.
     *
     * @param  string[]  $ids
     *
     * @throws Throwable when it can't be sent; nothing is skipped then
     */
    public function skipFeedingsToday(DeviceModel $device, array $ids): void
    {
        $items = array_keys(array_filter(
            $this->feedingsToday($device),
            fn(array $feeding, string $id) => $feeding['past'] ? $feeding['skipped'] : in_array($id, $ids, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        $previous = $device->configuration['schedule']['skip'] ?? null;
        $this->storeSkip($device, $items === [] ? null : ['date' => Carbon::now()->toDateString(), 'items' => $items]);

        try {
            // SetProperty builds the payload itself, from the current plan.
            SetProperty::dispatchSync($device, ['feed' => '']);
        } catch (Throwable $e) {
            $this->storeSkip($device, $previous);

            throw $e;
        }
    }

    /** Without the update events: they would send the plan too, and hide it when that fails. */
    private function storeSkip(DeviceModel $device, ?array $skip): void
    {
        // The device may have reported a new state in the meantime.
        $configuration = $device->refresh()->configuration;
        unset($configuration['schedule']['skip']);

        if ($skip !== null) {
            $configuration['schedule']['skip'] = $skip;
        }

        $device->forceFill(['configuration' => $configuration])->saveQuietly();
    }

    /**
     * Sends the full plan again once the day of a skip is over. Sent before the
     * skip is cleared, so that a failure is tried again on the next run.
     *
     * @return bool whether the plan was sent
     */
    public function restoreSkippedFeedings(DeviceModel $device): bool
    {
        $date = $device->configuration['schedule']['skip']['date'] ?? '';

        if ($date === '' || $date === Carbon::now()->toDateString() || !$device->mqtt_connected) {
            return false;
        }

        SetProperty::dispatchSync($device, ['feed' => '']);
        $this->storeSkip($device, null);

        return true;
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
