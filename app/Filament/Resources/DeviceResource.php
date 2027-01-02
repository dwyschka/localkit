<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\IconColumn;
use App\Management\Thumbnail;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use App\Filament\Pages\ActivitiesPage;
use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Filament\Resources\DeviceResource\Pages;
use App\Filament\Resources\DeviceResource\RelationManagers;
use App\Jobs\ServiceStart;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Petkit\DeviceActions;
use App\Petkit\Devices\FreshElement3\Device as PetkitFreshElement3;
use App\Petkit\Devices\FreshElementSolo\Device as PetkitFreshElementSolo;
use App\Petkit\Devices\PuraMax\Device as PetkitPuraMax;
use App\Petkit\Devices\PurobotCrystal\Device as PetkitPurobotCrystal;
use App\Petkit\Devices\PurobotMax\Device as PetkitPurobotMax;
use App\Petkit\Devices\PurobotUltra\Device as PetkitPurobotUltra;
use App\Petkit\Devices\YumshareSolo\Device as PetkitYumshareSolo;
use App\Petkit\Devices\YumshareDual\Device as PetkitYumshareDual;
use App\Petkit\Devices\EversweetUltra\Device as PetkitEversweetUltra;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Exceptions\Halt;
use Filament\Tables;
use Filament\Tables\Columns\Layout\Grid;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;


class DeviceResource extends Resource
{
    protected static ?string $model = Device::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Fieldset::make('Device')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->columnSpan('full'),
                        TextInput::make('firmware')->columnSpan('half')->readOnly(),
                        TextInput::make('serial_number')->columnSpan('half')->readOnly(),
                        TextInput::make('mac')->columnSpan('half')->readOnly(),
                        Select::make('device_type')
                            // The device's own type is always in the list, even
                            // when Localkit has no implementation for it - a
                            // value with no matching option renders as empty,
                            // and "no device type" is exactly the wrong thing to
                            // show for the one device whose type is the point.
                            ->options(fn (?Device $record): array => [
                                't4' => PetkitPuraMax::deviceName(),
                                'd3' => PetkitFreshElement3::deviceName(),
                                'd4' => PetkitFreshElementSolo::deviceName(),
                                'd4h' => PetkitYumshareSolo::deviceName(),
                                'd4sh' => PetkitYumshareDual::deviceName(),
                                't7' => PetkitPurobotCrystal::deviceName(),
                                't6' => PetkitPurobotUltra::deviceName(),
                                't5' => PetkitPurobotMax::deviceName(),
                                'w7h' => PetkitEversweetUltra::deviceName(),
                                ...($record && filled($record->device_type) && ! $record->isSupported()
                                    ? [$record->device_type => $record->definition()->deviceName()]
                                    : []),
                            ])
                            ->columnSpan('half')->disabled(),

