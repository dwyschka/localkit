<?php

namespace Tests\Feature;

use App\Filament\Pages\ConfigurationPage;
use App\Localkit\Settings;
use App\Localkit\UpdateCheck;
use App\Models\Device;
use App\Models\User;
use App\Petkit\TelnetClient;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * New versions of Localkit and of the camera installers are announced behind
 * the bell, once per version.
 */
class UpdateCheckTest extends TestCase
{
    use RefreshDatabase;

    private string $release = '99.0.0';

    private array $scripts = [
        ['device_type' => 'd4sh2', 'name' => 'install', 'version' => '2.1.0'],
        ['device_type' => 'd4sh2', 'name' => 'other', 'version' => '9.0.0'],
    ];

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
        Http::fake([
            'api.github.com/*' => fn () => Http::response(['tag_name' => $this->release]),
            'tool.test/scripts.json' => fn () => Http::response($this->scripts),
        ]);
    }

    private function camera(string $type = 'd4sh'): Device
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

    private function telnetAnswers(string $output): void
    {
        $telnet = Mockery::mock(TelnetClient::class);
        $telnet->shouldReceive('login')->with('root', 'secret');
        $telnet->shouldReceive('exec')->andReturnUsing(fn (string $command) => str_replace('echo ', "echo\r\r\n ", $command) . "\r\n{$output}[root@10.0.0.7 /]#");
        $telnet->shouldReceive('close');

        $this->app->bind(TelnetClient::class, function ($app, array $parameters) use ($telnet) {
            $this->assertSame('10.0.0.7', $parameters['host']);

            return $telnet;
        });
    }

    public function test_a_new_localkit_release_is_announced_once_per_version(): void
    {
        $user = User::factory()->create();

        $this->artisan('app:check-updates')->assertSuccessful();
        $this->artisan('app:check-updates')->assertSuccessful();

        $data = $user->notifications()->sole()->data;
        $this->assertSame('Update available for Localkit', $data['title']);
        $this->assertStringContainsString('99.0.0', $data['body']);
        $this->assertSame('https://github.com/dwyschka/localkit/releases/tag/99.0.0', $data['actions'][0]['url']);

        $this->release = '99.1.0';
        $this->artisan('app:check-updates')->assertSuccessful();
        $this->assertCount(2, $user->notifications()->get());
    }

    public function test_the_running_or_an_older_version_is_no_update(): void
    {
        $running = json_decode(file_get_contents(base_path('composer.json')), true)['version'];

        foreach ([$running, '0.9.0', 'nightly'] as $this->release) {
            $this->assertSame([], (new UpdateCheck)->updates());
        }
    }

    public function test_an_outdated_camera_is_found_by_its_version_file(): void
    {
        $this->release = '0.0.1';
        $device = $this->camera();
        $this->telnetAnswers("2.0.0\r\ndone\r\n");

        $this->assertSame([[
            'key' => "device.{$device->id}",
            'name' => 'Kitchen',
            'installed' => '2.0.0',
            'latest' => '2.1.0',
            'url' => 'https://localkit.io/supported-devices.html',
        ]], (new UpdateCheck)->updates());

        $this->telnetAnswers("2.1.0\r\ndone\r\n");
        $this->assertSame([], (new UpdateCheck)->updates());
    }

    public function test_a_camera_without_a_version_file_has_an_older_version(): void
    {
        $this->release = '0.0.1';
        $this->camera();
        $this->telnetAnswers("done\r\n");
        $user = User::factory()->create();

        $this->artisan('app:check-updates')->expectsOutput('Kitchen: older version -> 2.1.0')->assertSuccessful();
        $this->artisan('app:check-updates')->assertSuccessful();

        $this->assertSame('Version 2.1.0 is out, an older version is installed.', $user->notifications()->sole()->data['body']);
    }

    public function test_no_version_file_means_nothing_while_the_latest_leaves_none_either(): void
    {
        $this->release = '0.0.1';
        $this->scripts[0]['version'] = '2.0.0';
        $this->camera();
        $this->telnetAnswers("done\r\n");

        $check = new UpdateCheck;
        $this->assertSame([], $check->updates());
        $this->assertSame(['Kitchen'], $check->unknown());
    }

    public function test_a_camera_that_is_offline_or_cut_off_is_unknown(): void
    {
        $this->release = '0.0.1';
        $this->camera();
        $this->telnetAnswers('');

        $check = new UpdateCheck;
        $this->assertSame([], $check->updates());
        $this->assertSame(['Kitchen'], $check->unknown());

        $telnet = Mockery::mock(TelnetClient::class);
        $telnet->shouldReceive('login')->andThrow(new RuntimeException('offline'));
        $telnet->shouldReceive('close')->once();
        $this->app->bind(TelnetClient::class, fn () => $telnet);

        $this->assertSame([], $check->updates());
        $this->assertSame(['Kitchen'], $check->unknown());
    }

    public function test_cameras_without_a_published_installer_are_left_alone(): void
    {
        $this->release = '0.0.1';
        $this->camera('t7');
        $this->app->bind(TelnetClient::class, fn () => $this->fail('No telnet expected'));

        $check = new UpdateCheck;
        $this->assertSame([], $check->updates());
        $this->assertSame([], $check->unknown());
    }

    public function test_without_internet_access_nothing_breaks(): void
    {
        Http::swap(new Factory);
        Http::fake(fn () => Http::failedConnection());
        $this->camera();

        $check = new UpdateCheck;
        $this->assertSame([], $check->updates());
        $this->assertSame(['api.github.com', 'tool.test'], $check->unreachable());
    }

    public function test_it_can_be_switched_off_and_run_by_hand(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(ConfigurationPage::class)
            ->set('data.updates.enabled', false)
            ->call('saveSection', 'updates')
            ->assertHasNoErrors();

        $this->assertFalse(Settings::forForm()['updates']['enabled']);
        $this->artisan('app:check-updates')->assertSuccessful();
        Http::assertNothingSent();

        Livewire::test(ConfigurationPage::class)
            ->callAction(TestAction::make('updatesCheck')->schemaComponent('updates', 'form'))
            ->assertNotified('Updates available');

        $this->assertCount(1, $user->notifications()->get());
    }
}
