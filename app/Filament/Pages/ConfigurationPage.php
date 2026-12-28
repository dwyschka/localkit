<?php

namespace App\Filament\Pages;

use App\Homeassistant\Publisher;
use App\Homeassistant\Settings as HomeassistantSettings;
use App\Localkit\Settings;
use App\Localkit\UpdateCheck;
use App\Management\S6;
use App\Petkit\Storage\DeviceObjectStorage;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

class ConfigurationPage extends Page
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected string $view = 'filament.pages.configuration-page';

    protected static ?string $slug = 'configuration';

    protected static string | \UnitEnum | null $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Configuration';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            ...Settings::forForm(),
            'homeassistant' => [
                ...HomeassistantSettings::current(),
                // Never sent to the browser; left empty keeps the stored one.
                'password' => null,
            ],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('configuration')
                    ->persistTabInQueryString()
                    ->tabs([
                        // One section per integration - add new ones here.
                        Tab::make('Integrations')
                            ->icon('heroicon-o-puzzle-piece')
                            ->schema([
                                Section::make('Home Assistant')
                                    ->icon('heroicon-o-home-modern')
                                    ->description('MQTT broker Home Assistant listens on for discovery, state and activity.')
                                    ->statePath('homeassistant')
                                    ->schema([
                                        Toggle::make('enabled')
                                            ->label('Enable Home Assistant integration')
                                            ->live(),

                                        Grid::make(['default' => 1, 'md' => 3])
                                            ->schema([
                                                TextInput::make('host')
                                                    ->label('Broker host')
                                                    ->placeholder('192.168.1.10')
                                                    ->required(fn(Get $get) => $get('enabled'))
                                                    ->columnSpan(['md' => 2]),

                                                TextInput::make('port')
                                                    ->numeric()
                                                    ->minValue(1)
                                                    ->maxValue(65535)
                                                    ->default(1883)
                                                    ->required(),

                                                TextInput::make('username')
                                                    ->autocomplete('off'),

                                                TextInput::make('password')
                                                    ->password()
                                                    ->revealable()
                                                    ->autocomplete('new-password')
                                                    ->placeholder(fn() => filled(HomeassistantSettings::current()['password']) ? '•••••••• (unchanged)' : null)
                                                    ->helperText('Leave empty to keep the current password.'),

                                                TextInput::make('client_id')
                                                    ->label('Client ID')
                                                    ->placeholder('localkit')
                                                    ->helperText('Must be unique on the broker.'),

                                                TextInput::make('discovery_prefix')
                                                    ->label('Discovery prefix')
                                                    ->default('homeassistant')
                                                    ->required()
                                                    ->helperText('Home Assistant\'s MQTT discovery prefix, "homeassistant" unless changed there.'),

                                                Toggle::make('tls')
                                                    ->label('Use TLS')
                                                    ->helperText('Brokers usually listen for TLS on port 8883.')
                                                    ->live()
                                                    ->columnStart(1),

                                                Toggle::make('tls_self_signed')
                                                    ->label('Allow self-signed certificate')
                                                    ->visible(fn(Get $get) => $get('tls'))
                                                    ->dehydratedWhenHidden(),
                                            ]),

                                        Actions::make([
                                            Action::make('save')
                                                ->label('Save')
                                                ->action(fn() => $this->save()),

                                            Action::make('test')
                                                ->label('Test connection')
                                                ->color('gray')
                                                ->icon('heroicon-o-signal')
                                                ->action(fn() => $this->testConnection()),
                                        ]),
                                    ]),
                            ]),

                        Tab::make('Devices')
                            ->icon('heroicon-o-cpu-chip')
                            ->schema($this->deviceSections()),

                        Tab::make('Camera')
                            ->icon('heroicon-o-video-camera')
                            ->schema($this->cameraSections()),

                        Tab::make('Storage')
                            ->icon('heroicon-o-circle-stack')
                            ->schema($this->storageSections()),
                    ]),
            ]);
    }

    /** @return array<Section> */
    private function deviceSections(): array
    {
        return [
            $this->section('server', 'Server address', 'heroicon-o-globe-alt', 'Where devices send their API calls.', [
                TextInput::make('provision_server')
                    ->label('Server URL')
                    ->placeholder('http://192.168.1.10/6/')
                    ->rule('url:http,https')
                    ->helperText('Full URL including /6/. Takes precedence over the LAN address.'),

                TextInput::make('local_ip')
                    ->label('LAN address of this host')
                    ->placeholder('192.168.1.10')
                    ->rule(fn() => function (string $attribute, mixed $value, Closure $fail) {
                        $url = str_contains($value, '://') ? $value : "http://{$value}/";

                        if (! filter_var($url, FILTER_VALIDATE_URL)) {
                            $fail('Enter an IP address or host name.');
                        }
                    }),
            ]),

            $this->section('bluetooth', 'Bluetooth setup', 'heroicon-o-wifi', 'WiFi the setup form is prefilled with. 2.4 GHz only.', [
                TextInput::make('ssid')
                    ->label('WiFi name (SSID)')
                    ->maxLength(32),

                $this->secretInput('bluetooth', 'password', 'WiFi password'),
            ]),

            $this->section('telnet', 'Telnet', 'heroicon-o-command-line', 'Login for the devices\' built-in telnet, used for reboots and setup.', [
                TextInput::make('username')
                    ->autocomplete('off'),

                $this->secretInput('telnet', 'password', 'Password'),
            ]),

            $this->section('firmware', 'Firmware', 'heroicon-o-arrow-down-tray', 'Where firmware updates come from.', [
                TextInput::make('repository')
                    ->label('OTA repository')
                    ->rule('url:http,https')
                    ->required()
                    ->columnSpanFull(),

                Toggle::make('proxy')
                    ->label('Download firmware through Localkit')
                    ->helperText('For devices without internet access.')
                    ->columnSpanFull(),
            ]),

            $this->section('updates', 'Updates', 'heroicon-o-arrow-up-circle', 'New versions of Localkit and of its camera installers.', [
                Toggle::make('enabled')
                    ->label('Look for updates twice a day')
                    ->helperText('New versions show up behind the bell. Nothing is installed.')
                    ->columnSpanFull(),
            ], [
                Action::make('updatesCheck')
                    ->label('Check now')
                    ->color('gray')
                    ->icon('heroicon-o-arrow-path')
                    ->action(fn() => $this->checkForUpdates()),
            ]),
        ];
    }

    /** @return array<Section> */
    private function cameraSections(): array
    {
        return [
            $this->section('live', 'Live view', 'heroicon-o-play-circle', 'Stream shown in the panel.', [
                Toggle::make('audio')
                    ->label('Play audio')
                    ->columnSpanFull(),

                $this->numberInput('max_duration', 'Maximum duration', 'seconds', 10, 86400),
            ]),

            $this->section('thumbnails', 'Thumbnails', 'heroicon-o-photo', 'Still frames in the device list.', [
                $this->numberInput('ttl', 'Refresh after', 'seconds', 1, 86400),
                $this->numberInput('timeout', 'Timeout', 'seconds', 1, 60),
            ]),
        ];
    }

    /** @return array<Section> */
    private function storageSections(): array
    {
        $isS3 = fn(Get $get) => $get('disk') === 'localkit_storage';

        return [
            $this->section('recordings', 'Recordings', 'heroicon-o-film', 'Images and videos the cameras upload to Localkit.', [
                Toggle::make('enabled')
                    ->label('Let devices upload recordings')
                    ->columnSpanFull(),

                TextInput::make('endpoint')
                    ->label('Address devices upload to')
                    ->placeholder(fn() => DeviceObjectStorage::endpoint())
                    ->rule('url:http,https')
                    ->helperText('Must be reachable from the camera. Leave empty to use the address from the Devices tab.')
                    ->columnSpanFull(),

                Toggle::make('decrypt')
                    ->label('Decrypt after upload')
                    ->columnSpanFull(),
            ]),

            $this->section('filesystem', 'Filesystem', 'heroicon-o-server-stack', 'Where recordings are kept.', [
                Select::make('disk')
                    ->label('Keep recordings in')
                    ->options($this->diskOptions())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->helperText(fn(Get $get) => $get('disk') === 'localkit_storage_local'
                        ? 'Kept in storage/app/recordings. Mount a volume or network share there, or they are lost when the container is recreated. Existing recordings are not moved.'
                        : 'Existing recordings are not moved when you switch.')
                    ->columnSpanFull(),

                TextInput::make('endpoint')
                    ->placeholder('http://localkit-storage:3900')
                    ->rule('url:http,https')
                    ->helperText('Leave empty for Amazon S3.')
                    ->visible($isS3),

                TextInput::make('region')
                    ->required()
                    ->visible($isS3),

                TextInput::make('bucket')
                    ->required()
                    ->visible($isS3),

                Toggle::make('path_style')
                    ->label('Path-style addresses')
                    ->helperText('Needed by Garage and MinIO.')
                    ->inline(false)
                    ->visible($isS3),

                TextInput::make('key')
                    ->label('Access key')
                    ->autocomplete('off')
                    ->required()
                    ->visible($isS3),

                $this->secretInput('filesystem', 'secret', 'Secret key')
                    ->required(fn() => ! Settings::hasValue('filesystem', 'secret'))
                    ->visible($isS3),
            ], [
                Action::make('filesystemTest')
                    ->label('Test storage')
                    ->color('gray')
                    ->icon('heroicon-o-signal')
                    ->action(function () {
                        if ($this->storageWorks($this->sectionState('filesystem'))) {
                            Notification::make()
                                ->success()
                                ->title('Storage works')
                                ->body('A test file was written, read and deleted.')
                                ->send();
                        }
                    }),
            ]),

            $this->section('retention', 'Retention', 'heroicon-o-clock', 'How long data is kept before the daily cleanup removes it.', [
                $this->numberInput('activity_days', 'Activity log', 'days', 1, 36500),
                $this->numberInput('media_days', 'Recordings', 'days', 1, 36500),
            ]),
        ];
    }

    /** A section of App\Localkit\Settings with its own Save button. */
    private function section(string $name, string $heading, string $icon, string $description, array $fields, array $actions = []): Section
    {
        return Section::make($heading)
            ->icon($icon)
            ->description($description)
            ->statePath($name)
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                ...$fields,

                Actions::make([
                    Action::make("{$name}Save")
                        ->label('Save')
                        ->action(fn() => $this->saveSection($name)),
                    ...$actions,
                ])->columnSpanFull(),
            ]);
    }

    private function secretInput(string $section, string $field, string $label): TextInput
    {
        return TextInput::make($field)
            ->label($label)
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->placeholder(fn() => Settings::hasValue($section, $field) ? '•••••••• (unchanged)' : null);
    }

    private function numberInput(string $field, string $label, string $unit, int $min, int $max): TextInput
    {
        return TextInput::make($field)
            ->label($label)
            ->integer()
            ->minValue($min)
            ->maxValue($max)
            ->required()
            ->suffix($unit);
    }

    /** @return array<string, string> */
    private function diskOptions(): array
    {
        $current = (string) config('localkit.storage.disk');

        return [
            'localkit_storage_local' => 'Local folder',
            'localkit_storage' => 'S3-compatible storage',
            // A disk of the operator's own, set with LOCALKIT_STORAGE_DISK.
        ] + [$current => $current];
    }

    /**
     * Validates and returns one section only: an error in another tab would
     * otherwise block saving without being visible.
     */
    private function sectionState(string $name): array
    {
        return $this->form
            ->getComponent(fn($component) => $component instanceof Section && $component->getStatePath(false) === $name)
            ->getChildSchema()
            ->getState();
    }

    public function saveSection(string $name): void
    {
        $values = $this->sectionState($name);

        // Devices do not keep a failed upload, so never switch to a broken storage.
        if ($name === 'filesystem' && ! $this->storageWorks($values)) {
            return;
        }

        Settings::save($name, $values);

        foreach ($values as $field => $value) {
            if (Settings::isSecret($name, $field)) {
                $this->data[$name][$field] = null;
            }
        }

        Notification::make()
            ->success()
            ->title('Configuration saved')
            ->send();
    }

    private function checkForUpdates(): void
    {
        $check = new UpdateCheck;
        $updates = $check->updates();
        $check->announce($updates);

        $lines = array_map(fn(array $update) => "{$update['name']}: " . ($update['installed'] ?? 'older version') . " → {$update['latest']}", $updates);

        if ($check->unknown() !== []) {
            $lines[] = 'Installed version unknown: ' . implode(', ', $check->unknown());
        }

        if ($check->unreachable() !== []) {
            $lines[] = 'No version information from ' . implode(', ', $check->unreachable());
        }

        Notification::make()
            ->info()
            ->title($updates === [] ? 'No updates found' : 'Updates available')
            ->body(implode('<br>', array_map(e(...), $lines)) ?: null)
            ->send();
    }

    /** Writes, reads and deletes a test file; reports why if that fails. */
    private function storageWorks(array $values): bool
    {
        $file = '.localkit-test-' . uniqid();

        try {
            $disk = Storage::build([
                ...Settings::diskConfig($values),
                'throw' => true,
                'retries' => 0,
                'http' => ['connect_timeout' => 5, 'timeout' => 10],
            ]);

            $disk->put($file, $file);
            $matches = $disk->get($file) === $file;
            $disk->delete($file);

            if ($matches) {
                return true;
            }

            $error = 'The test file came back with different content.';
        } catch (Throwable $e) {
            // The root cause ("Could not resolve host: ..."), without the layers around it.
            while ($e->getPrevious()) {
                $e = $e->getPrevious();
            }

            $error = Str::before($e->getMessage(), ' (see https://curl');
        }

        Notification::make()
            ->danger()
            ->title('Storage does not work, nothing was saved')
            ->body($error)
            ->send();

        return false;
    }

    public function save(): void
    {
        $values = $this->sectionState('homeassistant');

        if (blank($values['password'])) {
            unset($values['password']);
        }

        HomeassistantSettings::save($values);

        // The listener service holds its own broker connection - restart it
        // so it reconnects with the new settings, or stop it if disabled.
        $s6 = app(S6::class);
        $applied = Publisher::enabled()
            ? $s6->restartOrStart('localkit-homeassistant')
            : $s6->stop('localkit-homeassistant');

        Notification::make()
            ->success()
            ->title('Configuration saved')
            ->body($applied ? null : 'The localkit-homeassistant service could not be updated - restart the container to apply the change.')
            ->send();
    }

    public function testConnection(): void
    {
        $values = $this->sectionState('homeassistant');
        $password = filled($values['password']) ? $values['password'] : HomeassistantSettings::current()['password'];

        try {
            $client = new MqttClient($values['host'], (int) $values['port'], 'localkit_connection_test_' . uniqid());
            $client->connect(
                (new ConnectionSettings())
                    ->setUsername($values['username'] ?: null)
                    ->setPassword($password ?: null)
                    ->setUseTls($values['tls'])
                    ->setTlsSelfSignedAllowed($values['tls_self_signed'])
                    ->setTlsVerifyPeer(! $values['tls_self_signed'])
                    ->setTlsVerifyPeerName(! $values['tls_self_signed'])
                    ->setConnectTimeout(3)
                    ->setSocketTimeout(3),
                true,
            );
            $client->disconnect();

            Notification::make()
                ->success()
                ->title('Connected')
                ->body("{$values['host']}:{$values['port']} accepted the connection.")
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->danger()
                ->title('Connection failed')
                ->body($e->getMessage())
                ->send();
        }
    }
}
