<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Petkit\Storage\DeviceObjectStorage;
use App\Petkit\Storage\UploadToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UploadTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['localkit.storage.enabled' => true, 'localkit.storage.disk' => 'uploads']);
        Storage::fake('uploads');
    }

    private function upload(string $token, string $object): TestResponse
    {
        return $this->call('PUT', "/oci/p/{$token}/n/localkit/b/localkit/o/{$object}", content: 'video');
    }

    public function test_a_device_can_upload_to_the_url_it_was_handed(): void
    {
        $device = (new Device)->forceFill(['petkit_id' => '100', 'serial_number' => 'SN1', 'device_type' => 'd4h']);

        $capability = app(DeviceObjectStorage::class)->capabilityResponse('d4h', $device)['capability'][0];
        // How the firmware builds it: "%s%s/%s", parUrl, pathPrefix, fileId
        $path = parse_url($capability['primaryParUrl'] . $capability['pathPrefix'] . '/clip.ts', PHP_URL_PATH);

        $this->call('PUT', $path, content: 'video')->assertOk();

        Storage::disk('uploads')->assertExists('d4h/100/clip.ts');
        $this->assertMatchesRegularExpression('#^/oci/p/[0-9a-f]{48}/#', $path);
    }

    public function test_a_made_up_or_altered_token_is_rejected(): void
    {
        $token = UploadToken::issue('d4h/100');

        $this->upload('token', 'd4h/100/clip.ts')->assertForbidden();
        $this->upload(str_repeat('f', 48), 'd4h/100/clip.ts')->assertForbidden();
        $this->upload('ffffffff' . substr($token, 8), 'd4h/100/clip.ts')->assertForbidden();

        $this->assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_a_token_only_opens_its_own_folder(): void
    {
        $token = UploadToken::issue('d4h/100');

        foreach (['d4h/1001/clip.ts', 'd4sh/100/clip.ts', 'AESKEY/SN1.txt', 'clip.ts', 'd4h/100'] as $object) {
            $this->upload($token, $object)->assertForbidden();
        }

        $this->assertFalse(UploadToken::allows($token, 'd4h/100/../200/clip.ts'));
        $this->assertFalse(UploadToken::allows($token, 'd4h/100/..\\..\\200\\clip.ts'));
    }

    public function test_a_token_expires(): void
    {
        config(['localkit.storage.cycle_ttl' => 3600, 'localkit.storage.par_ttl' => 60]);
        $token = UploadToken::issue('d4h/100');

        $this->travel(59)->minutes();
        $this->upload($token, 'd4h/100/clip.ts')->assertOk();

        $this->travel(2)->minutes();
        $this->upload($token, 'd4h/100/clip.ts')->assertForbidden();
    }
}
