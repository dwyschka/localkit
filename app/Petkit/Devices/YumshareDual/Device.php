<?php

namespace App\Petkit\Devices\YumshareDual;

use stdClass;
use App\DTOs\PetkitDTOInterface;
use App\Helpers\JsonHelper;
use App\Helpers\Time;
use App\Homeassistant\EventPublisher;
use App\Homeassistant\HomeassistantTopic;
use App\Homeassistant\Interfaces\Snapshot;
use App\Jobs\ServiceBle;
use App\Jobs\ServiceConnect;
use App\Jobs\SetProperty;
use App\Jobs\TakeSnapshot;
use App\Models\BluetoothDevice;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\Models\Pet;
use App\MQTT\GenericReply;
use App\Petkit\BluetoothDevices\BluetoothProxyInterface;
use App\Petkit\BluetoothDevices\Message;
use App\Petkit\DeviceActions;
use App\Petkit\DeviceDefinition;
use App\Petkit\Devices\Concerns\HandlesFeederSchedule;
use App\Petkit\Devices\Concerns\HandlesSurplusControl;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use App\Petkit\DeviceStates;
use Carbon\Carbon;
use Illuminate\Support\Str;
use PhpMqtt\Client\Facades\MQTT;

class Device implements DeviceDefinition, Snapshot, BluetoothProxyInterface
{
    use HandlesFeederSchedule;
    use HandlesSurplusControl;

    /** schedule.md §4e/§4f: this is D4SH, the one confirmed dual-hopper feeder (a1/a2). */
    public const FEEDER_COUNT = 2;

    public static $workingStates = [
        DeviceStates::WORKING, DeviceStates::IDLE,
    ];
    protected array $actions = [
        DeviceActions::START_FEEDING, DeviceActions::TAKE_SNAPSHOT, DeviceActions::RESET_DESICCANT
    ];

    public function __construct(protected DeviceModel $device)
    {

    }

    public function subscribedTopics(): array
    {
        return [
            sprintf('/ota/device/upgrade/%s/%s', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/property/set', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/discern', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/feed_realtime', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/connect', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/ble', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_start/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_over/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_response/post_reply', $this->device->productKey(), $this->device->deviceName()),
        ];
    }

