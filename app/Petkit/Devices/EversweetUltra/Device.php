<?php

namespace App\Petkit\Devices\EversweetUltra;

use stdClass;
use App\DTOs\PetkitDTOInterface;
use App\Helpers\JsonHelper;
use App\Events\DeviceActivity;
use App\Homeassistant\HomeassistantTopic;
use App\Jobs\AddWaterReset;
use App\Jobs\ServiceBle;
use App\Jobs\ServiceConnect;
use App\Jobs\ServiceStart;
use App\Jobs\SetProperty;
use App\Models\BluetoothDevice;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\Models\Pet;
use App\MQTT\Broker;
use App\MQTT\GenericReply;
use App\Petkit\BluetoothDevices\BluetoothProxyInterface;
use App\Petkit\BluetoothDevices\Message;
use App\Petkit\DeviceActions;
use App\Petkit\DeviceDefinition;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use App\Petkit\DeviceStates;
use App\Petkit\Interfaces\HasCamera;
use Carbon\Carbon;

/**
 * Device definition for the PetKit W7H "Eversweet Ultra" smart fountain
 * (camera + auto water change + heater). See IMPLEMENT/w7h_config_keys.csv and
 * IMPLEMENT/w7h_actions.csv for the firmware-level reverse-engineering this
 * class is based on.
 *
 * the generic
 * settings/property_set push (shared infra, already proven by the other
 * NextGen devices), `add_water_reset` and the maintenance cycles
 * (drain-and-flush/refill/drain/deep-clean, all `thing.service.start` with a
 * `start_action` code confirmed from live MQTT capture - see startAction())
 * are wired to real MQTT traffic. The remaining commands from w7h_actions.csv
 * (power/stop/lapse/play_sound/...) are known to exist on the device but their
 * exact outbound payload shape was not confirmed, so they are intentionally
 * left unimplemented rather than guessed.
 */
class Device implements DeviceDefinition, BluetoothProxyInterface, HasCamera
{
    public static $workingStates = [
        DeviceStates::WORKING, DeviceStates::IDLE,
    ];
    protected array $actions = [
        DeviceActions::RESET_ADD_WATER,
        DeviceActions::RESET_CUBE,
        DeviceActions::DRAIN_AND_FLUSH,
        DeviceActions::REFILL,
        DeviceActions::DRAIN,
        DeviceActions::DEEP_CLEAN,
    ];

    /**
     * `start_action` values for `thing.service.start`, confirmed from live W7H
     * MQTT capture. Unlike the litter-box firmware, the fountain does not have
     * dedicated reset_cycle_pump/reset_lift_valve RPCs - every maintenance
     * cycle is a `start` with one of these codes.
     */
    private const START_DRAIN_AND_FLUSH = 1;
    private const START_REFILL = 2;
    private const START_DRAIN = 3;
    private const START_DEEP_CLEAN = 4;

    public function __construct(protected DeviceModel $device)
    {
    }

