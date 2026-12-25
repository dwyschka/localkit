<?php

namespace Tests\Feature;

use App\Console\Commands\LocalkitHomeassistant;
use App\Filament\Pages\ConfigurationPage;
use App\Homeassistant\Settings;
use App\Management\S6;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Home Assistant is configured under System -> Configuration only; anything
 * never saved there keeps the config defaults.
 */
class HomeassistantSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.enable.homeassistant' => false,
            'mqtt-client.connections.homeassistant.host' => 'default-host',
            'mqtt-client.connections.homeassistant-publisher.host' => 'default-host',
            'mqtt-client.connections.homeassistant.client_id' => 'defaultid_dev',
        ]);
    }

    public function test_without_stored_settings_the_defaults_are_kept(): void
    {
        $current = Settings::current();

        $this->assertFalse($current['enabled']);
        $this->assertSame('default-host', $current['host']);
        $this->assertSame('defaultid', $current['client_id']);
    }

    public function test_stored_settings_override_both_connections(): void
    {
        Settings::save([
            'enabled' => true,
            'host' => 'ui-host',
            'port' => 1884,
            'username' => 'ha',
            'password' => 'secret',
            'client_id' => 'uiid',
            'discovery_prefix' => 'ha',
        ]);

        $this->assertTrue(config('app.enable.homeassistant'));
        $this->assertSame('ha', config('petkit.discovery_prefix'));

        foreach (['homeassistant' => 'uiid_dev', 'homeassistant-publisher' => 'uiid_publisher_dev'] as $connection => $clientId) {
            $config = config("mqtt-client.connections.{$connection}");
            $this->assertSame('ui-host', $config['host']);
            $this->assertSame(1884, $config['port']);
            $this->assertSame('ha', $config['connection_settings']['auth']['username']);
            $this->assertSame('secret', $config['connection_settings']['auth']['password']);
            $this->assertSame($clientId, $config['client_id']);
        }
    }

    public function test_the_password_is_stored_encrypted(): void
    {
        Settings::save(['password' => 'secret']);

        $stored = Setting::where('key', 'homeassistant.password')->value('value');
        $this->assertNotSame('secret', $stored);
        $this->assertSame('secret', Settings::current()['password']);
    }

    public function test_saving_the_page_keeps_an_empty_password_and_restarts_the_service(): void
    {
        Settings::save(['password' => 'secret']);

        $s6 = Mockery::mock(S6::class);
        $s6->shouldReceive('restartOrStart')->once()->with('localkit-homeassistant')->andReturn(true);
        $this->app->instance(S6::class, $s6);

        $this->actingAs(User::factory()->create());

        Livewire::test(ConfigurationPage::class)
            ->assertSet('data.homeassistant.host', 'default-host')
            ->assertSet('data.homeassistant.password', null)
            ->set('data.homeassistant.enabled', true)
            ->set('data.homeassistant.host', 'ui-host')
            ->call('save')
            ->assertHasNoErrors();

        $current = Settings::current();
        $this->assertTrue($current['enabled']);
        $this->assertSame('ui-host', $current['host']);
        $this->assertSame('secret', $current['password']);
    }

    public function test_disabling_it_on_the_page_stops_the_service(): void
    {
        Settings::save(['enabled' => true, 'host' => 'ui-host']);

        $s6 = Mockery::mock(S6::class);
        $s6->shouldReceive('stop')->once()->with('localkit-homeassistant')->andReturn(true);
        $this->app->instance(S6::class, $s6);

        $this->actingAs(User::factory()->create());

        Livewire::test(ConfigurationPage::class)
            ->set('data.homeassistant.enabled', false)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_the_boot_check_reports_whether_the_service_is_needed(): void
    {
        $this->artisan('localkit:homeassistant --check')->assertExitCode(LocalkitHomeassistant::EXIT_DISABLED);

        Settings::save(['enabled' => true, 'host' => 'ui-host']);

        $this->artisan('localkit:homeassistant --check')->assertExitCode(0);
    }

    public function test_a_host_is_required_once_enabled(): void
    {
        $this->app->instance(S6::class, Mockery::mock(S6::class));
        $this->actingAs(User::factory()->create());

        Livewire::test(ConfigurationPage::class)
            ->set('data.homeassistant.enabled', true)
            ->set('data.homeassistant.host', '')
            ->call('save')
            ->assertHasErrors(['data.homeassistant.host']);
    }

    public function test_an_existing_env_setup_is_imported_once(): void
    {
        $migration = require database_path('migrations/2026_12_25_120100_import_homeassistant_settings_from_env.php');

        putenv('HOMEASSISTANT_HOST=10.0.0.5');
        putenv('HOMEASSISTANT_AUTH_PASSWORD=secret');
        try {
            $migration->up();
        } finally {
            putenv('HOMEASSISTANT_HOST');
            putenv('HOMEASSISTANT_AUTH_PASSWORD');
        }

        $current = Settings::current();
        // LOCALKIT_HOMEASSISTANT_ENABLE was unset, and it defaulted to on.
        $this->assertTrue($current['enabled']);
        $this->assertSame('10.0.0.5', $current['host']);
        $this->assertSame('secret', $current['password']);

        // Settings saved in the panel since are never overwritten.
        Settings::save(['host' => 'ui-host']);
        putenv('HOMEASSISTANT_HOST=10.0.0.6');
        try {
            $migration->up();
        } finally {
            putenv('HOMEASSISTANT_HOST');
        }
        $this->assertSame('ui-host', Settings::current()['host']);
    }

    public function test_the_service_is_only_listed_while_the_integration_is_on(): void
    {
        $s6 = Mockery::mock(S6::class);
        $s6->shouldReceive('listRunningServices')->andReturn(['localkit-homeassistant', 'localkit-listen']);
        $this->app->instance(S6::class, $s6);

        $this->assertSame(['localkit-listen'], array_column((new Service)->getRows(), 'name'));

        Settings::save(['enabled' => true, 'host' => 'ui-host']);

        $this->assertEqualsCanonicalizing(
            ['localkit-homeassistant', 'localkit-listen'],
            array_column((new Service)->getRows(), 'name'),
        );
    }
}
