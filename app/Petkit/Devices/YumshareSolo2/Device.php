<?php

namespace App\Petkit\Devices\YumshareSolo2;

use stdClass;
use App\DTOs\PetkitDTOInterface;
use App\Helpers\JsonHelper;
use App\Helpers\Time;
use App\Events\DeviceActivity;
use App\Homeassistant\HomeassistantTopic;
use App\Jobs\ServiceBle;
use App\Jobs\ServiceConnect;
use App\Jobs\SetProperty;
use App\Models\BluetoothDevice;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\MQTT\Broker;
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

class Device implements DeviceDefinition, BluetoothProxyInterface
{
    use HandlesFeederSchedule;
    use HandlesSurplusControl;

    /** schedule.md §4e: confirmed single-hopper (only 'a', never 'a1'/'a2') at the wire-protocol level. */
    public const FEEDER_COUNT = 1;

    public static $workingStates = [
        DeviceStates::WORKING, DeviceStates::IDLE,
    ];
    protected array $actions = [
        DeviceActions::START_FEEDING, DeviceActions::RESET_DESICCANT
    ];

    public function __construct(protected DeviceModel $device)
    {

    }

    /**
     * Identify the AX620Q Gen 2 from its sign-up payload.
     *
     * Both D4H generations use the same /6/d4h endpoint. The AX620Q firmware
     * sends a non-empty camelCase `chipId` and a hardware revision; the
     * Ingenic Gen 1 D4H sends neither.
     *
     * @param array<string, mixed> $signup
     */
    public static function matchesSignup(array $signup): bool
    {
        return filled($signup['chipId'] ?? null)
            || (int) ($signup['hardware'] ?? 0) >= 2;
    }

    public function subscribedTopics(): array
    {
        return [
            sprintf('/ota/device/upgrade/%s/%s', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/property/set', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/feed_realtime', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/connect', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/ble', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/power', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/reset_pet', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/lapse', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/feed_realtime_cancel', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/play_sound', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/privacy', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_start/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_relay_over/post_reply', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/event/ble_response/post_reply', $this->device->productKey(), $this->device->deviceName()),
        ];
    }

    public static function deviceName()
    {
        return 'Petkit YumShare Solo 2';
    }

    public function stateTopics(): array
    {
        return [
            sprintf('/sys/%s/%s/thing/event/ble_response/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content, false);
                Message::handleProxyMessage($content);

                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/feed_stop/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $state = json_decode($message?->params?->state, false);
                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/property_post/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $state = json_decode($message?->params?->state, false);
                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/feed_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id ?? null, $message?->params?->content ?? null, DeviceStates::WORKING->value);
                $this->publishDispenseEvent($device, $message?->params?->content ?? null);

                $state = json_decode($message?->params?->state, false);
                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/eat_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id, $message?->params?->content);
                DeviceActivity::dispatch($device, 'eat_over');

                $state = json_decode($message?->params?->state, false);
                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/eat_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                if (isset($message->params->event_id)) {
                    History::updateOrCreate(['messageId' => $message->params->event_id], [
                        'pet_id' => null,
                        'type' => 'EAT',
                        'parameters' => json_decode($message->params->content ?? '{}', true),
                        'device_id' => $device->id,
                    ]);
                    DeviceActivity::dispatch($device, 'eat_start');
                }

                $state = json_decode($message?->params?->state, false);
                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/move_detect/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $state = json_decode($message?->params?->state, false);

                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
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

                $state = json_decode($message?->params?->state, false);

                $device->update([
                    'working_state' => DeviceStates::IDLE->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
            },
            sprintf('/sys/%s/%s/thing/event/feed_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content, false);
                $state = json_decode($message?->params?->state, false);

                History::updateOrCreate(['messageId' => $message->params->event_id], [
                    'pet_id' => null,
                    'type' => DeviceStates::WORKING->value,
                    'parameters' => $content,
                    'device_id' => $device->id
                ]);

                $device->update([
                    'working_state' => DeviceStates::WORKING->value,
                    'error' => $this->prepareErrorReporting($state),
                    'configuration' => $this->updateConfiguration($state)
                ]);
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
            // prepareErrorReporting()'s state-embedded flag above - this
            // logs an actual ERROR-type activity entry with a start/end.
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

                DeviceActivity::dispatch($device, 'error_start', ['error' => $content['err'] ?? null]);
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

                DeviceActivity::dispatch($device, 'error_over', ['error' => $content['err'] ?? null]);

                $device->update(['error' => null]);
                $this->reply($topic, $message);
            },
        ];
    }

