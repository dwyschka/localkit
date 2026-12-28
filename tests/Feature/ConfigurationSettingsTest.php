<?php

namespace Tests\Feature;

use App\Filament\Pages\ConfigurationPage;
use App\Localkit\Settings;
use App\Models\Setting;
use App\Models\User;
use App\Petkit\ProvisionServer;
use App\Petkit\Storage\DeviceObjectStorage;
use App\Petkit\Storage\UploadToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Localkit's own settings under System -> Configuration. Config (.env) values
 * stay in effect until a section is saved.
 */
class ConfigurationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/localkit-recordings-' . uniqid();

        config([
            'filesystems.disks.localkit_storage_local.root' => $this->root,
            'filesystems.disks.localkit_storage.secret' => 'env-secret',
            'localkit.storage.disk' => 'localkit_storage',
            'localkit.storage.enabled' => true,
            'localkit.storage.endpoint' => null,
            'localkit.retention.media_days' => 7,
            'petkit.provision_server' => null,
            'petkit.local_ip' => '10.0.0.1',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    private function page()
    {
        $this->actingAs(User::factory()->create());

        return Livewire::test(ConfigurationPage::class);
    }

    public function test_only_the_saved_section_is_stored(): void
    {
        $this->page()
            ->assertSet('data.retention.media_days', 7)
            ->set('data.retention.media_days', 14)
            // Invalid, but in another section.
            ->set('data.firmware.repository', 'nonsense')
            ->call('saveSection', 'retention')
            ->assertHasNoErrors();

        $this->assertSame(14, config('localkit.retention.media_days'));
        $this->assertEqualsCanonicalizing(
            ['retention.activity_days', 'retention.media_days'],
            Setting::pluck('key')->all(),
        );
    }

    public function test_a_section_is_validated(): void
    {
        $this->page()
            ->set('data.retention.media_days', 0)
            ->call('saveSection', 'retention')
            ->assertHasErrors(['data.retention.media_days']);

        $this->assertSame(0, Setting::count());
    }

    public function test_every_section_can_be_saved_with_its_defaults(): void
    {
        $page = $this->page();

        foreach (['server', 'bluetooth', 'telnet', 'firmware', 'live', 'thumbnails', 'recordings', 'retention'] as $section) {
            $page->call('saveSection', $section)->assertHasNoErrors();
        }

        $this->assertSame('10.0.0.1', config('petkit.local_ip'));
    }

    public function test_secrets_are_encrypted_hidden_and_kept_when_left_empty(): void
    {
        $this->page()
            ->set('data.telnet.password', 'secret')
            ->call('saveSection', 'telnet')
            ->assertSet('data.telnet.password', null)
            ->call('saveSection', 'telnet');

        $this->assertNotSame('secret', Setting::where('key', 'telnet.password')->value('value'));
        $this->assertSame('secret', config('petkit.telnet_password'));
        $this->assertNull(Settings::forForm()['telnet']['password']);
        $this->assertNull(Settings::forForm()['filesystem']['secret']);
    }

    public function test_the_upload_address_follows_the_server_address(): void
    {
        $this->assertSame('http://10.0.0.1', DeviceObjectStorage::endpoint());

        Settings::save('server', ['local_ip' => null, 'provision_server' => 'https://localkit.lan:8443/6/']);
        $this->assertSame('https://localkit.lan:8443', DeviceObjectStorage::endpoint());
        $this->assertSame('https://localkit.lan:8443/6/', ProvisionServer::resolve());

        Settings::save('recordings', ['endpoint' => 'http://10.0.0.9/']);
        $this->assertSame('http://10.0.0.9', DeviceObjectStorage::endpoint());
    }

    public function test_uploads_land_in_the_local_folder_once_selected(): void
    {
        $this->page()
            ->set('data.filesystem.disk', 'localkit_storage_local')
            ->call('saveSection', 'filesystem')
            ->assertHasNoErrors();

        $this->assertSame('localkit_storage_local', config('localkit.storage.disk'));
        // The probe leaves nothing behind, and S3 values are left alone.
        $this->assertSame([], File::allFiles($this->root, true));
        $this->assertSame(['filesystem.disk'], Setting::pluck('key')->all());

        $token = UploadToken::issue('D4sh/1');
        $this->call('PUT', "/oci/p/{$token}/n/localkit/b/localkit/o/D4sh/1/clip.ts", content: 'video')->assertOk();

        $this->assertSame('video', File::get($this->root . '/D4sh/1/clip.ts'));
        $this->assertSame(
            'video',
            $this->get('/oci/n/localkit/b/localkit/o/D4sh/1/clip.ts')->assertOk()->streamedContent(),
        );
    }

    public function test_a_broken_storage_is_not_saved(): void
    {
        $this->page()
            ->set('data.filesystem.disk', 'localkit_storage')
            ->set('data.filesystem.endpoint', 'http://127.0.0.1:1')
            ->set('data.filesystem.region', 'garage')
            ->set('data.filesystem.bucket', 'localkit')
            ->set('data.filesystem.key', 'key')
            ->call('saveSection', 'filesystem')
            ->assertHasNoErrors()
            ->assertNotified('Storage does not work, nothing was saved');

        $this->assertSame(0, Setting::count());
    }

    public function test_an_empty_secret_keeps_the_current_one_for_the_test(): void
    {
        $config = Settings::diskConfig(['disk' => 'localkit_storage', 'bucket' => 'other', 'secret' => null]);

        $this->assertSame('other', $config['bucket']);
        $this->assertSame('env-secret', $config['secret']);
    }

    public function test_switched_off_routes_answer_404(): void
    {
        Settings::save('recordings', ['enabled' => false]);
        Settings::save('firmware', ['proxy' => false]);

        $this->call('PUT', '/oci/p/token/n/localkit/b/localkit/o/a.ts', content: 'x')->assertNotFound();
        $this->get('/oci/n/localkit/b/localkit/o/a.ts')->assertNotFound();
        $this->get('/repository/firmware.bin')->assertNotFound();
    }
}
