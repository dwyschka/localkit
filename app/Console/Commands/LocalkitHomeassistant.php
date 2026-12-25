<?php

namespace App\Console\Commands;

use App\Helpers\HomeassistantHelper;
use App\Homeassistant\Publisher;
use App\Homeassistant\AutoDiscoveryService;
use App\Homeassistant\HomeassistantTopicService;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\MQTT\Broker;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Contracts\MqttClient as MqttClientContract;
use PhpMqtt\Client\MqttClient;
use stdClass;
use Throwable;

class LocalkitHomeassistant extends Command
{
    /** Tells s6 (s6/services/localkit-homeassistant/finish) not to restart. */
    public const EXIT_DISABLED = 125;

    /** Seconds between two looks for new or renamed devices. */
    private const DEVICE_CHECK_INTERVAL = 10;

    /** @var array<string, array> name and topic each device was announced with */
    private array $announced = [];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'localkit:homeassistant {--check : Only report whether the integration is enabled, by exit code}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if(!Publisher::enabled()) {
            // Normally not even started then (s6/services/localkit-integrations).
            // If it is anyway, its finish script turns this exit code into
            // "stay down" instead of restarting it over and over.
            $this->info('Home Assistant integration is disabled, not starting.');
            return self::EXIT_DISABLED;
        }
        if($this->option('check')) {
            return self::SUCCESS;
        }
        $mqtt = Broker::homeassistant()->listen();

        $this->announceDevices($mqtt);

        // Devices that sign up or get renamed while this process runs.
        $nextCheck = 0;
        $mqtt->registerLoopEventHandler(function (MqttClient $mqtt, float $elapsedTime) use (&$nextCheck) {
            if ($elapsedTime < $nextCheck) {
                return;
            }

            $nextCheck = $elapsedTime + self::DEVICE_CHECK_INTERVAL;

            try {
                $this->announceDevices($mqtt);
            } catch (Throwable $e) {
                Log::error('[Integration] Looking for new devices failed', ['exception' => $e]);
            }
        });

        $mqtt->subscribe('localkit/#', fn (string $topic, string $message) => $this->handleMessage($topic, $message));

        $mqtt->loop(true);
    }

    /** Publishes state and discovery of every device not announced as it is now. */
    public function announceDevices(MqttClientContract $mqtt): void
    {
        foreach ($this->devices() as $device) {
            $key = $device::class . $device->id;
            $identity = [$device->name, HomeassistantHelper::deviceTopic($device)];

            if (($this->announced[$key] ?? null) === $identity) {
                continue;
            }

            // Also when it fails: retrying every few seconds would not fix it.
            $this->announced[$key] = $identity;

            try {
                if ($device instanceof BluetoothDevice) {
                    $definition = $device->device();
                    $configuration = $device->configuration();
                } else {
                    $definition = $device->definition();
                    $configuration = $definition->configurationDefinition();
                }

                $mqtt->publish(HomeassistantHelper::deviceTopic($device), $definition->toHomeassistant(), 0, true);

                (new AutoDiscoveryService($mqtt))->discover($configuration, $device);
            } catch (Throwable $e) {
                Log::error('[Integration] Announcing a device to Home Assistant failed', [
                    $device instanceof BluetoothDevice ? 'bluetooth_device' : 'device' => $device->id,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Nothing may escape from here: the MQTT library swallows whatever a
     * subscriber throws, so it would vanish without a trace.
     */
    public function handleMessage(string $topic, string $message): void
    {
        $payload = json_decode(str_replace(['True', 'False'], ['true', 'false'], $message), false);

        if (! $payload instanceof stdClass) {
            Log::debug('[Integration] Ignoring a message that is no JSON object', ['topic' => $topic, 'message' => $message]);

            return;
        }

        try {
            (new HomeassistantTopicService($this->devices()))->resolve($topic, $payload);
        } catch (Throwable $e) {
            Log::error('[Integration] Handling a Home Assistant command failed', ['topic' => $topic, 'exception' => $e]);
        }
    }

    /** Loaded on every use: this process outlives any change to the devices. */
    private function devices(): Collection
    {
        // toBase(): an Eloquent merge() would drop devices sharing an id.
        return Device::all()->toBase()->merge(BluetoothDevice::all());
    }
}