                        TextInput::make('secret')->columnSpan('half'),
                        TextInput::make('petkit_id')->columnSpan('half')->readOnly(),
                        TextInput::make('mqtt_subdomain')->columnSpan('half'),
                        Toggle::make('debug_mode')
                            ->columnSpan('half')
                            ->helperText('Logs all incoming HTTP requests from this device to storage/logs/device_{serial}-{date}.log'),
                    ]),

                Fieldset::make('OTA')
                    ->columnSpanFull()
                    ->columns(2)
                    // There is no firmware for a type we don't know (the OTA
                    // repository is indexed by device_type), and an update is
                    // the one thing you really do not want to hand a device
                    // Localkit cannot talk to afterwards.
                    ->visible(fn (?Device $record): bool => $record?->isSupported() ?? true)
                    ->schema([
                        Toggle::make('ota_state')
                            ->helperText('If enabled, the MQTT Connection to Aliyun needs to be disabled')
                            ->columnSpan('half'),
                        Toggle::make('ota_available')
                            ->helperText('Set by the device firmware — indicates whether an OTA update is available')
                            ->columnSpan('half')
                            ->disabled(),
                    ]),

                Fieldset::make('Device Configuration')
                    ->columnSpanFull()
                    ->columns(1)
                    ->schema([
                        ...($schema->getModelInstance()?->ui()->formFields() ?? []),
                    ])

            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('10s')
            ->paginated(false)
            ->contentGrid([
                'md' => 2,
                'xl' => 3,
            ])
            ->columns([
                Stack::make([
                    Split::make([
                        TextColumn::make('device_type')
                            ->weight(FontWeight::Bold)
                            ->size(TextSize::Large)
                            // Each definition names itself, so an unimplemented
                            // type reads as "Unknown Device (<type>)" here
                            // instead of throwing out of a match with no arm
                            // for it.
                            ->formatStateUsing(fn (Device $record): string => $record->definition()->deviceName()),
                        TextColumn::make('working_state')
                            ->badge()
                            ->grow(false)
                            /*
                             * A device still being set up over BLE has no state
                             * worth reporting - it has not done anything yet, and
                             * "IDLE" next to a device that is mid-provisioning
                             * reads as "nothing is happening" when something is.
                             */
                            ->formatStateUsing(fn (?string $state, Device $record): ?string => $record->provisioning
                                ? 'PROVISIONING'
                                : $state)
                            ->color(fn (?string $state, Device $record): ?string => $record->provisioning
                                ? 'warning'
                                : null),
                        IconColumn::make('ota_available')
                            ->label('OTA')
                            ->icon(fn(bool $state): ?string => $state ? 'heroicon-m-arrow-down-tray' : null)
                            ->color('warning')
                            ->grow(false),
                    ]),

                    TextColumn::make('name')
                        ->color('gray')
                        ->icon('heroicon-m-tag'),

                    Split::make([
                        /*
                         * A device whose type Localkit has no implementation
                         * for is registered and talks to the server, but
                         * nothing on this card can act on it - say so here
                         * rather than letting it look like any other device
                         * that just happens to have no actions right now.
                         */
                        TextColumn::make('support_state')
                            ->label('Support')
                            ->badge()
                            ->grow(false)
                            ->icon('heroicon-m-question-mark-circle')
                            ->color('warning')
                            ->formatStateUsing(fn (Device $record): ?string => $record->isSupported()
                                ? null
                                : 'unknown device'),
                        TextColumn::make('mqtt_connected')
                            ->badge()
                            ->grow(false)
                            ->icon(fn(string $state): string => $state === '0' ? 'heroicon-m-signal-slash' : 'heroicon-m-signal')
                            ->formatStateUsing(function (string $state) {
                                return $state === '0' ? 'Disconnected' : 'Connected';
                            })
                            ->color(fn(string $state): string => match ($state) {
                                '0' => 'danger',
                                '1' => 'success'
                            }),
                        TextColumn::make('bleLinked.name')
                            ->badge()
                            ->grow(false)
                            ->icon('heroicon-m-link')
                            ->color('info'),
                    ]),

                    TextColumn::make('error')
                        ->badge()
                        ->icon('heroicon-m-exclamation-triangle')
                        ->formatStateUsing(function (string $state) {
                            return __('petkit.error.' . $state);
                        })
                        ->color(fn(string $state): string => 'danger'),

                    ViewColumn::make('camera_stream_tile')
                        ->view('tables.columns.camera-stream-tile')
                        ->viewData(fn (Device $record) => [
                            'thumbnail' => ($record->isNextGen() ?? false) ? app(Thumbnail::class)->url($record) : null,
                            'offline' => app(Thumbnail::class)->offline($record),
                        ]),
                ])->space(3),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make()
                    ->button()
                    ->color('gray')
                    ->size('sm'),
                Action::make('view_activities')
                    ->label('Activities')
                    ->icon('heroicon-m-bolt')
                    ->color('info')
                    ->button()
                    ->size('sm')
                    ->url(fn($record) => ActivitiesPage::getUrl(['devices' => [$record->id]])),

                ...array_map(
                    function (Action $action) {
                        $name = $action->getName();

                        // De-emphasise maintenance/reset actions so the card isn't a wall of primary buttons.
                        $isMaintenance = preg_match('/^(Reset|Drain|Reboot|Deep Clean|Stop|updateLog)/i', $name) === 1;

                        return $action
                            ->button()
                            ->size('sm')
                            ->icon(self::actionIcon($name))
                            ->color($isMaintenance ? 'gray' : 'primary');
                    },
                    DeviceActions::actions()
                ),
            ])
            ->recordActionsAlignment('start');
    }

    /**
     * Pick a sensible heroicon for a device control action based on its name.
     */
    protected static function actionIcon(string $name): string
    {
        return match (true) {
            str_contains($name, 'OTA'), $name === 'Update' => 'heroicon-m-arrow-down-tray',
            $name === 'updateLog' => 'heroicon-m-command-line',
            str_starts_with($name, 'Start Cleaning') => 'heroicon-m-sparkles',
            $name === 'Feedings Today' => 'heroicon-m-calendar-days',
            str_contains($name, 'Feeding') => 'heroicon-m-cake',
            str_contains($name, 'Deodorize'), str_contains($name, 'Odour') => 'heroicon-m-beaker',
            str_contains($name, 'Lightning') => 'heroicon-m-bolt',
            str_contains($name, 'Level') => 'heroicon-m-scale',
            str_contains($name, 'Litter') => 'heroicon-m-trash',
            str_contains($name, 'Maintenance') => 'heroicon-m-wrench-screwdriver',
            str_contains($name, 'Drain'), str_contains($name, 'Refill') => 'heroicon-m-beaker',
            str_contains($name, 'Reboot') => 'heroicon-m-power',
            str_starts_with($name, 'Reset') => 'heroicon-m-arrow-path',
            default => 'heroicon-m-play',
        };
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDevices::route('/'),
            'edit' => EditDevice::route('/{record}/edit'),
            'activity' => Pages\PetkitActivityDetail::route('/{record}/activities/{historyId}'),
        ];
    }
}