    public function subscribedTopics(): array
    {
        return [
            sprintf('/ota/device/upgrade/%s/%s', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/property/set', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/discern', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/connect', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/start', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/add_water_Reset', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/ble', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_start/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_over/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_response/post_reply', $this->device->productKey(), $this->device->deviceName()),
        ];
    }

    public static function deviceName()
    {
        return 'Petkit Eversweet Ultra';
    }

    public function stateTopics(): array
    {
        return [
            sprintf('/sys/%s/%s/thing/event/ble_response/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content, false);
                Message::handleProxyMessage($content);

                $this->parseState($device, $message);

                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/property/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                // Unlike the other event topics, property/post carries the device
                // state directly as `params` - not wrapped in a `state` string.
                $this->applyState($device, $message->params);
                $this->applyDerivedState($device, $message->params);
            },
            sprintf('/sys/%s/%s/thing/event/add_water_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
            },
            sprintf('/sys/%s/%s/thing/event/flush_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
                $this->recordFlush($message);
            },
            sprintf('/sys/%s/%s/thing/event/error_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
                $this->recordErrorEvent($device, json_decode($message?->params?->content ?? 'null', false));
                DeviceActivity::dispatch($device, 'error_start', ['error' => json_decode($message?->params?->content ?? '{}', true)['err'] ?? null]);
            },
            sprintf('/sys/%s/%s/thing/event/error_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                // parseState() re-syncs `error` from the state's `err` flags via
                // applyDerivedState(), which read all-clear on this event - no
                // manual override needed here anymore.
                $this->parseState($device, $message);
                $this->recordErrorEvent($device, json_decode($message?->params?->content ?? 'null', false));
                DeviceActivity::dispatch($device, 'error_over', ['error' => json_decode($message?->params?->content ?? '{}', true)['err'] ?? null]);
            },
            sprintf('/sys/%s/%s/thing/event/work_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
            },
            sprintf('/sys/%s/%s/thing/event/pet_detect/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'DETECT',
                        'parameters' => json_decode($message->params->content ?? '{}', true),
                        'device_id' => $device->id,
                    ]);
                    DeviceActivity::dispatch($device, 'detect');
                }

                $this->parseState($device, $message);
            },
            sprintf('/sys/%s/%s/thing/event/drink_detect/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
            },
            // Confirmed from live W7H MQTT capture: drink_start/drink_over
            // share one event_id (like D4SH's eat_start/eat_over), while
            // pet_discern gets its own event_id and points back at
            // pet_detect's via content.related_event.
            sprintf('/sys/%s/%s/thing/event/pet_discern/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true);

                $this->mergeHistory($content['related_event'] ?? null, $message?->params?->content);

                $this->parseState($device, $message);
            },
            sprintf('/sys/%s/%s/thing/event/drink_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'DRINK',
                        'parameters' => json_decode($message->params->content ?? '{}', true),
                        'device_id' => $device->id,
                    ]);
                    DeviceActivity::dispatch($device, 'drink_start');
                }

                $this->parseState($device, $message);
            },
            sprintf('/sys/%s/%s/thing/event/drink_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id, $message?->params?->content);
                DeviceActivity::dispatch($device, 'drink_over');

                $this->parseState($device, $message);
            },
        ];
    }

    /**
     * Merges a follow-up event's content into the History row created for
     * the event it belongs to (found by messageId - either the same
     * event_id for start/over pairs like drink_start/drink_over, or a
     * related_event back-reference like pet_discern -> pet_detect).
     * Silently does nothing if there's no matching row.
     *
     * pet_discern arrives asynchronously after pet_detect and carries the
     * actually-identified pet in content.pet_id (0 means no match, per
     * confirmed live capture) - that needs to land on the row's own pet_id
     * column, not just get folded into parameters, or $history->pet stays
     * null forever even once the device has resolved who it saw.
     */
    private function mergeHistory(?string $messageId, ?string $rawContent): void
    {
        if ($messageId === null) {
            return;
        }

        $history = History::where('messageId', $messageId)->first();

        if ($history === null) {
            return;
        }

        $content = json_decode($rawContent ?? '{}', true) ?? [];

        $history->update([
            'parameters' => [
                ...$history->parameters,
                ...$content,
            ],
            ...(!empty($content['pet_id']) ? ['pet_id' => $content['pet_id']] : []),
        ]);

        if (!empty($content['pet_id'])) {
            $this->setLastUsedBy((int) $content['pet_id']);
        }
    }

    /**
     * End of a drain and flush. `result` 0 is success; otherwise `err` names the
     * cause (seen live: 17 = clean tank low; on the other water cycles: 4 = tray
     * lifted off, 6 = clean tank ran dry).
     */
    private function recordFlush(?stdClass $message): void
    {
        $content = json_decode($message?->params?->content ?? 'null', false);

        if (!isset($content->result)) {
            return;
        }

        $ok = (int) $content->result === 0;
        $configuration = $this->configurationDefinition();
        $configuration->lastFlushResult = $ok ? 'ok' : (($content->err ?? '') ?: 'error_' . $content->result);

        if ($ok) {
            $configuration->lastFlushAt = (int) ($content->event_end ?? Carbon::now()->timestamp);
        }

        $this->getDevice()->update(['configuration' => $configuration->toArray()]);
    }

    /**
     * "Last used by" is device state, not history - it reflects whichever
     * pet was most recently resolved for this device, independent of which
     * topic/event that resolution came from.
     */
    private function setLastUsedBy(int $petId): void
    {
        $configuration = $this->configurationDefinition();
        $configuration->lastUsedByPetId = $petId;
        $configuration->lastUsedByName = Pet::find($petId)?->name;

        $this->getDevice()->update([
            'configuration' => $configuration->toArray(),
        ]);
    }

    /**
     * Checks the message for a `state` attribute (present on event topics like
     * add_water_over/error_start/work_start/pet_detect) and, if present,
     * decodes it and applies it exactly like the `property/post` topic does -
     * `state` carries the same device-state shape as `property/post`'s bare
     * params.
     *
     * @param callable(stdClass):void|null $mutate Optional hook applied to the
     *         decoded state after the base update (used for transient detection flags).
     */
    private function parseState(DeviceModel $device, ?stdClass $message, ?callable $mutate = null): void
    {
        if (!isset($message->params->state)) {
            return;
        }

        $state = json_decode($message->params->state, false);

        if (is_null($state)) {
            return;
        }

        $this->applyState($device, $state);
        $this->applyDerivedState($device, $state);

        if ($mutate !== null) {
            $mutate($state);
        }
    }

    private function applyState(DeviceModel $device, stdClass $state): void
    {
        $device->update([
            'configuration' => $this->updateConfiguration($state)
        ]);
    }

    /**
     * Derives `working_state` and `error` from a decoded state payload and
     * applies both to the device in one write:
     * - `workState` is only present on the payload while a work cycle is
     *   running, so its presence/absence tracks working/idle directly.
     * - `err` carries the fault flags mapped by prepareErrorReporting(),
     *   surfacing an error code or clearing a previously surfaced one once
     *   none of the flags are still set.
     * Called explicitly from every state-bearing topic (property/post
     * directly, everything else via parseState()) so both fields are
     * derived the same way everywhere, instead of each topic guessing its
     * own working_state and only some of them touching error.
     */
    private function applyDerivedState(DeviceModel $device, stdClass $state): void
    {
        $device->update([
            'working_state' => isset($state->workState) ? DeviceStates::WORKING->value : DeviceStates::IDLE->value,
            'error' => $this->prepareErrorReporting($state),
        ]);
    }

    /**
     * Maps IMPLEMENT/w7h_error_states.csv fault flags to a single error code,
     * most severe first. Most of the boolean flags on this shared firmware
     * base are named for litter-box hardware (tary = waste tray, ptc =
     * heater, valve = lift valve, cyc = circulation pump) and are only
     * mapped here where the name unambiguously indicates a fault
     * (…F = full, …O = overflow, …E = error, …M = malfunction).
     * taryO is the exception: on this device it's repurposed to flag the
     * fresh water tank being empty, not a tray overflow.
     */
    private function prepareErrorReporting(stdClass $state): ?string
    {
        if (($state->stgInstall ?? null) === 0) {
            return 'tray_missing';
        }

        if (($state->wtInstall ?? null) === 0) {
            return 'waste_tank_missing';
        }

        if (($state->cwtInstall ?? null) === 0) {
            return 'clean_tank_missing';
        }

        // The fault booleans are nested under `err` on the wire, not top-level.
        $err = $state->err ?? null;

        if (($err->taryO ?? null) == 1 || ($state->cwtState ?? null) == 2) {
            return 'water_tank_empty';
        }

        if (($err->taryF ?? null) == 1 || ($state->wtState ?? null) == 2) {
            return 'wastebin_full';
        }

        if (($err->valveE ?? null) == 1) {
            return 'valve_error';
        }

        if (($err->cycM ?? null) == 1) {
            return 'pump_malfunction';
        }

        if (($err->ptcM ?? null) == 1) {
            return 'heater_malfunction';
        }

        if (($err->ptcL ?? null) == 1) {
            return 'heater_low_water';
        }

        return null;
    }

    /**
     * `content` on error_start/error_over (IMPLEMENT/w7h_error_states.csv rows
     * 57-62) carries the error code/message/detail for the error that just
     * became active or just cleared - kept as a "last error" record since
     * neither event's code has a known string table.
     */
    private function recordErrorEvent(DeviceModel $device, ?stdClass $content): void
    {
        if ($content === null) {
            return;
        }

        $settings = $device->configuration();
        $settings->lastErrorCode = $content->err ?? null;
        $settings->lastErrorMessage = $content->msg ?? null;
        $settings->lastErrorDetail = $content->detail ?? null;

        $device->update(['configuration' => $settings->toArray()]);
    }

    private function reply(string $topic, ?stdClass $message)
    {
        $generic = GenericReply::reply($topic, $message);
        Broker::devices()->send($generic);
    }

    public function getDevice(): DeviceModel
    {
        return $this->device;
    }

    public function hasAction(string $action): bool
    {
        return in_array($action, $this->actions);
    }

    public function resetAddWater(DeviceModel $record): void
    {
        AddWaterReset::dispatchSync($record);
    }

    public function drainAndFlush(DeviceModel $record): void
    {
        $this->startAction($record, self::START_DRAIN_AND_FLUSH);
    }

    public function refill(DeviceModel $record): void
    {
        $this->startAction($record, self::START_REFILL);
    }

    public function drain(DeviceModel $record): void
    {
        $this->startAction($record, self::START_DRAIN);
    }

    public function deepClean(DeviceModel $record): void
    {
        $this->startAction($record, self::START_DEEP_CLEAN);
    }

    /**
     * Triggers a maintenance cycle via `thing.service.start`.
     *
     * No confirmed device-reported "in progress" event exists for these cycles
     * (IMPLEMENT/w7h_error_states.csv's flushState/pumpState/liftValveState read
     * 0 in every capture we have, even mid-cycle), so we mark WORKING
     * optimistically here; the next property/post heartbeat resets it to IDLE
     * once the (presumably brief) cycle has finished.
     */
    private function startAction(DeviceModel $record, int $startAction): void
    {
        $record->update(['working_state' => DeviceStates::WORKING->value]);
        ServiceStart::dispatchSync($record, $startAction);
    }

    public function resetCube(DeviceModel $record): void
    {
        $configuration = $this->configurationDefinition();
        $durability = $configuration->cubeDurability;
        $nextChange = Carbon::now()->addDays((int)$durability);

        $configuration->cubeNextChange = $nextChange->timestamp;

        $record->update([
            'configuration' => $configuration->toArray()
        ]);
    }

    public function configurationDefinition(): ConfigurationInterface
    {
        return Configuration::fromDevice($this->getDevice());
    }

    public function resetConfiguration(): array
    {
        return (new Configuration([]))->toArray();
    }

    public function configuration()
    {
        return $this->configurationDefinition()->toArray();
    }

    public function propertyChange(DeviceModel $device): void
    {
        $difference = JsonHelper::difference($device->configuration['settings'], $device->previousConfiguration()['settings']);

        $dto = $this->configurationDefinition();

        foreach ($difference as $key => $val) {
            $value = $dto->$key;

            if ($value instanceof PetkitDTOInterface) {
                $difference[$key] = $value->toPetkitConfiguration();
            } else if (is_numeric($value)) {
                $difference[$key] = (int)$value;
            } else if (is_bool($value)) {
                $difference[$key] = (int)$value;
            }
        }

        SetProperty::dispatchSync($device, $difference);
    }

    public function toHomeassistant()
    {
        return json_encode($this->configurationDefinition()->toArray());
    }

    #[HomeassistantTopic(topic: 'setting/set')]
    public function settings(stdClass $message)
    {
        $configuration = $this->configurationDefinition();
        $keys = get_object_vars($message);

        foreach ($keys as $attributeName => $value) {
            $configuration->$attributeName = $value;
        }
        $this->getDevice()->update(['configuration' => $configuration]);
    }

    #[HomeassistantTopic('action/start')]
    public function action(stdClass $message): void
    {
        $action = $message->action;
        switch ($action) {
            case 'add_water_reset':
                $this->resetAddWater($this->getDevice());
                break;
            case 'drain_and_flush':
                $this->drainAndFlush($this->getDevice());
                break;
            case 'refill':
                $this->refill($this->getDevice());
                break;
            case 'drain':
                $this->drain($this->getDevice());
                break;
            case 'deep_clean':
                $this->deepClean($this->getDevice());
                break;
            case 'reset_cube':
                $this->resetCube($this->getDevice());
                break;
        }
    }

    public function toOTA(): array
    {
        return [];
    }

    public function toDevSignup(): array
    {
        return [
            'id' => $this->device->petkit_id,
            'mac' => $this->device->mac,
            'sn' => $this->device->serial_number,
            'secret' => $this->device->secret ?? '',
            'timezone' => $this->device->timezone,
            'locale' => $this->device->locale,
        ];
    }

    public function toDeviceInfo(): array
    {
        $config = $this->device->configuration['settings'];
        $capacity = $this->device->configuration['capacity'];

        $settings = array_map(
            fn($value) => is_bool($value) ? (int)$value : $value,
            $config
        );

        return [
            'id' => $this->device->petkit_id,
            'mac' => $this->device->mac,
            'sn' => $this->device->serial_number,
            'secret' => $this->device->secret ?? '',
            'timezone' => $this->device->timezone,
            'signupAt' => $this->device->created_at->format('Y-m-d\TH:i:s.v\+0000'),
            'locale' => $this->device->locale,
            'modelCode' => 0,
            'familyId' => 0,
            'btMac' => $this->device->bt_mac,
            'settings' => $settings,
            'userId' => '1',
            'capacity' => $capacity,
            'cloudProduct' => [],
        ];
    }

    private const FAULT_FLAGS = ['taryD', 'taryL', 'taryF', 'taryO', 'ptcL', 'ptcM', 'valveL', 'valveE', 'valveN', 'cycL', 'cycM', 'repL', 'repM'];
    private const INSTALL_FLAGS = ['stgInstall', 'stgFullState', 'cwtInstall', 'wtInstall', 'wtLock', 'heatInstall'];
    private const RUN_STATE_CODES = ['cameraStatus', 'heatState', 'liftValveState', 'pumpState', 'waterPumpState', 'cwtState', 'wtState', 'addWaterState', 'flushState', 'liftResetState', 'liftLiveState', 'disinfectTime', 'heatLeftTime', 'heatStatusTime', 'heatRealTemp', 'disinfectState'];
    private const HALL_SENSORS = ['hall_CH', 'hall_CL', 'hall_CKL', 'hall_CKR', 'hall_DH', 'hall_DKL', 'hall_DKR', 'hall_LTU', 'hall_LTD', 'hall_TY'];
    private const WORK_STATE_FIELDS = ['workMode', 'workReason', 'safeWarn', 'workProcess'];

    private function updateConfiguration(mixed $content): array
    {
        $settings = $this->getDevice()->configuration();

        // Fault flags - IMPLEMENT/w7h_error_states.csv, nested under `err`.
        if (isset($content->err) && is_object($content->err)) {
            foreach (self::FAULT_FLAGS as $flag) {
                if (isset($content->err->$flag)) {
                    $settings->$flag = (bool) $content->err->$flag;
                }
            }
        }

        // Install/lock flags and run-state codes are top-level on the state.
        foreach (self::INSTALL_FLAGS as $flag) {
            if (isset($content->$flag)) {
                $settings->$flag = (bool) $content->$flag;
            }
        }
        foreach (self::RUN_STATE_CODES as $field) {
            if (isset($content->$field)) {
                $settings->$field = (int) $content->$field;
            }
        }
        if (isset($content->addWaterFrequent)) {
            $settings->addWaterFrequent = (bool) $content->addWaterFrequent;
        }

        // Hall-effect sensors, nested under `sensor`.
        if (isset($content->sensor) && is_object($content->sensor)) {
            foreach (self::HALL_SENSORS as $hall) {
                if (isset($content->sensor->$hall)) {
                    $settings->$hall = (float) $content->sensor->$hall;
                }
            }
        }

        // Work-state codes only appear on some events (e.g. work_start), nested under `workState`.
        if (isset($content->workState) && is_object($content->workState)) {
            foreach (self::WORK_STATE_FIELDS as $field) {
                if (isset($content->workState->$field)) {
                    $settings->$field = (int) $content->workState->$field;
                }
            }
        }

        return $settings->toArray();
    }

    public function btConnect(BluetoothDevice $btDevice): void
    {
        ServiceConnect::dispatchSync(
            $this->getDevice(), $btDevice,
        );
    }

    public function btWrite(BluetoothDevice $btDevice, string $commandBase64, int $cmd): void
    {
        ServiceBle::dispatchSync(
            $this->getDevice(), $btDevice, $commandBase64, $cmd,
        );
    }
}
