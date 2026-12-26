<?php

namespace Tests\Feature;

use App\Management\Webrtc;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CameraWhipTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = '0123456789abcdef0123456789abcdef';

    private const OFFER = "v=0\r\no=- 1 1 IN IP4 127.0.0.1\r\n";

    private function device(?string $ip = '10.0.0.5', string $type = 'd4h'): Device
    {
        $serial = 'SN'.(Device::count() + 1);

        return Device::withoutEvents(fn () => Device::create([
            'device_type' => $type,
            'name' => 'Feeder',
            'serial_number' => $serial,
            'petkit_id' => (string) (Device::count() + 100),
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'chip_id' => 'chip',
            'timezone' => 2,
            'locale' => 'Europe/Berlin',
            'configuration' => ['states' => ['ipAddress' => $ip]],
        ]));
    }

    private function offer(Device $device, string $body = self::OFFER)
    {
        return $this->actingAs(User::factory()->create())
            ->call('POST', "/camera/{$device->id}/whip", server: ['CONTENT_TYPE' => 'application/sdp'], content: $body);
    }

    public function test_the_offer_is_relayed_and_the_answer_returned(): void
    {
        Http::fake(['10.0.0.5:8555/*' => Http::response('v=0 answer', 201, ['Location' => '/whip/'.self::SESSION])]);
        $device = $this->device();

        $this->offer($device)
            ->assertStatus(201)
            ->assertContent('v=0 answer')
            ->assertHeader('Location', "/camera/{$device->id}/whip/".self::SESSION);

        Http::assertSent(fn ($request) => $request->url() === 'http://10.0.0.5:8555/whip?stream=0'
            && $request->body() === self::OFFER
            && $request->hasHeader('Content-Type', 'application/sdp'));
    }

    public function test_the_configured_login_is_sent_to_the_device(): void
    {
        config(['camera.webrtc.username' => 'localkit', 'camera.webrtc.password' => 'secret']);
        Http::fake(['*' => Http::response('v=0 answer', 201, ['Location' => '/whip/'.self::SESSION])]);

        $this->offer($this->device())->assertStatus(201);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode('localkit:secret')));
    }

    public function test_without_a_login_none_is_sent(): void
    {
        config(['camera.webrtc.username' => null, 'camera.webrtc.password' => null]);
        Http::fake(['*' => Http::response('v=0 answer', 201, ['Location' => '/whip/'.self::SESSION])]);

        $this->offer($this->device())->assertStatus(201);

        Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
    }

    public function test_talking_is_only_offered_on_devices_with_a_speaker(): void
    {
        foreach (['d4h', 'd4sh', 't6', 'w7h'] as $type) {
            $this->assertTrue(app(Webrtc::class)->canTalk($this->device(type: $type)), $type);
        }
        $this->assertFalse(app(Webrtc::class)->canTalk($this->device(type: 't7')));

        config(['camera.webrtc.enabled' => false]);
        $this->assertFalse(app(Webrtc::class)->canTalk($this->device()));
    }

    public function test_the_talk_button_needs_both_webrtc_and_a_speaker(): void
    {
        $view = fn (array $data) => view('camera_stream', ['live' => '/camera/1/live.ts'] + $data)->render();

        $this->assertStringContainsString('data-localkit-camera-talk>', $view(['whip' => '/camera/1/whip', 'talk' => true]));
        $this->assertStringNotContainsString('data-localkit-camera-talk>', $view(['whip' => '/camera/1/whip', 'talk' => false]));
        $this->assertStringNotContainsString('data-localkit-camera-talk>', $view(['whip' => null, 'talk' => true]));

        // Its stand-in while the player had to fall back.
        $this->assertStringContainsString('data-localkit-camera-retry>', $view(['whip' => '/camera/1/whip', 'talk' => true]));
        $this->assertStringNotContainsString('data-localkit-camera-retry>', $view(['whip' => '/camera/1/whip', 'talk' => false]));
    }

    public function test_a_camera_without_webrtc_makes_the_player_fall_back(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->offer($this->device())->assertStatus(502);
    }

    public function test_a_refused_offer_is_not_passed_off_as_an_answer(): void
    {
        Http::fake(['*' => Http::response('busy', 503)]);

        $this->offer($this->device())->assertStatus(502);
    }

    public function test_only_an_sdp_offer_reaches_the_device(): void
    {
        Http::fake();
        $device = $this->device();

        $this->offer($device, 'hello')->assertStatus(400);
        $this->offer($device, 'v=0'.str_repeat('a', 20000))->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_leaving_ends_the_session_on_the_device(): void
    {
        Http::fake();
        $device = $this->device();
        $this->actingAs(User::factory()->create());

        $this->delete("/camera/{$device->id}/whip/".self::SESSION)->assertNoContent();
        $this->delete("/camera/{$device->id}/whip/not-a-session")->assertNotFound();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'http://10.0.0.5:8555/whip/'.self::SESSION);
    }

    public function test_guests_get_nothing(): void
    {
        Http::fake();
        $device = $this->device();

        $this->postJson("/camera/{$device->id}/whip")->assertUnauthorized();
        $this->deleteJson("/camera/{$device->id}/whip/".self::SESSION)->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_it_is_only_offered_when_enabled_and_the_ip_is_known(): void
    {
        $device = $this->device();
        $this->assertSame("/camera/{$device->id}/whip", app(Webrtc::class)->offerUrl($device));
        $this->assertNull(app(Webrtc::class)->offerUrl($this->device(null)));

        config(['camera.webrtc.enabled' => false]);
        $this->assertNull(app(Webrtc::class)->offerUrl($device));
    }

    public function test_the_player_shows_the_device_url_next_to_the_rtsp_one(): void
    {
        $device = $this->device('10.0.0.5');
        $url = app(Webrtc::class)->url($device);
        $this->assertSame('http://10.0.0.5:8555/whip', $url);
        $this->assertNull(app(Webrtc::class)->url($this->device(null)));

        $view = view('camera_stream', ['live' => '/camera/1/live.ts', 'webrtc' => $url])->render();
        $this->assertStringContainsString("WebRTC <code>{$url}</code>", $view);

        config(['camera.webrtc.enabled' => false]);
        $this->assertNull(app(Webrtc::class)->url($device));
    }
}
