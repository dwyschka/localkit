<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Localkit\CameraInstaller;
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

/** The installer's output, shown in the panel while an update runs. */
class CameraUpdateLogTest extends TestCase
{
    use RefreshDatabase;

    /** The installer log on the camera; null when there is none, false when it does not answer. */
    private string|false|null $log = '';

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
        Http::fake(['tool.test/scripts.json' => Http::response([
            ['device_type' => 'd4sh2', 'name' => 'install', 'version' => '2.1.0'],
        ])]);

        $this->app->bind(TelnetClient::class, fn () => $this->telnet());
        $this->actingAs(User::factory()->create());
    }

    private function telnet(): TelnetClient
    {
        $telnet = Mockery::mock(TelnetClient::class);
        $telnet->shouldReceive('close');
        $telnet->shouldReceive('login')->andReturnUsing(function () {
            if ($this->log === false) {
                throw new RuntimeException('Telnet connect to 10.0.0.7:23 failed: Connection refused');
            }
        });
        $telnet->shouldReceive('exec')->andReturnUsing(function (string $command) {
            $this->commands[] = $command;

            return $command . "\r\n" . match (true) {
                str_contains($command, 'wget') => "started\r\n",
                str_contains($command, 'lk-log') => "lk-log-begin\r\n"
                    . match (true) {
                        // As busybox sh: the redirect fails before the command runs.
                        $this->log === null => str_contains($command, 'test -f /tmp/localkit-update.log &&')
                            ? '' : "-sh: can't open /tmp/localkit-update.log: no such file\r\n",
                        $this->log === '' => '',
                        default => str_replace("\n", "\r\n", $this->log) . "\r\n",
                    }
                    . "\r\nlk-log-end\r\n",
                str_contains($command, 'version') => "2.0.0\r\ndone\r\n",
                default => "done\r\n",
            } . '[root@10.0.0.7 /]#';
        });

        return $telnet;
    }

    private function device(): Device
    {
        return Device::create([
            'device_type' => 'd4sh', 'serial_number' => 'UPd4sh', 'name' => 'Kitchen', 'petkit_id' => 1,
            'firmware' => '1', 'mac' => '00:00:00:00:00:00', 'bt_mac' => '', 'ap_mac' => '', 'chip_id' => '',
            'mqtt_subdomain' => 'x', 'secret' => 'x', 'timezone' => 'UTC', 'locale' => 'en',
            'configuration' => ['states' => ['ipAddress' => '10.0.0.7']],
        ]);
    }

    public function test_the_log_is_read_whole_and_without_prompt_characters(): void
    {
        $this->log = "[INFO] /opt free: 812 KiB\n\n[ OK ] rpd";

        $this->assertSame(['[INFO] /opt free: 812 KiB', '', '[ OK ] rpd'], app(CameraInstaller::class)->log($this->device()));
        // TelnetClient would take them for the prompt.
        $this->assertDoesNotMatchRegularExpression('/[$#]/', last($this->commands));
    }

    public function test_installing_opens_the_log_in_the_list(): void
    {
        $device = $this->device();

        Livewire::test(ListDevices::class)
            ->callAction(TestAction::make('Update')->table($device))
            ->assertNotified('Installing version 2.1.0')
            ->assertActionMounted(TestAction::make('updateLog')->table($device));
    }

    public function test_installing_opens_the_log_on_the_device_page(): void
    {
        $this->log = "[INFO] downloading\n[WARN] no <rwd>";

        Livewire::test(EditDevice::class, ['record' => $this->device()->getKey()])
            ->callAction('Update')
            ->assertActionMounted('updateLog')
            ->assertMountedActionModalSee('[INFO] downloading')
            ->assertMountedActionModalSeeHtml('[WARN] no &lt;rwd&gt;')
            ->assertMountedActionModalSeeHtml('wire:poll.3s');
    }

    public function test_the_last_output_stays_through_the_reboot(): void
    {
        $device = $this->device();
        $this->log = "[ OK ] version 2.1.0\nREBOOT";

        $page = Livewire::test(EditDevice::class, ['record' => $device->getKey()])
            ->mountAction('updateLog')
            ->assertMountedActionModalSee('REBOOT');

        $this->log = false;
        $page->call('$refresh')
            ->assertMountedActionModalSee('REBOOT')
            ->assertMountedActionModalSee('The camera does not answer.');

        // Back, with /tmp emptied.
        $this->log = '';
        $page->call('$refresh')
            ->assertMountedActionModalSee('REBOOT')
            ->assertMountedActionModalSee('The camera has restarted since');
    }

    public function test_a_camera_without_a_log_file_says_so(): void
    {
        $this->log = null;

        $this->assertSame([], app(CameraInstaller::class)->log($this->device()));
    }

    public function test_a_camera_without_output_says_so(): void
    {
        Livewire::test(EditDevice::class, ['record' => $this->device()->getKey()])
            ->mountAction('updateLog')
            ->assertMountedActionModalSee('No installer output on the camera.');
    }
}
