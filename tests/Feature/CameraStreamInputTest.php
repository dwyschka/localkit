<?php

namespace Tests\Feature;

use App\Management\Rtsp;
use App\Models\Device;
use Tests\TestCase;

class CameraStreamInputTest extends TestCase
{
    private function input(bool $audio = false): array
    {
        $device = new Device;
        $device->configuration = ['states' => ['ipAddress' => '10.0.0.5']];

        return app(Rtsp::class)->ffmpegInput($device, $audio);
    }

    public function test_the_first_keyframe_is_not_thrown_away(): void
    {
        $this->assertNotContains('nobuffer', $this->input());
    }

    public function test_a_hung_camera_runs_into_a_timeout(): void
    {
        config(['camera.rtsp.timeout' => 7]);

        $input = $this->input();

        $this->assertSame('7000000', $input[array_search('-timeout', $input, true) + 1]);
    }

    public function test_audio_is_only_requested_on_demand(): void
    {
        $this->assertContains('-allowed_media_types', $this->input());
        $this->assertNotContains('-allowed_media_types', $this->input(audio: true));
    }
}
