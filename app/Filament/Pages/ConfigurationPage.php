<?php

namespace App\Filament\Pages;

use App\Homeassistant\Publisher;
use App\Homeassistant\Settings as HomeassistantSettings;
use App\Management\S6;
use Filament\Actions\Action;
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
        $this->form->fill(['homeassistant' => [
            ...HomeassistantSettings::current(),
            // Never sent to the browser; left empty keeps the stored one.
            'password' => null,
        ]]);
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
                    ]),
            ]);
    }

    public function save(): void
    {
        $values = $this->form->getState()['homeassistant'];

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
        $values = $this->form->getState()['homeassistant'];
        $password = filled($values['password']) ? $values['password'] : HomeassistantSettings::current()['password'];

        try {
            $client = new MqttClient($values['host'], (int) $values['port'], 'localkit_connection_test_' . uniqid());
            $client->connect(
                (new ConnectionSettings())
                    ->setUsername($values['username'] ?: null)
                    ->setPassword($password ?: null)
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
