<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Every log is split by day, so that old ones get deleted. */
class LogRotationTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/localkit-logs-' . uniqid();
        File::ensureDirectoryExists($this->storage . '/logs');
        $this->app->useStoragePath($this->storage);
        config([
            'logging.channels.unmatched.path' => storage_path('logs/unmatched.log'),
            'logging.channels.daily.days' => 2,
            'logging.channels.unmatched.days' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_the_log_of_a_device_in_debug_mode_is_rotated(): void
    {
        Device::create(['serial_number' => 'SN1', 'device_type' => 't4', 'firmware' => '1.0.0', 'mac' => 'aa', 'bt_mac' => 'bb', 'ap_mac' => 'cc', 'chip_id' => 'chip', 'timezone' => 1, 'locale' => 'Europe/Berlin', 'secret' => 'secret', 'mqtt_subdomain' => 'localkit', 'debug_mode' => true]);

        $this->assertRotated('device_SN1', fn () => $this->post('/6/t4/dev_signup', ['sn' => 'SN1']));
    }

    public function test_the_log_of_unmatched_routes_is_rotated(): void
    {
        $this->assertRotated('unmatched', fn () => $this->post('/6/t4/no_such_route'));
    }

    private function assertRotated(string $name, callable $write): void
    {
        foreach (['2026-01-01', '2026-01-02', '2026-01-03'] as $day) {
            File::put(storage_path("logs/{$name}-{$day}.log"), 'old');
        }

        $write();
        $this->app->forgetInstance('log');
        gc_collect_cycles();

        $this->assertSame(
            ["{$name}-2026-01-03.log", "{$name}-" . date('Y-m-d') . '.log'],
            array_map(basename(...), File::glob(storage_path("logs/{$name}*.log"))),
        );
    }
}
