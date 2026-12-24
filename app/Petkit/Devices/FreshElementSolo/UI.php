<?php

namespace App\Petkit\Devices\FreshElementSolo;

use Filament\Schemas\Components\Section;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\ViewField;
use App\Filament\StateCasts\IdentityStateCast;
use App\Helpers\Time;
use App\Jobs\ServiceEnd;
use App\Jobs\ServiceStart;
use App\Models\Device;
use App\MQTT\GenericReply;
use App\MQTT\OtaMessage;
use App\MQTT\UserGet;
use App\Petkit\DeviceActions;
use App\Petkit\DeviceDefinition;
use App\Petkit\DeviceStates;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Facades\MQTT;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Forms\Components\MinutesTimePicker;

class UI
{

    public function formFields(): array
    {
        return [
            Section::make('Consumables')->columns(2)->schema([
                TextInput::make('configuration.consumables.desiccantDurability')->numeric(),
                TextInput::make('configuration.consumables.desiccantNextChange')->label('Next Reset in Days (Desiccant)')->formatStateUsing(function ($state) {
                    if ($state <= 0) {
                        return 'Not set';
                    }
                    $date = Carbon::parse($state);
                    $now = Carbon::now();

                    return round($now->diffInDays($date));

                })->readOnly()->disabled(true),
            ]),
            Section::make('Feeding')->columns(2)->schema([
                TextInput::make('configuration.settings.amount')
                    ->label('Feeding Amount')
                    ->helperText('Default amount for manual feeding')
                    ->numeric(),
                TextInput::make('configuration.settings.factor')
                    ->label('Factor')
                    ->helperText('Grams per portion. The feeder only dispenses whole portions (amount / factor, rounded down) and reports each one as this many grams, so set it to your measured portion weight. 0 turns the conversion off: amounts are then counted in portions.')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(100),
            ]),
            Section::make('Settings')->columns(1)->schema([
                Toggle::make('configuration.settings.foodWarn')
                    ->helperText('Activate the sound alarm when the food container runs empty. To end the alarm press the dispense button')
                    ->label('Refill Alarm'),

                Section::make('Alarm Period')->schema([
                    MinutesTimePicker::make('configuration.settings.foodWarnRange.from'),

                    MinutesTimePicker::make('configuration.settings.foodWarnRange.till')
                ])
                    ->dehydrateStateUsing(function ($state) {
                        return $state;
                    })
                    ->columns(2)
                    ->columnSpanFull(),

                Toggle::make('configuration.settings.manualLock')
                    ->helperText('Activate Child Lock to disable the control panel')
                    ->label('Child Lock'),

                Toggle::make('configuration.settings.lightMode')
                    ->helperText('Indicator light work within the following period')
                    ->label('Indicator Light'),

                Hidden::make('configuration.settings.lightMultiRange.name')->default('lightMultiRange'),
                Repeater::make('configuration.settings.lightMultiRange.ranges')
                    ->columns(2)
                    ->label('Screen Period')
                    ->schema(
                        [
                            MinutesTimePicker::make('from')
                                ->label('From')
                                ->required(),

                            MinutesTimePicker::make('till')
                                ->label('Till')
                                ->required(),
                        ]
                    ),

                Toggle::make('configuration.settings.feedSound')
                    ->helperText('Turn on the prompt tone, it will ring when the food is dispensing')
                    ->label('Food dispense prompt tone'),
            ]),
            Section::make('Network')->schema([
                TextInput::make('configuration.states.ipAddress')
                    ->label('IP Address')
                    // The firmware never reports its address in a state
                    // payload, so the broker's source address is the only
                    // automatic source (see MQTT\Localkit).
                    ->helperText('Learned from the broker when the device connects. Set it by hand if it stays empty or wrong - the next connect with a known address wins.')
                    ->ip()
                    ->placeholder('192.168.1.42'),
            ]),
            Section::make('Feeding Plan')
                ->schema([
                    Repeater::make('configuration.schedule')
                        ->schema([
                            CheckboxList::make('re')
                                ->label('Days of Week')
                                ->options([
                                    '1' => 'Sunday',
                                    '2' => 'Monday',
                                    '3' => 'Tuesday',
                                    '4' => 'Wednesday',
                                    '5' => 'Thursday',
                                    '6' => 'Friday',
                                    '7' => 'Saturday',
                                ])
                                ->columns(4)
                                ->required()
                                ->stateCast(new IdentityStateCast())
                                ->formatStateUsing(fn(string|array|null $state) => is_array($state) ? $state : (($state === null || $state === '') ? [] : explode(',', $state)))
                                // Kept as an array here, not joined into a comma string - Filament
                                // validates the *dehydrated* value against the options list, and a
                                // joined string ("1,2,3,4,5,6,7") never matches a single option key,
                                // so any 2+ day selection failed "is invalid". The comma string this
                                // needs for storage is built afterwards, in
                                // EditDevice::mutateFormDataBeforeSave(), after validation has passed.
                                ->dehydrateStateUsing(fn($state) => array_values(Arr::sort(array_filter((array) $state)))),

                            Repeater::make('it')
                                ->label('Schedule Items')
                                ->schema([
                                    TimePicker::make('time_display')
                                        ->label('Time')
                                        ->seconds(false)
                                        ->required()
                                        ->dehydrated(false)
                                        ->afterStateUpdated(function (Set $set, $state) {
                                            if ($state) {
                                                // Convert time to seconds from midnight;
                                                $seconds = Time::toSeconds($state);
                                                $set('t', $seconds);
                                                // Reverted 2026-08-24: the 'n%d' (no underscore)
                                                // shortening below was meant to leave a
                                                // null-terminator byte after a 2026-08-23 capture
                                                // showed the device's own debug log printing
                                                // garbage past an unterminated 7-byte id. A live
                                                // side-by-side test against the real app confirmed
                                                // that hypothesis wrong: the real app sends the
                                                // full 7-byte unterminated 'n_%d' form and the
                                                // device fires fine on it, while localkit's
                                                // shortened 'n%d' form silently failed to fire at
                                                // the scheduled time. Back to 'n_%d'.
                                                $set('id', sprintf('n_%d', $seconds));
                                            }
                                        })
                                        ->afterStateHydrated(function (Set $set, Get $get) {
                                            $seconds = $get('t');
                                            if ($seconds) {
                                                // Convert seconds back to time format
                                                $time = Time::toTimeFromSeconds($seconds);
                                                $set('time_display', $time);
                                            }
                                        }),
                                    Hidden::make('id')
                                        ->label('id')
                                        ->required(),

                                    TextInput::make('a')
                                        ->label('Amount')
                                        ->numeric()
                                        ->required()
                                        ->integer()
                                        ->dehydrateStateUsing(fn($state) => (int)$state)
                                        ->suffix('amount'),

                                    Hidden::make('t')
                                        ->label('Time (seconds)')
                                        ->required(),
                                ])
                                ->columns(2)
                                ->addActionLabel('Add Schedule Item')
                                ->minItems(1)
                                ->collapsible()
                                ->live(true)
                                ->dehydrateStateUsing(function (array $state) {
                                    if (!is_array($state)) return $state;

                                    // Sort by time_display treating it as time, descending - the device requires it.
                                    uasort($state, function ($a, $b) {
                                        $timeA = $a['time_display'] ?? '00:00';
                                        $timeB = $b['time_display'] ?? '00:00';

                                        // Convert to comparable format (HHMM as integer)
                                        $intA = (int)str_replace(':', '', $timeA);
                                        $intB = (int)str_replace(':', '', $timeB);

                                        return $intB <=> $intA;
                                    });

                                    $data = collect($state)->map(fn($s) => [
                                        'a' => $s['a'],
                                        'id' => $s['id'],
                                        't' => $s['t'],
                                    ])->toArray();

                                    return $data;
                                })
                                ->itemLabel(function (array $state): ?string {
                                    $time = '';
                                    if (!empty($state['t'])) {
                                        $seconds = $state['t'];
                                        $hours = floor($seconds / 3600);
                                        $minutes = floor(($seconds % 3600) / 60);
                                        $time = sprintf('%02d:%02d', $hours, $minutes);
                                    }
                                    $amount = $state['a'] ?? '';
                                    return $time ? "{$time} ({$amount}g)" : 'New Item';
                                }),
                        ])
                        ->columns(1)
                        ->addActionLabel('Add Day Schedule')
                        ->minItems(0)
                        ->collapsible()
                        ->itemLabel(function (array $state): ?string {
                            $days = [];
                            if (!empty($state['re'])) {
                                $dayNumbers = is_string($state['re']) ? explode(',', $state['re']) : $state['re'];
                                $dayNames = [
                                    '1' => 'Sun', '2' => 'Mon', '3' => 'Tue', '4' => 'Wed',
                                    '5' => 'Thu', '6' => 'Fri', '7' => 'Sat'
                                ];
                                foreach ($dayNumbers as $day) {
                                    if (isset($dayNames[$day])) {
                                        $days[] = $dayNames[$day];
                                    }
                                }
                            }
                            return !empty($days) ? implode(', ', $days) : 'New Schedule';
                        }),
                ])->collapsible(),

        ];
    }

}