    public static function deviceName()
    {
        return 'Petkit YumShare Dual';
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
            sprintf('/sys/%s/%s/thing/event/feed_stop/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/property_post/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/feed_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id ?? null, $message?->params?->content ?? null, DeviceStates::WORKING->value);
                $this->publishDispenseEvent($device, $message?->params?->content ?? null);

                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/eat_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id, $message?->params?->content);
                EventPublisher::publish($device, 'eat_over');

                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/eat_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'EAT',
                        'parameters' => json_decode($message->params->content ?? '{}', true),
                        'device_id' => $device->id,
                    ]);
                    EventPublisher::publish($device, 'eat_start');
                }

                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/move_detect/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/pet_detect/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'DETECT',
                        'parameters' => json_decode($message->params->content ?? '{}', true),
                        'device_id' => $device->id,
                    ]);
                    EventPublisher::publish($device, 'detect');
                }

                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/pet_discern/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true);

                $this->mergeHistory($content['related_event'] ?? null, $message?->params?->content);

                $this->parseState($device, $message);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/feed_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true) ?? [];
                $eventId = $message?->params?->event_id ?? null;

                if ($eventId !== null) {
                    $existing = History::where('messageId', $eventId)->first();
                    $parameters = $existing ? array_merge((array)($existing->parameters ?? []), $content) : $content;

                    History::updateOrCreate(['messageId' => $eventId], [
                        'pet_id' => null,
                        'type' => DeviceStates::WORKING->value,
                        'parameters' => $parameters,
                        'device_id' => $device->id,
                    ]);
                }

                $this->parseState($device, $message, DeviceStates::WORKING->value);
                $this->reply($topic, $message);
            },
            // error_start/error_over do NOT share one event_id the way
            // feed_start/feed_over does - each derives its own event_id
            // from its own timestamp (confirmed via a live D4SH capture:
            // error_start's event_id was ..._1787833502, error_over's own
            // was ..._1787833503, one second later). error_over's content
            // instead carries error_start's timestamp as start_time
            // ({"start_time":<int>,"err":"<string>"}) - reconstruct
            // error_start's messageId from it by swapping this event's own
            // timestamp suffix for that start_time. Distinct from
            // parseState()'s state-embedded error flag - this logs an
            // actual ERROR-type activity entry with a start/end.
            sprintf('/sys/%s/%s/thing/event/error_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true) ?? [];

                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'ERROR',
                        'parameters' => ['error' => $content['err'] ?? null],
                        'device_id' => $device->id,
                    ]);
                }

                EventPublisher::publish($device, 'error_start', ['error' => $content['err'] ?? null]);
                $device->update(['error' => $content['err'] ?? null]);
                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/error_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true) ?? [];
                $eventId = $message?->params?->event_id ?? null;
                $startTime = $content['start_time'] ?? null;

                if ($eventId !== null && $startTime !== null && ($pos = strrpos($eventId, '_')) !== false) {
                    $this->mergeHistory(substr($eventId, 0, $pos) . '_' . $startTime, $message?->params?->content ?? null);
                }

                EventPublisher::publish($device, 'error_over', ['error' => $content['err'] ?? null]);

                $device->update(['error' => null]);
                $this->reply($topic, $message);
            },
        ];
    }

    /**
     * Merges a follow-up event's content into the History row created for
     * the event it belongs to (found by messageId - either the same
     * event_id for start/over pairs like eat_start/eat_over, or a
     * related_event back-reference like pet_discern -> pet_detect).
     * Silently does nothing if there's no matching row (e.g. the start
     * event arrived before this code existed, or was never sent).
     *
     * pet_discern arrives asynchronously after pet_detect and carries the
     * actually-identified pet in content.pet_id (0 means no match, per
     * confirmed live capture) - that needs to land on the row's own pet_id
     * column, not just get folded into parameters, or $history->pet stays
     * null forever even once the device has resolved who it saw.
     *
     * A scheduled (device-triggered) feed never sends feed_start at all -
     * only feed_over fires (confirmed via a live D4SH capture,
     * content.manual=0 with no preceding feed_start event_id) - so with no
     * $type given, this used to silently drop the whole feed. Passing
     * $type lets a caller opt into creating the row itself from *_over's
     * own content when no *_start row exists yet; callers that don't pass
     * it keep the old silently-do-nothing behavior.
     */
    private function mergeHistory(?string $messageId, ?string $rawContent, ?string $type = null): void
    {
        if ($messageId === null) {
            return;
        }

        $content = json_decode($rawContent ?? '{}', true) ?? [];
        $history = History::where('messageId', $messageId)->first();

        if ($history === null && isset($content['start_time'])) {
            $startMessageId = $this->device->petkit_id . '_' . $content['start_time'];
            $history = History::where('messageId', $startMessageId)->first();
        }

        if ($history === null && !empty($content['id'])) {
            $history = History::where('device_id', $this->device->id)
                ->where('parameters->id', $content['id'])
                ->latest()
                ->first();
        }

        // Last-resort match: a WORKING row started within 3 minutes of this
        // feed. Anchored on the feed's own time (start_time/completed_at),
        // not on now(): a feed_over can reach us long after the fact (the
        // device queues it until acked and flushes the backlog on reconnect),
        // and anchored on now() every unmatched old feed of such a backlog
        // got merged into the first row created during the flush.
        $happenedAt = (int) ($content['start_time'] ?? $content['completed_at'] ?? 0);
        if ($history === null && $type === DeviceStates::WORKING->value && $happenedAt > 0) {
            $history = History::where('device_id', $this->device->id)
                ->where('type', DeviceStates::WORKING->value)
                ->whereBetween('created_at', [
                    Carbon::createFromTimestamp($happenedAt - 180, config('app.timezone')),
                    Carbon::createFromTimestamp($happenedAt + 180, config('app.timezone')),
                ])
                ->latest()
                ->first();
        }

        if ($history === null) {
            if ($type === null) {
                return;
            }

            History::create([
                'messageId' => $messageId,
                'pet_id' => !empty($content['pet_id']) ? $content['pet_id'] : null,
                'type' => $type,
                'parameters' => $content,
                'device_id' => $this->device->id,
            ]);

            return;
        }

        $mergedParams = array_merge((array) ($history->parameters ?? []), (array) $content);
        $history->update([
            'parameters' => $mergedParams,
            ...(!empty($content['pet_id']) ? ['pet_id' => $content['pet_id']] : []),
        ]);

        if (!empty($content['pet_id'])) {
            $this->setLastUsedBy((int) $content['pet_id']);
        }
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
     * Checks the message for a `state` attribute and, if present, parses it the
     * same way the property_post topic does: updating the working state, error
     * reporting and the stored configuration.
     *
     * @param callable(stdClass):void|null $mutate Optional hook applied to the
     *         decoded state after the base update (used for transient detection flags).
     */
    private function parseState(DeviceModel $device, ?stdClass $message, string $workingState = DeviceStates::IDLE->value, ?callable $mutate = null): void
    {
        if (!isset($message->params->state)) {
            return;
        }

        $state = json_decode($message->params->state, false);

        if (is_null($state)) {
            return;
        }

        $device->update([
            'working_state' => $workingState,
            'error' => $this->prepareErrorReporting($state),
            'configuration' => $this->updateConfiguration($state)
        ]);

        if ($mutate !== null) {
            $mutate($state);
        }
    }

    private function reply(string $topic, ?stdClass $message)
    {
        $generic = GenericReply::reply($topic, $message);
        MQTT::connection('publisher')->publish($generic->getTopic(), $generic->getMessage());
    }

    private function updateDevice(?stdClass $message)
    {
        $hasError = $message->params->food1 == 0 || $message->params->food2 == 0;
        $isFeeding = $message->params->feeding == 1;
        $err = null;

        if ($hasError) {
            $err = 'food_empty';
        }

        $this->getDevice()->update([
            'working_state' => $isFeeding ? DeviceStates::WORKING->value : DeviceStates::IDLE->value,
            'error' => $err,
        ]);

    }

    public function getDevice(): DeviceModel
    {
        return $this->device;
    }

    public function hasAction(string $action): bool
    {
        $hasAction = in_array($action, $this->actions);

        switch ($action) {
            case DeviceActions::START_FEEDING:
                return $hasAction;
        }

        return $hasAction;
    }

    public function takeSnapshot(DeviceModel $record): void
    {
        TakeSnapshot::dispatchSync($record);
    }

    public function configurationDefinition(): ConfigurationInterface
    {
        return Configuration::fromDevice($this->getDevice());
    }

    public function resetConfiguration(): array
    {
        return (new Configuration([]))->toArray();
    }

    public function resetDesiccant(DeviceModel $record): void
    {
        $configuration = $this->configurationDefinition();
        $durability = $configuration->desiccantDurability;
        $nextChange = Carbon::now()->addDays((int)$durability);

        $configuration->desiccantNextChange = $nextChange->timestamp;

        $record->update([
            'configuration' => $configuration->toArray()
        ]);
    }

    public function configuration()
    {
        return $this->configurationDefinition()->toArray();
    }

    /**
     * Settings and schedule can both change in the same save (e.g. toggling
     * camera while also editing feed times) - the device takes those
     * together in one property_set, same as W5's combined setMode() write,
     * so both diffs are merged into a single dispatch rather than the
     * settings diff silently winning over a schedule change or vice versa.
     */
    public function propertyChange(DeviceModel $device): void
    {
        $difference = JsonHelper::difference($device->configuration['settings'], $device->getOriginal('configuration')['settings']);
        $scheduleChanged = !empty(JsonHelper::difference($device->configuration['schedule'], $device->getOriginal('configuration')['schedule']));

        $dto = $this->configurationDefinition();

        foreach ($difference as $key => $val) {
            $value = $dto->$key;

            if($value instanceof PetkitDTOInterface) {
                $difference[$key] = $value->toPetkitConfiguration();
            } else if (is_numeric($value)) {
                $difference[$key] = (int)$value;
            } else if (is_bool($value)) {
                $difference[$key] = (int)$value;
            }
        }

        if ($scheduleChanged) {
            $difference['feed'] = $this->toFeed($device);
        }

        if (empty($difference)) {
            return;
        }

        SetProperty::dispatchSync($device, $difference);
    }

    public function toHomeassistant()
    {
        return json_encode($this->configurationDefinition()->toArray());
    }

    public function toSnapshot(): ?string
    {
        return $this->configurationDefinition()->toSnapshot();
    }

    #[HomeassistantTopic(topic: 'setting/set')]
    public function settings(stdClass $message)
    {
        $configuration = $this->configurationDefinition();
        $keys = get_object_vars($message);

        foreach($keys as $attributeName => $value) {
            $configuration->$attributeName = $value;
        }
        $this->getDevice()->update(['configuration' => $configuration]);
    }

    #[HomeassistantTopic('action/start')]
    public function action(stdClass $message): void
    {
        $action = $message->action ?? null;
        switch ($action) {
            case 'feed':
                $this->startFeeding($this->getDevice());
                break;
            case 'reset_desiccant':
                $this->resetDesiccant($this->getDevice());
                break;
            case 'snapshot':
                $this->takeSnapshot($this->getDevice());
                break;
        }
    }

    public function toOTA(): array
    {
        return [

        ];
    }

    public function toDevSignup(): array
    {
        $config = $this->device->configuration['settings'];


        return [
            'id' => $this->device->petkit_id,
            'mac' => $this->device->mac,
            'sn' => $this->device->serial_number,
            'secret' => $this->device->secret ?? '',
            'timezone' => $this->device->timezone,
            'locale' => $this->device->locale,
            'shareOpen' => (int)$config['shareOpen'],
            'typeCode' => (int)$config['typeCode'] ?? 0
        ];
    }

    public function toDeviceInfo(): array
    {
        $config = $this->device->configuration['settings'];
        $capacity = $this->device->configuration['capacity'];

        return [
            'id' => $this->device->petkit_id,
            'mac' => $this->device->mac,
            'sn' => $this->device->serial_number,
            'secret' => $this->device->secret ?? '',
            'timezone' => $this->device->timezone,
            'signupAt' => $this->device->created_at->format('Y-m-d\TH:i:s.v\+0000'),
            'locale' => $this->device->locale,
            'shareOpen' => (int)$config['shareOpen'],
            'autoUpgrade' => (int)$config['autoUpgrade'],
            'modelCode' => 0,
            'familyId' => 0,
            'btMac' => $this->device->bt_mac,
            'typeCode' => (int)$config['typeCode'],
            'settings' => [
                'timeDisplay' => (int)$config['timeDisplay'],
                'night' => (int)$config['night'],
                'microphone' => (int)$config['microphone'],
                'factor1' => (int)$config['factor1'],
                'factor2' => (int)$config['factor2'],
                'foodWarn' => (int)$config['foodWarn'],
                'foodWarnRange' => $config['foodWarnRange'],
                'lightMode' => (int)$config['lightMode'],
                'lightMultiRange' => $config['lightMultiRange'],
                'toneMode' => (int)$config['toneMode'],
                'toneMultiRange' => $config['toneMultiRange'],
                'manualLock' => (int)$config['manualLock'],
                'CTime' => (int)$config['CTime'],
                'camera' => (int)$config['camera'],
                'cameraMultiRange' => $config['cameraMultiRange'],
                'cameraRangeTable' => $config['cameraRangeTable'],
                'moveDetection' => (int)$config['moveDetection'],
                'moveSensitivity' => (int)$config['moveSensitivity'],
                'petDetection' => (int)$config['petDetection'],
                'petSensitivity' => (int)$config['petSensitivity'],
                'eatDetection' => (int)$config['eatDetection'],
                'eatSensitivity' => (int)$config['eatSensitivity'],
                'detectInterval' => (int)$config['detectInterval'],
                'detectMultiRange' => $config['detectMultiRange'],
                'feedPicture' => (int)$config['feedPicture'],
                'eatVideo' => (int)$config['eatVideo'],
                'soundEnable' => (int)$config['soundEnable'],
                'systemSoundEnable' => (int)$config['systemSoundEnable'],
                'feedSound' => (int)$config['feedSound'],
                'volume' => (int)$config['volume'],
                'selectedSound' => (int)$config['selectedSound'],
                'surplusControl' => self::surplusThreshold((int)$config['surplusControl'], (int)$config['surplusStandard']),
                'surplusStandard' => self::surplusStandardForWire((int)$config['surplusStandard']),
                'smartFrame' => (int)$config['smartFrame'],
                'upload' => (int)$config['upload'],
                'attireId' => (int)$config['attireId'],
                'logo_cn' => (int)$config['logo_cn'],
            ],
            'userId' => '1',
            'multiConfig' => $config['multiConfig'],
            'capacity' => $capacity,
            'cloudProduct' => [],
            'serviceStatus' => $config['serviceStatus'],
            'hertz' => $config['hertz']
        ];
    }

    public function toDeviceMultiConfig(): array {
        return [
            "detectMultiRange" => json_encode([
                "detectMultiRange" => [[0, 1440]]
            ]),
            "cameraMultiNew" => json_encode([
                "cameraMultiNew" => [
                    [
                        "enable" => 1,
                        "rpt" => "1,2,3,4,5,6,7",
                        "time" => [[0, 1440]]
                    ]
                ]
            ]),
            "toneMultiRange" => json_encode([
                "toneMultiRange" => [[1320, 360]]
            ]),
            "lightMultiRange" => json_encode([
                "lightMultiRange" => [[0, 1440]]
            ])
        ];
    }

    private function updateConfiguration(mixed $content): array
    {
        $settings = $this->getDevice()->configuration();

        //IP - reported inside the `other` string, key/value may or may not be quoted (e.g. Ip:x.x.x.x, Ip:"x.x.x.x" or "Ip":x.x.x.x)
        $pattern = '/"?Ip"?:\\\\?"?(\d{1,3}(?:\.\d{1,3}){3})/';
        $match = Str::of($content->other)->match($pattern);

        if ($match->value() !== null) {
            $settings->ipAddress = $match->value();
        }

        $settings->bowl = $content->bowl;
        $settings->door = $content->door;

        return $settings->toArray();
    }

    private function prepareErrorReporting(mixed $state)
    {
        $error = null;

        if (($state?->food1 ?? 1) == 0 || ($state?->food2 ?? 1) == 0) {
            $error = 'food_empty';
        }

        if ($state?->door == 0) {
            $error = 'door_closed';
        }

        return $error;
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
