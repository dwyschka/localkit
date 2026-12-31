<?php

namespace App\Models;

use App\Management\Thumbnail;
use App\Petkit\Devices\PuraMax\Device as PuraMaxDevice;
use App\Petkit\Devices\PuraMax\UI as PuraMaxUI;
use App\Petkit\Devices\PuraMax\Configuration as PuraMaxConfiguration;
use App\Petkit\Devices\FreshElement3\Device as FreshElement3Device;
use App\Petkit\Devices\FreshElement3\UI as FreshElement3UI;
use App\Petkit\Devices\FreshElement3\Configuration as FreshElement3Configuration;
use App\Petkit\Devices\FreshElementSolo\Device as FreshElementSoloDevice;
use App\Petkit\Devices\FreshElementSolo\UI as FreshElementSoloUI;
use App\Petkit\Devices\FreshElementSolo\Configuration as FreshElementSoloConfiguration;
use App\Petkit\Devices\YumshareSolo\Device as YumshareSoloDevice;
use App\Petkit\Devices\YumshareSolo\UI as YumshareSoloUI;
use App\Petkit\Devices\YumshareSolo\Configuration as YumshareSoloConfiguration;
use App\Petkit\Devices\YumshareDual\Device as YumshareDualDevice;
use App\Petkit\Devices\YumshareDual\UI as YumshareDualUI;
use App\Petkit\Devices\YumshareDual\Configuration as YumshareDualConfiguration;
use App\Petkit\Devices\PurobotCrystal\Device as PurobotCrystalDevice;
use App\Petkit\Devices\PurobotCrystal\UI as PurobotCrystalUI;
use App\Petkit\Devices\PurobotCrystal\Configuration as PurobotCrystalConfiguration;
use App\Petkit\Devices\PurobotMax\Device as PurobotMaxDevice;
use App\Petkit\Devices\PurobotMax\UI as PurobotMaxUI;
use App\Petkit\Devices\PurobotMax\Configuration as PurobotMaxConfiguration;
use App\Petkit\Devices\PurobotUltra\Device as PurobotUltraDevice;
use App\Petkit\Devices\PurobotUltra\UI as PurobotUltraUI;
use App\Petkit\Devices\PurobotUltra\Configuration as PurobotUltraConfiguration;
use App\Petkit\Devices\EversweetUltra\Device as EversweetUltraDevice;
use App\Petkit\Devices\EversweetUltra\UI as EversweetUltraUI;
use App\Petkit\Devices\EversweetUltra\Configuration as EversweetUltraConfiguration;
use App\Petkit\Devices\Unknown\Device as UnknownDevice;
use App\Petkit\Devices\Unknown\UI as UnknownUI;
use App\Petkit\Devices\Unknown\Configuration as UnknownConfiguration;
use App\Events\DeviceUpdated;
use App\Helpers\JsonHelper;
use App\Jobs\SetProperty;
use App\Petkit\DeviceDefinition;
use App\Petkit\Interfaces\HasCamera;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Device extends Model
{

    protected static function booted()
    {
        self::creating(function ($device) {
            if (empty($device->name)) {
                $device->name = $device->serial_number;
            }

            // A device provisioned over BLE has never met PetKit's cloud, so it
            // signs up without an id and expects to be handed one here. That id
            // is its identity from then on: it comes back in every X-Device
            // header, so it has to exist before the row does.
            if (empty($device->petkit_id)) {
                $device->petkit_id = self::allocatePetkitId();
            }
        });

        self::deleted(fn ($device) => app(Thumbnail::class)->delete($device));

        self::updated(function ($device) {

            try {
                if (isset($device->getChanges()['configuration'])) {
                    $device->definition()->propertyChange($device);
                }
            } catch (Throwable $e) {
                // propertyChange() runs the whole config->wire pipeline
                // (schedule normalization, MQTT publish via
                // SetProperty::dispatchSync()) synchronously right here.
                // This used to be a bare empty catch, so ANY exception in
                // that pipeline - a malformed schedule shape, an MQTT
                // connection failure, anything - silently dropped the
                // device push with zero trace anywhere. Log it so failures
                // are actually diagnosable instead of just "the device
                // didn't update and nothing explains why".
                Log::error('[Device] Pushing changed properties failed', [
                    'device' => $device->id,
                    'exception' => $e,
                ]);
            }

            DeviceUpdated::dispatch($device);
        });

        self::updating(function ($device) {

            $configuration = $device->configuration();

            $configuration->workingState = $device->working_state;
            $configuration->error = $device->error;

            $device->configuration = $configuration->toArray();

        });
    }

    /**
     * The configuration before the current update, to find out what changed.
     *
     * A device that just signed up has none stored yet, so its defaults stand
     * in: filling those in is no change that has to be sent to the device.
     */
    public function previousConfiguration(): array
    {
        return $this->getOriginal('configuration')
            // Through JSON, as they compare against what the column stores.
            ?? json_decode(json_encode($this->definition()->resetConfiguration()), true);
    }

    /**
     * Hand out a device id for a device that arrived without one.
     *
     * One past the highest id in use, floored at a configurable base
     * (LOCALKIT_DEVICE_ID_BASE) so the first assigned id has the same shape as
     * the ids PetKit hands out rather than being a bare 1. Nothing reads meaning
     * into the number - it only has to be an integer no other device holds.
     */
    public static function allocatePetkitId(): int
    {
        $base = (int) config('localkit.provisioning.device_id_base', 10000000);

        return max($base, (int) self::max('petkit_id') + 1);
    }

    protected $casts = [
        'configuration' => 'array',
        'debug_mode' => 'boolean',
        'provisioning' => 'boolean',
    ];

    protected $fillable = [
        'ota_state', 'ota_available', 'available_version', 'name', 'debug_mode', 'provisioning', 'device_type', 'firmware', 'mac', 'timezone', 'locale', 'petkit_id', 'serial_number', 'bt_mac', 'ap_mac', 'chip_id', 'mqtt_subdomain', 'last_heartbeat', 'working_state', 'error', 'mqtt_connected', 'configuration', 'secret', 'link_with'
    ];

    public function histories(): HasMany
    {
        return $this->hasMany(History::class, 'device_id', 'id')->orderBy('created_at', 'desc');
    }

    /**
     * Normalized schedule storage (device_schedules/device_schedule_items) -
     * the source of truth for feeding schedules as of 2026-08-24.
     * configuration['schedule'] now only holds a pointer,
     * ['key' => ..., 'checksum' => ...] (see scheduleGroups()/syncSchedule()
     * below) - the checksum exists purely so Device::updating()'s existing
     * JsonHelper::difference()-based change detection (in each device type's
     * propertyChange()) still notices a schedule edit despite the pointer's
     * 'key' usually staying the same across saves.
     */
    public function schedules(): HasMany
    {
        return $this->hasMany(DeviceSchedule::class);
    }

    /**
     * Single feeding occurrences temporarily disabled for this device - see
     * DeviceScheduleSkip / the removeDailyFeed/restoreDailyFeed cloud API.
     */
    public function scheduleSkips(): HasMany
    {
        return $this->hasMany(DeviceScheduleSkip::class);
    }

    /**
     * Normalises the many date spellings used by the app/cloud API and the
     * panel (YYYYMMDD, YYYY-MM-DD, Carbon) into the stored YYYYMMDD day key.
     */
    public static function normalizeScheduleDay(mixed $day): string
    {
        if ($day instanceof \DateTimeInterface) {
            return $day->format('Ymd');
        }

        $value = preg_replace('/[^0-9]/', '', (string) $day);

        if (strlen($value) === 8) {
            return $value;
        }

        if (strlen($value) === 14) {
            return substr($value, 0, 8);
        }

        return \Illuminate\Support\Carbon::parse((string) $day)->format('Ymd');
    }

    /**
     * All pending "skip once" rows for a schedule, as plain arrays. The
     * schedule wire payload builder (Time::calculateLatest) consumes this.
     */
    public function skippedScheduleOccurrences(string $key = 'default'): array
    {
        return $this->scheduleSkips()
            ->where('schedule_key', $key)
            ->get(['item_id', 't', 'day'])
            ->map(fn (DeviceScheduleSkip $skip) => [
                'item_id' => (string) $skip->item_id,
                't' => (int) $skip->t,
                'day' => (string) $skip->day,
            ])
            ->all();
    }

    /**
     * Marks one occurrence (a schedule item on one calendar day) as skipped.
     * This is intentionally idempotent so repeated removeDailyFeed calls from
     * the app do not create duplicate rows.
     */
    public function skipScheduleOccurrence(
        string $itemId,
        ?int $t,
        mixed $day,
        string $key = 'default',
    ): DeviceScheduleSkip {
        $day = self::normalizeScheduleDay($day);
        $t = (int) ($t ?? 0);

        // If only a time was supplied (e.g. the app's synthetic "d60780" id),
        // resolve it against the stored schedule so item_id is always stable.
        if ($itemId === '' && $t > 0) {
            $itemId = (string) ($this->findScheduleItemByTime($t, $key)['id'] ?? '');
        }

        $skip = DeviceScheduleSkip::firstOrCreate(
            [
                'device_id' => $this->id,
                'schedule_key' => $key,
                'item_id' => $itemId,
                't' => $t,
                'day' => $day,
            ],
        );

        if ($skip->wasRecentlyCreated) {
            $this->pushFeedScheduleAfterSkipChange($key);
        }

        return $skip;
    }

    /**
     * App/cloud-named convenience wrapper: removeDailyFeed(deviceId, day, id).
     */
    public function removeDailyFeed(string $id, mixed $day, string $key = 'default'): ?DeviceScheduleSkip
    {
        $item = $this->findScheduleItem($id, $key);
        if (! $item) {
            return null;
        }

        return $this->skipScheduleOccurrence(
            (string) ($item['id'] ?? ''),
            isset($item['t']) ? (int) $item['t'] : null,
            $day,
            $key,
        );
    }

    /**
     * App/cloud-named convenience wrapper: restoreDailyFeed(deviceId, day, id).
     */
    public function restoreDailyFeed(string $id, mixed $day, string $key = 'default'): int
    {
        $item = $this->findScheduleItem($id, $key);
        if (! $item) {
            return 0;
        }

        return $this->restoreScheduleOccurrence(
            (string) ($item['id'] ?? ''),
            isset($item['t']) ? (int) $item['t'] : null,
            $day,
            $key,
        );
    }

    /**
     * Removes a pending skip for one occurrence (restoreDailyFeed). Returns
     * how many rows were removed.
     */
    public function restoreScheduleOccurrence(
        string $itemId,
        ?int $t,
        mixed $day,
        string $key = 'default',
    ): int {
        $day = self::normalizeScheduleDay($day);
        $t = (int) ($t ?? 0);

        if ($itemId === '' && $t > 0) {
            $itemId = (string) ($this->findScheduleItemByTime($t, $key)['id'] ?? '');
        }

        $deleted = $this->scheduleSkips()
            ->where('schedule_key', $key)
            ->where('day', $day)
            ->where(function ($query) use ($itemId, $t) {
                $query->where(function ($q) use ($itemId, $t) {
                    $q->where('item_id', $itemId)->where('t', $t);
                });

                // Also clean up rows that were created with only a time or
                // synthetic daily id, so restore is the exact inverse of
                // remove even across app/server id spellings.
                if ($t > 0) {
                    $query->orWhere(fn ($q) => $q->where('t', $t)->where('item_id', ''));
                }
            })
            ->delete();

        if ($deleted > 0) {
            $this->pushFeedScheduleAfterSkipChange($key);
        }

        return $deleted;
    }

    /**
     * Find a schedule item by its wire-level id or time. Accepts the app's
     * daily id ("d60780"), the wire id ("n_60780"), a numeric time, or the
     * latest id ("s_20261231_60780").
     */
    public function findScheduleItem(string $id, string $key = 'default', ?string $day = null): ?array
    {
        $t = self::scheduleTimeFromId($id);
        $normalizedId = trim($id);

        foreach ($this->scheduleGroups($key) as $group) {
            foreach ($group['it'] as $item) {
                if ($item['id'] === $normalizedId) {
                    return $item;
                }
                if ($t !== null && (int) ($item['t'] ?? -1) === $t) {
                    return $item;
                }
            }
        }

        if ($t !== null) {
            return ['id' => '', 't' => $t];
        }

        return null;
    }

    public function findScheduleItemByTime(int $t, string $key = 'default'): ?array
    {
        foreach ($this->scheduleGroups($key) as $group) {
            foreach ($group['it'] as $item) {
                if ((int) ($item['t'] ?? -1) === $t) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * Extract the seconds-from-midnight out of any of the id formats the app
     * and cloud use: "d60780", "n_60780", "60780", "s_20260414_60780".
     */
    public static function scheduleTimeFromId(string $id): ?int
    {
        $id = trim($id);

        if (preg_match('/^s_\d{8}_(\d+)$/', $id, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/^[dn]?_?(\d+)$/', $id, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Every upcoming occurrence in the next $days days, with a stable key
     * ("<Ymd>|<item_id>|<t>") and its current skipped state. Used by the panel
     * UI to offer a per-feeding skip toggle.
     */
    public function upcomingScheduleOccurrences(int $days = 7, string $key = 'default'): array
    {
        $skips = $this->skippedScheduleOccurrences($key);
        $groups = $this->scheduleGroups($key);
        $now = \Illuminate\Support\Carbon::now();
        $occurrences = [];

        for ($offset = 0; $offset <= $days; $offset++) {
            $date = $now->copy()->addDays($offset);
            $weekday = ($date->dayOfWeek + 1) . ''; // 1 = Sunday .. 7 = Saturday (PetKit)

            foreach ($groups as $group) {
                $daysOfWeek = array_filter(array_map('trim', explode(',', (string) ($group['re'] ?? ''))));
                if (! in_array($weekday, $daysOfWeek, true)) {
                    continue;
                }

                foreach ($group['it'] as $item) {
                    $t = (int) ($item['t'] ?? 0);
                    $occurrenceAt = $date->copy()->startOfDay()->addSeconds($t);
                    if ($occurrenceAt->lessThanOrEqualTo($now)) {
                        continue;
                    }

                    $dayKey = $date->format('Ymd');
                    $itemId = (string) ($item['id'] ?? '');
                    $isSkipped = \App\Helpers\Time::isOccurrenceSkipped($item, $dayKey, $skips);

                    $occurrences[] = [
                        'key' => $dayKey . '|' . $itemId . '|' . $t,
                        'day' => $dayKey,
                        'date' => $occurrenceAt,
                        'item_id' => $itemId,
                        't' => $t,
                        'amount' => $item,
                        'skipped' => $isSkipped,
                    ];
                }
            }
        }

        usort($occurrences, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $occurrences;
    }

    /**
     * Applies a set of checked/selected occurrence keys (from the UI) - anything
     * listed in $skippedKeys becomes skipped, everything else in $managedKeys
     * is restored.
     */
    public function syncScheduleSkips(array $managedKeys, array $skippedKeys, string $key = 'default'): void
    {
        $skipped = array_flip($skippedKeys);
        $changed = false;

        foreach ($managedKeys as $occurrenceKey) {
            $parts = explode('|', (string) $occurrenceKey);
            if (count($parts) !== 3) {
                continue;
            }
            [$day, $itemId, $t] = $parts;
            $t = (int) $t;

            if (isset($skipped[$occurrenceKey])) {
                $exists = $this->scheduleSkips()
                    ->where('schedule_key', $key)
                    ->where('item_id', $itemId)
                    ->where('t', $t)
                    ->where('day', $day)
                    ->exists();
                if (! $exists) {
                    $this->scheduleSkips()->create([
                        'schedule_key' => $key,
                        'item_id' => $itemId,
                        't' => $t,
                        'day' => $day,
                    ]);
                    $changed = true;
                }
            } else {
                $deleted = $this->scheduleSkips()
                    ->where('schedule_key', $key)
                    ->where('item_id', $itemId)
                    ->where('t', $t)
                    ->where('day', $day)
                    ->delete();
                if ($deleted > 0) {
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $this->pushFeedScheduleAfterSkipChange($key);
        }
    }

    /**
     * Bumping the checksum makes Device::updated()'s propertyChange() see a
     * schedule change and push a fresh `feed` payload (with recalculated
     * `latest[]`) over MQTT - the same thing the PetKit cloud does after
     * removeDailyFeed/restoreDailyFeed.
     */
    protected function pushFeedScheduleAfterSkipChange(string $key): void
    {
        if (! method_exists($this->definition(), 'toFeed')) {
            return;
        }

        $configuration = $this->configuration;
        $configuration['schedule'] = $configuration['schedule'] ?? ['key' => $key, 'checksum' => ''];
        $configuration['schedule']['key'] = $key;
        $configuration['schedule']['checksum'] = md5(json_encode([
            $this->scheduleGroups($key),
            $this->skippedScheduleOccurrences($key),
        ]));

        $this->update(['configuration' => $configuration]);
    }

    /**
     * Reconstructs the ['re' => ..., 'it' => [...]] day-group array
     * Time::calculateLatest()/normalizeScheduleGroupForWire() expect, from
     * the normalized tables. 'key' lets a device eventually carry more than
     * one named schedule (only 'default' is used anywhere today).
     */
    public function scheduleGroups(string $key = 'default'): array
    {
        return $this->schedules()
            ->with('items')
            ->where('key', $key)
            ->orderBy('id')
            ->get()
            ->map(fn (DeviceSchedule $schedule) => [
                're' => $schedule->re,
                'it' => $schedule->items->map(fn (DeviceScheduleItem $item) => array_filter([
                    'id' => $item->item_id,
                    'a' => $item->a,
                    'a1' => $item->a1,
                    'a2' => $item->a2,
                    't' => $item->t,
                ], fn ($value) => $value !== null))->all(),
            ])
            ->all();
    }

    /**
     * Replaces every device_schedules row (and, via cascadeOnDelete, their
     * device_schedule_items) under $key with $groups - the same
     * ['re' => ..., 'it' => [['id'=>,'t'=>,'a'|'a1'/'a2'=>], ...]] shape the
     * Filament schedule Repeater dehydrates to. Delete+recreate rather than
     * diffing row-by-row since a schedule save is always "the whole thing",
     * never a single-item patch.
     */
    public function syncSchedule(array $groups, string $key = 'default'): void
    {
        DB::transaction(function () use ($groups, $key) {
            $this->schedules()->where('key', $key)->delete();

            foreach (array_values($groups) as $group) {
                $schedule = $this->schedules()->create([
                    'key' => $key,
                    're' => (string) ($group['re'] ?? ''),
                ]);

                foreach (array_values($group['it'] ?? []) as $item) {
                    $schedule->items()->create([
                        'item_id' => (string) ($item['id'] ?? ''),
                        't' => (int) ($item['t'] ?? 0),
                        'a' => array_key_exists('a', $item) ? (int) $item['a'] : null,
                        'a1' => array_key_exists('a1', $item) ? (int) $item['a1'] : null,
                        'a2' => array_key_exists('a2', $item) ? (int) $item['a2'] : null,
                    ]);
                }
            }
        });
    }

    public function deviceName()
    {
        return sprintf('d_%s_%s', $this->device_type, $this->serial_number);
    }

    public function productKey()
    {
        return $this->mqtt_subdomain;
    }


    public function definition(): DeviceDefinition
    {

        return match ($this->device_type) {
            't4' => new PuraMaxDevice($this),
            'd3' => new FreshElement3Device($this),
            'd4' => new FreshElementSoloDevice($this),
            'd4h' => new YumshareSoloDevice($this),
            'd4sh' => new YumshareDualDevice($this),
            't7' => new PurobotCrystalDevice($this),
            't6' => new PurobotUltraDevice($this),
            't5' => new PurobotMaxDevice($this),
            'w7h' => new EversweetUltraDevice($this),
            // Provisioning does not get to pick what signs up: a device is
            // matched on the type it reports, and an unrecognised one still
            // has to be answered. See Devices/Unknown/Device.php.
            default => new UnknownDevice($this),
        };
    }

    public function configuration()
    {

        return match ($this->device_type) {
            't4' => PuraMaxConfiguration::fromDevice($this),
            'd3' => FreshElement3Configuration::fromDevice($this),
            'd4' => FreshElementSoloConfiguration::fromDevice($this),
            'd4h' => YumshareSoloConfiguration::fromDevice($this),
            'd4sh' => YumshareDualConfiguration::fromDevice($this),
            't7' => PurobotCrystalConfiguration::fromDevice($this),
            't6' => PurobotUltraConfiguration::fromDevice($this),
            't5' => PurobotMaxConfiguration::fromDevice($this),
            'w7h' => EversweetUltraConfiguration::fromDevice($this),
            default => UnknownConfiguration::fromDevice($this),
        };
    }

    public function ui()
    {

        return match ($this->device_type) {
            't4' => new PuraMaxUI($this),
            'd3' => new FreshElement3UI($this),
            'd4' => new FreshElementSoloUI($this),
            'd4h' => new YumshareSoloUI($this),
            'd4sh' => new YumshareDualUI($this),
            't7' => new PurobotCrystalUI($this),
            't6' => new PurobotUltraUI($this),
            't5' => new PurobotMaxUI($this),
            'w7h' => new EversweetUltraUI($this),
            default => new UnknownUI($this),
        };
    }

    /**
     * Whether Localkit has a real implementation for this device's type -
     * false for anything that falls through to the Unknown definition, which
     * answers the protocol but cannot control the device. The match in
     * definition() stays the single source of truth for that.
     */
    public function isSupported(): bool
    {
        return ! $this->definition() instanceof UnknownDevice;
    }

    public function isNextGen(): ?bool
    {
        if ($this->device_type === null) {
            return null;
        }

        return $this->configuration() instanceof HasCamera;
    }

    public function bleLinked()
    {
        return $this->hasMany(BluetoothDevice::class, 'link_with', 'id');
    }
}
