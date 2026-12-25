<?php

namespace App\Console\Commands;

use App\Helpers\HomeassistantHelper;
use App\Homeassistant\Publisher;
use App\Homeassistant\AutoDiscoveryService;
use App\Homeassistant\HomeassistantTopicService;
use App\Models\BluetoothDevice;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Facades\MQTT;

class LocalkitHomeassistant extends Command
{
    /** Tells s6 (s6/services/localkit-homeassistant/finish) not to restart. */
    public const EXIT_DISABLED = 125;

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
        $mqtt = MQTT::connection('homeassistant');

        $devices = Device::all();
        $bluetoothDevices = BluetoothDevice::all();

        $devices = collect($devices)->merge($bluetoothDevices);


        $devices->each(function (Device|BluetoothDevice $device) use ($mqtt) {

            if($device instanceof BluetoothDevice) {
                $definition = $device->device();
                $configuration = $device->configuration();
            } else {
                $definition = $device->definition();
                $configuration = $definition->configurationDefinition();
            }

            $mqtt->publish(HomeassistantHelper::deviceTopic($device), $definition->toHomeassistant(), 0, true);


            $service = new AutoDiscoveryService($mqtt);

            $service->discover($configuration, $device);
        });


        $service = new HomeassistantTopicService($devices);

        $mqtt->subscribe('localkit/#', function ($topic, $message) use ($service) {
            $message = str_replace(['True', 'False'], ['true', 'false'], $message);
            $service->resolve($topic, json_decode($message, false));
        });

        $mqtt->loop(true);
    }
}
