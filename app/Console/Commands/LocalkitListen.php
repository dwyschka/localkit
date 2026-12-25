<?php

namespace App\Console\Commands;

use App\Http\Resources\MQTT\SuccessResource;
use App\Localkit\Settings;
use App\Models\Device;
use App\MQTT\Broker;
use App\MQTT\GenericReply;
use App\MQTT\Localkit;
use App\MQTT\OtaMessage;
use App\MQTT\UserGet;
use App\Petkit\DeviceDefinition;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\MqttClient;
use stdClass;
use Throwable;

class LocalkitListen extends Command
{
    public static $topics = [
        '/#'
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'localkit:listen';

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
        $mqtt = Broker::devices()->listen();
        pcntl_signal(SIGINT, function () use ($mqtt) {
            $mqtt->interrupt();
        });

        $this->output->writeln('[MQTT] Listening for messages');
        $mqtt->subscribe('#', fn (string $topic, string $message) => $this->handleMessage($topic, $message), MqttClient::QOS_AT_MOST_ONCE);

        $mqtt->loop(true, false);
    }

    /**
     * Nothing may escape from here: the MQTT library swallows whatever a
     * subscriber throws, so it would vanish without a trace.
     */
    public function handleMessage(string $topic, string $message): void
    {
        try {
            // This process runs forever: pick up settings saved in the panel since.
            Settings::apply();

            $this->output->writeln(sprintf('[MQTT] Received %s %s', $topic, json_encode($message)));

            if (Localkit::isLocalkitTopic($topic)) {
                $clients = json_decode($message, false);

                if (! is_array($clients)) {
                    Log::warning('[MQTT] Ignoring a malformed message', ['topic' => $topic, 'message' => $message]);

                    return;
                }

                Localkit::route($topic, $clients);

                return;
            }

            // Loaded per message, never kept: a device that signed up since is
            // served right away, and a state handler, which saves the whole
            // configuration, never writes an old copy over a change made
            // elsewhere (e.g. a schedule edited in the panel).
            $definitions = Device::all()->map(fn (Device $device) => $device->definition());

            $this->logUnknownDeviceTopic($topic, $message, $definitions);

            foreach ($definitions as $definition) {
                $this->handleDeviceMessage($definition, $topic, $message);
            }
        } catch (Throwable $e) {
            $this->reportFailure($topic, $e);
        }
    }

    private function handleDeviceMessage(DeviceDefinition $definition, string $topic, string $message): void
    {
        $device = $definition->getDevice();

        if ($device->debug_mode && str_contains($topic, $device->deviceName())) {
            $this->logDeviceMqttMessage($device, $topic, $message);
        }

        $callback = $definition->stateTopics()[$topic] ?? null;

        if ($callback === null) {
            return;
        }

        $payload = json_decode($message, false);

        // An empty message is fine, the handlers accept null.
        if ($message !== '' && ! $payload instanceof stdClass) {
            Log::warning('[MQTT] Ignoring a malformed message', ['device' => $device->id, 'topic' => $topic, 'message' => $message]);

            return;
        }

        $this->output->writeln(sprintf('[MQTT] Handling %s', $topic));

        try {
            $callback($device, $topic, $payload);
        } catch (Throwable $e) {
            $this->reportFailure($topic, $e, $device);
        }
    }

    private function reportFailure(string $topic, Throwable $e, ?Device $device = null): void
    {
        $this->output->writeln(sprintf('<error>[MQTT] Handling failed: %s</error>', $e->getMessage()));
        Log::error('[MQTT] Handling a message failed', ['device' => $device?->id, 'topic' => $topic, 'exception' => $e]);
    }

    /**
     * Log any topic that references one of our devices but that we don't
     * already handle, so unexpected topics don't slip by unnoticed.
     */
    private function logUnknownDeviceTopic(string $topic, string $message, Collection $definitions): void
    {
        $referencesDevice = $definitions
            ->contains(fn ($definition) => str_contains($topic, $definition->getDevice()->deviceName()));

        if (! $referencesDevice) {
            return;
        }

        $known = $definitions
            ->contains(fn ($definition) => array_key_exists($topic, $definition->stateTopics())
                || in_array($topic, $definition->subscribedTopics(), true));

        if ($known) {
            return;
        }

        $this->output->writeln(sprintf('<comment>[MQTT] Unknown device topic %s</comment>', $topic));

        $channel = Log::build([
            'driver' => 'daily',
            'path' => storage_path('logs/localkit_unknown_topics.log'),
            'level' => 'debug',
            'days' => config('logging.channels.daily.days'),
        ]);

        Log::stack([$channel])->debug('[MQTT] ' . $topic, [
            'topic' => $topic,
            'message' => $message,
        ]);
    }

    private function logDeviceMqttMessage(Device $device, string $topic, string $message): void
    {
        $channel = Log::build([
            'driver' => 'daily',
            'path' => storage_path('logs/device_' . $device->serial_number . '.log'),
            'level' => 'debug',
            'days' => config('logging.channels.daily.days'),
        ]);

        Log::stack([$channel, config('logging.default')])->debug('[MQTT] ' . $topic, [
            'topic' => $topic,
            'message' => $message,
        ]);
    }

}
