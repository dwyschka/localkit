<?php

namespace App\Petkit\Devices\FreshElement3;

use stdClass;
use App\DTOs\PetkitDTOInterface;
use App\Helpers\JsonHelper;
use App\Homeassistant\EventPublisher;
use App\Homeassistant\HomeassistantTopic;
use App\Jobs\ServiceBle;
use App\Jobs\ServiceConnect;
use App\Jobs\ServiceEnd;
use App\Jobs\SetProperty;
use App\Models\BluetoothDevice;
use App\Models\Device as DeviceModel;
use App\Models\History;
use App\Models\Pet;
use App\MQTT\GenericReply;
use App\MQTT\OtaMessage;
use App\MQTT\UserGet;
use App\Petkit\BluetoothDevices\BluetoothProxyInterface;
use App\Petkit\BluetoothDevices\Message;
use App\Petkit\DeviceActions;
use App\Petkit\DeviceDefinition;
use App\Petkit\Devices\Concerns\HandlesFeederSchedule;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use App\Petkit\DeviceStates;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Facades\MQTT;

class Device implements DeviceDefinition, BluetoothProxyInterface
{
    use HandlesFeederSchedule;

    /** schedule.md §4e: confirmed single-hopper (only 'a', never 'a1'/'a2') at the wire-protocol level. */
    public const FEEDER_COUNT = 1;

    protected array $actions = [
        DeviceActions::START_FEEDING,
        DeviceActions::RESET_DESICCANT,
    ];
    public static $workingStates = [
        DeviceStates::WORKING, DeviceStates::IDLE,
    ];

    public function __construct(protected DeviceModel $device)
    {

    }

