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
use App\Petkit\Devices\YumshareSolo2\Device as YumshareSolo2Device;
use App\Petkit\Devices\YumshareSolo2\UI as YumshareSolo2UI;
use App\Petkit\Devices\YumshareSolo2\Configuration as YumshareSolo2Configuration;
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
        'hardware' => 'integer',
        'model_code' => 'integer',
    ];

    protected $fillable = [
        'ota_state', 'ota_available', 'available_version', 'name', 'debug_mode', 'provisioning', 'device_type', 'firmware', 'mac', 'timezone', 'locale', 'petkit_id', 'serial_number', 'bt_mac', 'ap_mac', 'chip_id', 'hardware', 'model_code', 'mqtt_subdomain', 'last_heartbeat', 'working_state', 'error', 'mqtt_connected', 'configuration', 'secret', 'link_with'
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

    /**
     * D4H2 (gen2, Axera AX620Q) is stored as device_type d4h because it uses
     * the same /6/d4h/* endpoints and MQTT device name; model_code == 1 marks
     * the gen2 implementation.
     */
    public function isD4h2(): bool
    {
        if ($this->device_type === 'd4h2') {
            return true;
        }

        if (! in_array($this->device_type, ['d4h'], true)) {
            return false;
        }

        $config = $this->configuration ?? [];

        return (int) $this->model_code === 1
            || (int) ($config['settings']['modelCode'] ?? 0) === 1
            || (int) ($this->hardware ?? 0) >= 2;
    }

    public function deviceName()
    {
        $type = $this->device_type === 'd4h2' ? 'd4h' : $this->device_type;

        return sprintf('d_%s_%s', $type, $this->serial_number);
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
            'd4h' => $this->isD4h2() ? new YumshareSolo2Device($this) : new YumshareSoloDevice($this),
            'd4h2' => new YumshareSolo2Device($this),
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
            'd4h' => $this->isD4h2() ? YumshareSolo2Configuration::fromDevice($this) : YumshareSoloConfiguration::fromDevice($this),
            'd4h2' => YumshareSolo2Configuration::fromDevice($this),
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
            'd4h' => $this->isD4h2() ? new YumshareSolo2UI($this) : new YumshareSoloUI($this),
            'd4h2' => new YumshareSolo2UI($this),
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
