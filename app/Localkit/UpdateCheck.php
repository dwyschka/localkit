<?php

namespace App\Localkit;

use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use App\Petkit\TelnetClient;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Looks for newer versions of Localkit itself and of what its installers put
 * on the cameras, and announces them behind the bell in the panel.
 *
 * Not to be confused with App\Localkit\OTA, which is about PetKit's firmware.
 */
class UpdateCheck
{
    private const RELEASES = 'https://api.github.com/repos/dwyschka/localkit/releases/latest';

    private const RELEASE_PAGE = 'https://github.com/dwyschka/localkit/releases/tag/%s';

    private const INSTALLER_PAGE = 'https://localkit.io/supported-devices.html';

    /** Device types the installers are published under a different name for. */
    private const INSTALLER_TYPES = ['d4sh' => 'd4sh2'];

    /**
     * Written by the installers to /system or /opt, depending on the model.
     * The quotes keep the echoed command, which the terminal may wrap
     * anywhere, from looking like the closing "done".
     */
    private const READ_VERSION = 'cat /*/localkit/version 2>/dev/null; echo do""ne';

    /**
     * The first installer of each type that leaves a version file. A camera
     * without one has something older.
     */
    private const FIRST_WITH_VERSION_FILE = [
        'd4h' => '2.1.0',
        'd4sh2' => '2.1.0',
        'w7h' => '2.1.0',
        't5' => '1.1.0',
        't6' => '1.1.0',
        't7' => '2.0.0',
    ];

    /** Installed version of a camera that answers but has no version file. */
    private const NO_VERSION_FILE = '';

    /** Settings remembering the last version announced, so it is only once. */
    private const ANNOUNCED = 'announced_update.';

    /** @var list<string> cameras whose installed version could not be read */
    private array $unknown = [];

    /** @var list<string> hosts that did not answer */
    private array $unreachable = [];

    /**
     * Everything a newer version exists for.
     *
     * An installed version of null is an older one that left no number behind.
     *
     * @return list<array{key: string, name: string, installed: ?string, latest: string, url: string}>
     */
    public function updates(): array
    {
        $this->unknown = [];
        $this->unreachable = [];

        return array_values(array_filter([$this->localkit(), ...$this->cameras()]));
    }

    /** @return list<string> names of the cameras the last updates() could not tell the version of */
    public function unknown(): array
    {
        return $this->unknown;
    }

    /** @return list<string> hosts the last updates() got no answer from */
    public function unreachable(): array
    {
        return $this->unreachable;
    }

    /** Announces every update that has not been announced before. */
    public function announce(array $updates): void
    {
        $users = User::all();

        if ($users->isEmpty()) {
            return;
        }

        $announced = Setting::read(self::ANNOUNCED);

        foreach ($updates as $update) {
            if (($announced[$update['key']] ?? null) === $update['latest']) {
                continue;
            }

            $notification = Notification::make()
                ->info()
                ->icon('heroicon-o-arrow-up-circle')
                ->title("Update available for {$update['name']}")
                ->body("Version {$update['latest']} is out, " . ($update['installed'] ?? 'an older version') . ' is installed.')
                ->actions([
                    Action::make('open')
                        ->label('Show')
                        ->url($update['url'], shouldOpenInNewTab: true)
                        ->markAsRead(),
                ])
                ->toDatabase();

            // Now, not sendToDatabase(): that queues, and there is no worker.
            $users->each(fn (User $user) => $user->notifyNow($notification));

            Setting::write(self::ANNOUNCED, [$update['key'] => $update['latest']]);
        }
    }

    private function localkit(): ?array
    {
        $composer = json_decode((string) @file_get_contents(base_path('composer.json')), true);

        return $this->compare(
            'localkit',
            'Localkit',
            $composer['version'] ?? null,
            $this->fetch(self::RELEASES)['tag_name'] ?? null,
            self::RELEASE_PAGE,
        );
    }

    /** @return list<array|null> */
    private function cameras(): array
    {
        $scripts = $this->fetch(rtrim((string) config('localkit.ota_repository'), '/') . '/scripts.json');
        $latest = collect($scripts)->where('name', 'install')->pluck('version', 'device_type');

        return Device::all()
            ->filter(fn (Device $device) => $device->isNextGen())
            ->map(function (Device $device) use ($latest) {
                $type = self::INSTALLER_TYPES[$device->device_type] ?? $device->device_type;

                // Nothing to compare with, so do not bother the camera.
                if (! $latest->has($type)) {
                    return null;
                }

                $installed = $this->installedOn($device);
                $first = self::FIRST_WITH_VERSION_FILE[$type] ?? null;
                $key = "device.{$device->id}";
                $name = (string) $device->name;

                // Older than $first, so only an update if the latest is not.
                if ($installed === self::NO_VERSION_FILE && $first !== null && version_compare($latest[$type], $first, '>=')) {
                    $update = $this->compare($key, $name, '0', $latest[$type], self::INSTALLER_PAGE);

                    return $update === null ? null : ['installed' => null] + $update;
                }

                if (blank($installed)) {
                    $this->unknown[] = $name;
                }

                return $this->compare($key, $name, $installed, $latest[$type], self::INSTALLER_PAGE);
            })
            ->values()
            ->all();
    }

    /** Null when it cannot be asked, NO_VERSION_FILE when it has none. */
    private function installedOn(Device $device): ?string
    {
        $ip = $device->configuration()->ipAddress ?? null;
        $username = config('petkit.telnet_username');
        $password = config('petkit.telnet_password');

        if (blank($ip) || blank($username) || blank($password)) {
            return null;
        }

        $telnet = app()->makeWith(TelnetClient::class, ['host' => $ip]);

        try {
            $telnet->login($username, $password);
            $output = $telnet->exec(self::READ_VERSION);
        } catch (Throwable $e) {
            Log::debug('[Telnet] Reading the installed version failed', [
                'device' => $device->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            $telnet->close();
        }

        // Between the echoed command and the prompt.
        if (preg_match('/^\s*(\d+(?:\.\d+)+)\s*$/m', $output, $matches)) {
            return $matches[1];
        }

        // Without the closing line the answer is incomplete and proves nothing.
        return preg_match('/^\s*done\s*$/m', $output) ? self::NO_VERSION_FILE : null;
    }

    private function compare(string $key, string $name, mixed $installed, mixed $latest, string $url): ?array
    {
        foreach ([$installed, $latest] as $version) {
            if (! is_string($version) || ! preg_match('/^\d+(\.\d+)*$/', $version)) {
                return null;
            }
        }

        if (version_compare($latest, $installed, '<=')) {
            return null;
        }

        return [
            'key' => $key,
            'name' => $name,
            'installed' => $installed,
            'latest' => $latest,
            'url' => sprintf($url, $latest),
        ];
    }

    /** Empty when unreachable: many of these run without internet access. */
    private function fetch(string $url): array
    {
        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->get($url);

            if ($response->successful()) {
                return (array) $response->json();
            }

            $error = "HTTP {$response->status()}";
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $this->unreachable[] = parse_url($url, PHP_URL_HOST) ?: $url;

        Log::info('[OTA] Looking for updates failed', ['url' => $url, 'error' => $error]);

        return [];
    }
}