    /**
     * Merges a follow-up event's content into the History row created for
     * the event it belongs to (found by messageId - the same event_id for
     * start/over pairs like eat_start/eat_over).
     *
     * A scheduled (device-triggered) feed never sends feed_start at all -
     * only feed_over fires (confirmed via a live D4H-family capture,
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

    private function reply(string $topic, ?stdClass $message)
    {
        $generic = GenericReply::reply($topic, $message);
        Broker::devices()->send($generic);
    }

    private function updateDevice(?stdClass $message)
    {
        $hasError = $message->params->food == 0;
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
     * together in one property_set, so both diffs are merged into a single
     * dispatch rather than the settings diff silently winning over a
     * schedule change or vice versa.
     */
    public function propertyChange(DeviceModel $device): void
    {
        $difference = JsonHelper::difference($device->configuration['settings'], $device->previousConfiguration()['settings']);
        $scheduleChanged = !empty(JsonHelper::difference($device->configuration['schedule'], $device->previousConfiguration()['schedule']));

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

        if (array_key_exists('surplusControl', $difference)
            || array_key_exists('surplusStandard', $difference)) {
            $difference['surplusControl'] = self::surplusThreshold(
                (int) $dto->surplusControl,
                (int) $dto->surplusStandard
            );
            $difference['surplusStandard'] = self::surplusStandardForWire(
                (int) $dto->surplusStandard
            );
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
        $action = $message->action;
        switch ($action) {
            case 'feed':
                $this->startFeeding($this->getDevice());
                break;
            case 'reset_desiccant':
                $this->resetDesiccant($this->getDevice());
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
            'shareOpen' => (int) ($config['shareOpen'] ?? 0),
            'typeCode' => (int) ($config['typeCode'] ?? 1),
            'modelCode' => 1,
            'hardware' => (int) ($this->device->hardware ?? 1),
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
            'hardware' => (int) ($this->device->hardware ?? 1),
            'shareOpen' => (int) ($config['shareOpen'] ?? 0),
            'autoUpgrade' => (int) ($config['autoUpgrade'] ?? 0),
            'modelCode' => 1,
            'familyId' => 0,
            'btMac' => $this->device->bt_mac,
            'typeCode' => (int) ($config['typeCode'] ?? 1),
            'settings' => [
                'foodWarn' => (int) $config['foodWarn'],
                'foodWarnRange' => $config['foodWarnRange'],
                'manualLock' => (int) $config['manualLock'],
                'lightMode' => (int) $config['lightMode'],
                'lightMultiRange' => $config['lightMultiRange'],
                'cameraMultiRange' => $config['cameraMultiRange'],
                'cameraRangeTable' => $config['cameraRangeTable'],
                'cameraMultiNew' => $config['cameraMultiNew'],
                'factor' => $config['factor'],
                'camera' => (int) $config['camera'],
                'microphone' => (int) $config['microphone'],
                'night' => (int) $config['night'],
                'timeDisplay' => (int) $config['timeDisplay'],
                'feedPicture' => (int) $config['feedPicture'],
                'eatVideo' => (int) $config['eatVideo'],
                'moveDetection' => (int) $config['moveDetection'],
                'moveTracking' => (int) $config['moveTracking'],
                'moveSensitivity' => (int) $config['moveSensitivity'],
                'petDetection' => (int) $config['petDetection'],
                'petTracking' => (int) $config['petTracking'],
                'petSensitivity' => (int) $config['petSensitivity'],
                'eatDetection' => (int) $config['eatDetection'],
                'eatSensitivity' => (int) $config['eatSensitivity'],
                'detectInterval' => (int) $config['detectInterval'],
                'detectMultiRange' => $config['detectMultiRange'],
                'trackerLimit' => (int) $config['trackerLimit'],
                'trackerInterval' => (int) $config['trackerInterval'],
                'toneMode' => (int) $config['toneMode'],
                'toneMultiRange' => $config['toneMultiRange'],
                'soundEnable' => (int) $config['soundEnable'],
                'systemSoundEnable' => (int) $config['systemSoundEnable'],
                'feedSound' => (int) $config['feedSound'],
                'volume' => (int) $config['volume'],
                'selectedSound' => (int) $config['selectedSound'],
                'numLimit' => (int) ($config['numLimit'] ?? 5),
                'surplusControl' => self::surplusThreshold((int) $config['surplusControl'], (int) $config['surplusStandard']),
                'surplusStandard' => self::surplusStandardForWire((int) $config['surplusStandard']),
                'smartFrame' => (int) $config['smartFrame'],
                'vomitDetection' => (int) $config['vomitDetection'],
                'lapseVideo' => (int) $config['lapseVideo'],
                'lapseTime' => (int) $config['lapseTime'],
                'lapseEnd' => (int) $config['lapseEnd'],
                'upload' => (int) ($config['upload'] ?? 0),
                'attire' => $config['attire'],
                'CTime' => (int) ($config['CTime'] ?? 0),
                'logo_cn' => (int) ($config['logo_cn'] ?? 0),
                'modelCode' => 1,
            ],
            'userId' => '1',
            'multiConfig' => (int) ($config['multiConfig'] ?? 1),
            'capacity' => $capacity,
            'cloudProduct' => [],
            'serviceStatus' => (int) ($config['serviceStatus'] ?? 2),
            'hertz' => (int) ($config['hertz'] ?? 50),
        ];
    }

    public function toDeviceMultiConfig(): array
    {
        $settings = $this->device->configuration['settings'];

        return [
            'detectMultiRange' => json_encode([
                'detectMultiRange' => $settings['detectMultiRange'],
            ]),
            'cameraMultiNew' => json_encode([
                'cameraMultiNew' => $settings['cameraMultiNew'],
            ]),
            'cameraMultiRange' => json_encode([
                'cameraMultiRange' => $settings['cameraMultiRange'],
            ]),
            'cameraRangeTable' => json_encode([
                'cameraRangeTable' => $settings['cameraRangeTable'],
            ]),
            'toneMultiRange' => json_encode([
                'toneMultiRange' => $settings['toneMultiRange'],
            ]),
            'lightMultiRange' => json_encode([
                'lightMultiRange' => $settings['lightMultiRange'],
            ]),
            'foodWarnRange' => json_encode([
                'foodWarnRange' => $settings['foodWarnRange'],
            ]),
        ];
    }

    private function updateConfiguration(mixed $content): array
    {
        $settings = $this->getDevice()->configuration();

        $settings->infrared = $content->ir ?? $settings->infrared;
        $settings->bowl = $content->bowl ?? $settings->bowl;
        $settings->door = $content->door ?? $settings->door;

        return $settings->toArray();
    }

    private function prepareErrorReporting(mixed $state)
    {
        $error = null;

        if ($state?->food == 0) {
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
