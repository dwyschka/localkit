<?php

namespace Tests\Feature;

use App\Management\Thumbnail;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CameraThumbnailTest extends TestCase
{
    use RefreshDatabase;

    /** Stands in for ffmpeg: prints "picture 1", "picture 2", ... */
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->directory = sys_get_temp_dir().'/thumbnail-'.uniqid();
        mkdir($this->directory);
        file_put_contents("{$this->directory}/ffmpeg", <<<'SH'
            #!/bin/sh
            cd "$(dirname "$0")"
            echo x >> calls
            [ -e down ] && exit 1
            printf "picture %d" $(wc -l < calls)
            SH);
        chmod("{$this->directory}/ffmpeg", 0755);

        config(['camera.ffmpeg' => "{$this->directory}/ffmpeg", 'camera.thumbnail.ttl' => 60]);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->directory}/*"));
        rmdir($this->directory);

        parent::tearDown();
    }

    private function device(bool $connected = true): Device
    {
        return Device::withoutEvents(fn () => Device::create([
            'device_type' => 'd4h',
            'name' => 'Feeder',
            'serial_number' => 'SN1',
            'petkit_id' => '100',
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'mqtt_connected' => $connected,
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'chip_id' => 'chip',
            'timezone' => 2,
            'locale' => 'Europe/Berlin',
            'configuration' => ['states' => ['ipAddress' => '10.0.0.5']],
        ]));
    }

    private function thumbnail(Device $device): TestResponse
    {
        return $this->get("/camera/{$device->id}/thumbnail");
    }

    private function captures(): int
    {
        return is_file("{$this->directory}/calls") ? count(file("{$this->directory}/calls")) : 0;
    }

    private function cameraDown(): void
    {
        touch("{$this->directory}/down");
    }

    public function test_the_stored_picture_is_served_until_it_is_due(): void
    {
        $device = $this->device();

        $this->thumbnail($device)->assertOk()->assertContent('picture 1');
        $this->thumbnail($device)->assertOk()->assertContent('picture 1');

        $this->assertSame(1, $this->captures());
    }

    public function test_an_old_picture_is_served_at_once_and_renewed_afterwards(): void
    {
        $device = $this->device();
        $this->thumbnail($device);
        $url = app(Thumbnail::class)->url($device);

        $this->travel(61)->seconds();

        $this->assertNotSame($url, app(Thumbnail::class)->url($device));
        $this->thumbnail($device)->assertContent('picture 1');
        $this->assertSame(2, $this->captures());
        $this->assertSame('picture 2', app(Thumbnail::class)->get($device));
    }

    public function test_an_offline_device_keeps_its_last_picture_in_grey(): void
    {
        $device = $this->device();
        $this->thumbnail($device);
        $this->get('/devices')->assertOk()->assertSee('/thumbnail?v=', false)->assertDontSee('grayscale(1)', false);

        Device::withoutEvents(fn () => $device->update(['mqtt_connected' => false]));
        $this->travel(1)->hours();

        $this->thumbnail($device)->assertOk()->assertContent('picture 1');
        $this->assertSame(1, $this->captures());
        $this->get('/devices')->assertSee('/thumbnail?v=', false)->assertSee('grayscale(1)', false);
    }

    public function test_a_camera_that_stops_answering_turns_grey_until_it_is_back(): void
    {
        $device = $this->device();
        $this->thumbnail($device);
        $this->cameraDown();

        $this->travel(61)->seconds();
        $this->thumbnail($device)->assertOk()->assertContent('picture 1');
        $this->assertTrue(app(Thumbnail::class)->offline($device));

        // Not asked again with every request.
        $this->thumbnail($device);
        $this->assertSame(2, $this->captures());

        unlink("{$this->directory}/down");
        $this->travel(61)->seconds();
        $this->thumbnail($device);
        $this->assertFalse(app(Thumbnail::class)->offline($device));
    }

    public function test_without_any_picture_a_dead_camera_is_not_asked_every_time(): void
    {
        $device = $this->device(connected: false);
        $this->cameraDown();

        $this->thumbnail($device)->assertStatus(503);
        $this->thumbnail($device)->assertStatus(503);

        $this->assertSame(1, $this->captures());
    }

    public function test_the_picture_goes_with_the_device(): void
    {
        $device = $this->device();
        $this->thumbnail($device);

        $device->delete();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
