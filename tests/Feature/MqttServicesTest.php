<?php

namespace Tests\Feature;

use App\Console\Commands\LocalkitHomeassistant;
use App\Console\Commands\LocalkitListen;
use App\Jobs\PublishDiscernUpdate;
use App\Models\Device;
use App\MQTT\Broker;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use PhpMqtt\Client\Contracts\MqttClient;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/** The long-running MQTT services: devices added later, and failures that must not vanish. */
class MqttServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    private function device(string $serial, string $type = 't4'): Device
    {
        return Device::create([
            'serial_number' => $serial,
            'device_type' => $type,
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'chip_id' => 'chip',
            'timezone' => 2,
            'locale' => 'Europe/Berlin',
        ]);
    }

    private function listener(): LocalkitListen
    {
        $command = new LocalkitListen;
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

        return $command;
    }

    private function errorTopic(Device $device): string
    {
        return sprintf('/sys/%s/%s/thing/event/error_over/post', $device->productKey(), $device->deviceName());
    }

    private function fakeBroker(): Mockery\MockInterface
    {
        $broker = Mockery::mock(Broker::class);
        $this->app->instance('mqtt.devices', $broker);

        return $broker;
    }

    public function test_the_listener_serves_a_device_that_signed_up_after_it_started(): void
    {
        $this->fakeBroker()->shouldReceive('send');
        $listener = $this->listener();
        $listener->handleMessage('unrelated', '{}');

        $device = $this->device('NEW0000001');
        $device->update(['error' => 'jam']);
        $listener->handleMessage($this->errorTopic($device), '{"id":"1","params":{}}');

        $this->assertNull($device->fresh()->error);
    }

    public function test_the_listener_logs_malformed_messages_and_goes_on(): void
    {
        Log::spy();
        $device = $this->device('BAD0000001');

        $listener = $this->listener();
        $listener->handleMessage('localkit/clients', 'no json');
        $listener->handleMessage($this->errorTopic($device), 'no json');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === '[MQTT] Ignoring a malformed message')->twice();
    }

    public function test_the_listener_logs_any_error_of_a_handler(): void
    {
        Log::spy();
        $this->fakeBroker()->shouldReceive('send')->andThrow(new \TypeError('broken'));
        $device = $this->device('ERR0000001');

        $this->listener()->handleMessage($this->errorTopic($device), '{"id":"1","params":{}}');

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === '[MQTT] Handling a message failed'
            && $context['device'] === $device->id)->once();
    }

    public function test_home_assistant_learns_about_new_and_renamed_devices_once(): void
    {
        $published = [];
        $mqtt = Mockery::mock(MqttClient::class);
        $mqtt->shouldReceive('publish')->andReturnUsing(function (string $topic) use (&$published) {
            $published[] = $topic;
        });

        $command = new LocalkitHomeassistant;
        $command->announceDevices($mqtt);
        $this->assertSame([], $published);

        $device = $this->device('HAN0000001');
        $command->announceDevices($mqtt);
        $this->assertNotEmpty(array_filter($published, fn ($topic) => str_ends_with($topic, '/config')));

        $count = count($published);
        $command->announceDevices($mqtt);
        $this->assertCount($count, $published);

        $device->update(['name' => 'Kitchen']);
        $command->announceDevices($mqtt);
        $this->assertCount(2 * $count, $published);
    }

    public function test_home_assistant_ignores_payloads_that_are_no_object(): void
    {
        Log::spy();

        (new LocalkitHomeassistant)->handleMessage('localkit/t4/x', 'ON');

        Log::shouldNotHaveReceived('error');
    }

    public function test_new_pet_photos_are_announced_right_away_and_survive_a_dead_broker(): void
    {
        config(['queue.default' => 'database']);
        $this->device('DSC0000001', 'd4sh');

        $broker = $this->fakeBroker();
        $broker->shouldReceive('send')->once()->ordered();
        $broker->shouldReceive('send')->once()->ordered()->andThrow(new RuntimeException('offline'));

        PublishDiscernUpdate::dispatchForAllDevices();
        PublishDiscernUpdate::dispatchForAllDevices();

        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_failed_sign_up_reveals_no_details(): void
    {
        Device::creating(fn () => throw new RuntimeException('internal detail'));

        $response = $this->post('/6/t4/dev_signup', ['sn' => 'SGN0000001', 'locale' => 'Europe/Berlin']);

        $response->assertOk()->assertExactJson(['result' => 'error', 'message' => 'Sign-up failed']);
    }
}
