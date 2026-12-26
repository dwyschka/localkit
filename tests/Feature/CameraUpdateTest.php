<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Models\Device;
use App\Models\User;
use App\Petkit\TelnetClient;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** The "Update" button of the cameras, which runs our installer on them. */
class CameraUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $latest = '2.1.0';

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.enable.homeassistant' => false,
            'localkit.ota_repository' => 'https://tool.test',
            'petkit.telnet_username' => 'root',
            'petkit.telnet_password' => 'secret',
        ]);

        Http::preventStrayRequests();
        Http::fake(['tool.test/scripts.json' => fn () => Http::response([
            ['device_type' => 'd4sh2', 'name' => 'install', 'version' => $this->latest],
        ])]);

        $this->actingAs(User::factory()->create());
    }

    private function device(string $type = 'd4sh'): Device
    {
        return Device::create([
            'device_type' => $type,
            'serial_number' => 'UP' . $type,
            'name' => 'Kitchen',
            'petkit_id' => 1,
            'firmware' => '1',
            'mac' => '00:00:00:00:00:00',
            'bt_mac' => '',
            'ap_mac' => '',
            'chip_id' => '',
            'mqtt_subdomain' => 'x',
            'secret' => 'x',
            'timezone' => 'UTC',
            'locale' => 'en',
            'configuration' => ['states' => ['ipAddress' => '10.0.0.7']],
        ]);
    }

    private function cameraAnswers(string $version = '', string $state = '', string $start = "started\r\n"): void
    {
        $telnet = Mockery::mock(TelnetClient::class);
        $telnet->shouldReceive('login')->with('root', 'secret');
        $telnet->shouldReceive('close');
        $telnet->shouldReceive('exec')->andReturnUsing(function (string $command) use ($version, $state, $start) {
            $this->commands[] = $command;

            return $command . "\r\n" . match (true) {
                str_contains($command, 'wget') => $start,
                str_contains($command, 'version') => $version . "done\r\n",
                default => $state . "done\r\n",
            } . '[root@10.0.0.7 /]#';
        });

        $this->app->bind(TelnetClient::class, fn () => $telnet);
    }

    private function installs(): array
    {
        return array_values(array_filter($this->commands, fn (string $command) => str_contains($command, 'wget')));
    }

    public function test_an_older_version_is_offered_and_installed(): void
    {
        $device = $this->device();
        $this->cameraAnswers("2.0.0\r\n");
        $action = TestAction::make('Update')->table($device);

        $page = Livewire::test(ListDevices::class)
            ->mountAction($action)
            ->assertMountedActionModalSee('Version 2.1.0 is available, 2.0.0 is installed.');
        $this->assertSame([], $this->installs());

        $page->callMountedAction()->assertNotified('Installing version 2.1.0');

        $this->assertCount(1, $this->installs());
        // The cameras cannot do HTTPS.
        $this->assertStringContainsString("'http://tool.test/scripts/d4sh2/2.1.0/install'", $this->installs()[0]);
        // TelnetClient would take them for the prompt.
        $this->assertDoesNotMatchRegularExpression('/[$#]/', $this->installs()[0]);
    }

    public function test_it_asks_to_install_the_latest_when_the_version_is_unknown(): void
    {
        $device = $this->device();
        $this->cameraAnswers(state: "[FAIL] /opt has only 3 KiB free\r\n");

        Livewire::test(EditDevice::class, ['record' => $device->getKey()])
            ->mountAction('Update')
            ->assertMountedActionModalSee('The installed version could not be determined. Do you want to install the latest version, 2.1.0?')
            ->assertMountedActionModalSee('The last attempt failed: /opt has only 3 KiB free')
            ->callMountedAction()
            ->assertNotified('Installing version 2.1.0');

        $this->assertCount(1, $this->installs());
    }

    public function test_the_same_or_a_newer_version_is_up_to_date(): void
    {
        $device = $this->device();

        foreach (['2.1.0', '2.2.0'] as $installed) {
            $this->cameraAnswers("{$installed}\r\n");

            Livewire::test(ListDevices::class)
                ->mountAction(TestAction::make('Update')->table($device))
                ->assertNotified('Up to date');
        }

        $this->assertSame([], $this->installs());
    }

    public function test_there_is_never_a_second_installer(): void
    {
        $device = $this->device();
        $action = TestAction::make('Update')->table($device);

        $this->cameraAnswers(state: "running\r\n");
        Livewire::test(ListDevices::class)->mountAction($action)->assertNotified('An update is being installed');
        $this->assertSame([], $this->installs());

        // Started by someone else while the question was open.
        $this->cameraAnswers(start: "busy\r\n");
        Livewire::test(ListDevices::class)->callAction($action)->assertNotified('An update is being installed');
    }

    public function test_an_unreachable_camera_is_reported(): void
    {
        $device = $this->device();
        $telnet = Mockery::mock(TelnetClient::class);
        $telnet->shouldReceive('login')->andThrow(new RuntimeException('offline'));
        $telnet->shouldReceive('close')->once();
        $this->app->bind(TelnetClient::class, fn () => $telnet);

        Livewire::test(ListDevices::class)
            ->mountAction(TestAction::make('Update')->table($device))
            ->assertNotified('The camera cannot be updated');
    }

    public function test_a_version_that_is_none_never_reaches_the_camera(): void
    {
        $device = $this->device();
        $this->latest = '2.1.0; reboot';
        $this->app->bind(TelnetClient::class, fn () => $this->fail('No telnet expected'));

        Livewire::test(ListDevices::class)
            ->mountAction(TestAction::make('Update')->table($device))
            ->assertNotified('No update information available');
    }

    public function test_only_devices_with_an_installer_have_it(): void
    {
        // No live view, but an installer.
        Livewire::test(ListDevices::class)
            ->assertActionVisible(TestAction::make('Update')->table($this->device('t5')));

        Livewire::test(ListDevices::class)
            ->assertActionHidden(TestAction::make('Update')->table($this->device('t4')));
    }

    public function test_the_installed_firmware_is_no_ota(): void
    {
        $device = $this->device('t4');
        $device->update(['mqtt_connected' => 1, 'firmware' => '1.652']);
        Http::fake(['tool.test/repository.json' => Http::response([['id' => 1, 'device_type' => 't4', 'version' => '1.652']])]);

        Livewire::test(ListDevices::class)
            ->mountAction(TestAction::make('Check OTA')->table($device))
            ->assertNotified('No OTA available');
    }
}