    public function subscribedTopics(): array
    {
        return [
            sprintf('/ota/device/upgrade/%s/%s', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/property/set', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/feed_realtime', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/connect', $this->device->productKey(), $this->device->deviceName()),
            sprintf('/sys/%s/%s/thing/service/ble', $this->device->productKey(), $this->device->deviceName()),
        ];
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
                $device->update([
                    'working_state' => DeviceStates::IDLE->value
                ]);
                $this->reply($topic, $message);

            },
            sprintf('/sys/%s/%s/thing/event/feed_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->mergeHistory($message?->params?->event_id ?? null, $message?->params?->content ?? null, DeviceStates::WORKING->value);
                $this->publishDispenseEvent($device, $message?->params?->content ?? null);
                $this->recordWeight($device, $message?->params?->state ?? null);

                $device->update([
                    'working_state' => DeviceStates::IDLE->value
                ]);
                $this->reply($topic, $message);

            },
            sprintf('/sys/%s/%s/thing/event/eat_over/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $content = json_decode($message?->params?->content ?? '{}', true) ?? [];

                $this->recordWeight(
                    $device,
                    $message?->params?->state ?? null,
                    isset($content['left_weight']) ? (int) $content['left_weight'] : null
                );

                $this->reply($topic, $message);
            },
            sprintf('/sys/%s/%s/thing/event/feed_start/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {

                $content = json_decode($message?->params?->content, false);

                History::updateOrCreate(['messageId' => $message->params->event_id], [
                    'pet_id' => null,
                    'type' => DeviceStates::WORKING->value,
                    'parameters' => $content,
                    'device_id' => $device->id
                ]);

                $device->update([
                    'working_state' => DeviceStates::WORKING->value
                ]);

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
            // timestamp suffix for that start_time.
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
            sprintf('/ota/device/inform/%s/%s', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $message = OtaMessage::send($device);
                MQTT::connection('publisher')->publish($message->getTopic(), $message->getMessage());
            },
            sprintf('/sys/%s/%s/thing/event/data_get/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->reply($topic, $message);
                $msg = UserGet::reply($device->productKey(), $device->deviceName(), $message);
                MQTT::connection('publisher')->publish($msg->getTopic(), $msg->getMessage());
            },
            sprintf('/sys/%s/%s/thing/event/property/post', $this->device->productKey(), $this->device->deviceName()) => function (DeviceModel $device, string $topic, stdClass|null $message) {
                $this->reply($topic, $message);
                $this->updateDevice($message);
                $this->recordWeight(
                    $device,
                    $message?->params?->state ?? null,
                    isset($message?->params?->weight) ? (int) $message->params->weight : null
                );
                $msg = UserGet::replyToState($device->productKey(), $device->deviceName(), $message);
                MQTT::connection('publisher')->publish($msg->getTopic(), $msg->getMessage());
            }
        ];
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

    private function reply(string $topic, ?stdClass $message)
    {
        $generic = GenericReply::reply($topic, $message);
        MQTT::connection('publisher')->publish($generic->getTopic(), $generic->getMessage());
    }

    public static function deviceName()
    {
        return 'Petkit Fresh Element 3';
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

    public function configurationDefinition(): ConfigurationInterface {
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

    #[HomeassistantTopic(topic: 'setting/set')]
    public function settings(stdClass $message) {
        $configuration = $this->configurationDefinition();
        $keys = get_object_vars($message);

        foreach($keys as $attributeName => $value) {
            $configuration->$attributeName = $value;
        }
        $this->getDevice()->update(['configuration' => $configuration]);
    }

    #[HomeassistantTopic('action/start')]
    public function action(stdClass $message): void {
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
            'firmwareId' => 20,
            'version' => '1.262',
            'details' => [
                [
                    'id' => 24,
                    'module' => 'userbin',
                    'version' => 2344001,
                    'file' => [
                        'url' => 'http://api.eu-pet.com/firmware/D4/1.262/fec15b9a-59e9-4966-864d-74bbaa6ba7fd.bin',
                        'size' => 1362832,
                        'digest' => '21e76de8fa692a5863730e454904f2c9'
                    ]
                ]
            ]
        ];
    }

    public function toDevSignup(): array {
        return $this->toDeviceInfo();
    }

    public function toDeviceInfo(): array {
        $config = $this->device->configuration['settings'];

        return [
            'btMac' => $this->device->bt_mac,
            'id' => $this->device->petkit_id,
            'locale' => $this->device->locale,
            'mac' => $this->device->mac,
            'secret' => $this->device->secret ?? '',
            'settings' => [
                'manualLock' => (int)$config['manualLock'],
                'lightMode' => (int)$config['lightMode'],
                'lightRange' => [$config['lightRange']['from'], $config['lightRange']['till']],
                'soundEnable' => (int)$config['soundEnable'],
                'systemSoundEnable' => (int)$config['systemSoundEnable'],
                'volume' => (int)$config['volume'],
                'selectedSound' => (int)$config['selectedSound'],
                'language' => $config['language'],
                'surplusControl' => (int)$config['surplusControl'],
                'surplus' => (int)$config['surplus'],
                'disturbMode' => (int)$config['disturbMode'],
                'disturbRange' => [$config['disturbRange']['from'], $config['disturbRange']['till']],
                'd3SoundFirmware' => $config['d3SoundFirmware'],
                'numLimit' => (int)$config['numLimit'],
            ],
            'signupAt' => Carbon::now()->format('Y-m-d\TH:i:s.v\Z'),
            'sn' => $this->device->serial_number,
            'timezone' => $this->device->timezone,
            'typeCode' => $config['typeCode'] ?? 1,
            'userId' => "1"
        ];
    }

    private function updateDevice(?stdClass $message)
    {
        $params = $message?->params;
        $food = $params?->food ?? null;
        $updates = [];

        if ($params !== null && property_exists($params, 'feeding')) {
            $updates['working_state'] = ((int) $params->feeding) === 1
                ? DeviceStates::WORKING->value
                : DeviceStates::IDLE->value;
        }

        if ($food !== null) {
            $this->recordFoodLevel($this->getDevice(), (int) $food);

            $updates['error'] = self::foodError((int) $food, $this->getDevice()->error);
        }

        if ($updates !== []) {
            $this->getDevice()->update($updates);
        }
    }

    /**
     * Map the D3 hopper level onto the device error. The sensor reports 2 when
     * it sees enough food, 1 when the food is running low and 0 when it is
     * empty - PetKit's own clients treat anything below 2 as a problem, so
     * decoding 0 alone leaves a low hopper looking healthy.
     */
    private static function foodError(int $level, ?string $currentError): ?string
    {
        return match (true) {
            $level <= 0 => 'food_empty',
            $level === 1 => 'food_low',
            // A refilled hopper clears a food warning, but must not wipe an
            // unrelated device fault (e.g. a bowl or motor error).
            in_array($currentError, ['food_empty', 'food_low'], true) => null,
            default => $currentError,
        };
    }

    /**
     * Persist the hopper food level (0 empty, 1 low, 2 ok). The error string
     * cannot carry it - that is cleared again as soon as the hopper is
     * refilled.
     */
    private function recordFoodLevel(DeviceModel $device, int $level): void
    {
        $config = $device->configuration ?? [];

        if (($config['states']['food'] ?? null) === $level) {
            return;
        }

        $config['states']['food'] = $level;
        $device->update(['configuration' => $config]);
    }

    /**
     * Persist the bowl scale reading carried in a FE3 event's state payload.
     * The device only includes it on eat/feed events, and an empty state must
     * not overwrite the last known reading.
     */
    private function recordWeight(DeviceModel $device, ?string $rawState, ?int $fallback = null): void
    {
        $state = json_decode($rawState ?? '', true);
        $weight = is_array($state) ? ($state['weight'] ?? null) : null;
        $weight ??= $fallback;

        if ($weight === null) {
            return;
        }

        $weight = (int) $weight;
        $config = $device->configuration ?? [];

        if (($config['states']['weight'] ?? null) === $weight) {
            return;
        }

        $config['states']['weight'] = $weight;
        $device->update(['configuration' => $config]);

        Log::debug('FE3 bowl weight updated', [
            'device' => $device->serial_number,
            'weight' => $weight,
        ]);
    }

    public function btConnect(BluetoothDevice $btDevice): void
    {
        ServiceConnect::dispatchSync(
            $this->getDevice(), $btDevice
        );

    }

    public function btWrite(BluetoothDevice $btDevice, string $commandBase64, int $cmd): void
    {
        ServiceBle::dispatchSync(
            $this->getDevice(), $btDevice, $commandBase64, $cmd,
        );
    }
}
