<?php

namespace App\Petkit;

use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use App\Helpers\OTAHelper;
use App\Helpers\Time;
use App\Jobs\ServiceEnd;
use App\Jobs\ServiceStart;
use App\Localkit\CameraInstaller;
use App\Localkit\OTA;
use App\Localkit\UpdateCheck;
use App\Models\BluetoothDevice;
use App\Models\Device;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeviceActions
{
    public const START_CLEAN = 'start_clean';
    public const DEODORIZE = 'deodorize';
    public const LEVEL = 'level';
    public const START_MAINTENANCE = 'start_maintenance';
    public const STOP_MAINTENANCE = 'stop_maintenance';
    public const CLEAN_LITTER = 'clean_litter';
    public const START_ODOUR = 'start_odour';
    public const SMOOTH = 'smooth';
    public const CALIBRATE = 'calibrate';
    public const POWER_ON = 'power_on';
    public const POWER_OFF = 'power_off';
    public const START_LIGHTNING = 'start_lightning';
    public const STOP_LIGHTNING = 'stop_lightning';
    public const RESET_N50 = 'reset_n50';
    public const RESET_N60 = 'reset_n60';
    public const RESET_CARDBOARD = 'reset_cardboard';
    public const RESET_DESICCANT = 'reset_desiccant';
    public const START_FEEDING = 'start_feeder';
    public const SKIP_FEEDING = 'skip_feeding';

    public const LINK_WITH_K3 = 'link_with_k3';
    public const UNLINK_WITH_K3 = 'unlink_with_k3';

    public const RESET_WORKING_STATE = 'reset_working_state';

    public const RESET_ADD_WATER = 'reset_add_water';
    public const RESET_CUBE = 'reset_cube';
    public const DRAIN_AND_FLUSH = 'drain_and_flush';
    public const REFILL = 'refill';
    public const DRAIN = 'drain';
    public const DEEP_CLEAN = 'deep_clean';

    // PurobotUltra (T6) / PurobotMax (T5) - see their Device.php docblocks
    // for where the start_action codes and the stop/continue pause mechanism
    // were confirmed. PACK_WASTE_BAG/TOGGLE_DOOR are T6-only; the T5 has no
    // bag/NFC or sealing door.
    public const PACK_WASTE_BAG = 'pack_waste_bag';
    public const RECOVER = 'recover';
    public const TOGGLE_DOOR = 'toggle_door';
    public const PAUSE_CLEAN = 'pause_clean';
    public const CONTINUE_CLEAN = 'continue_clean';
    public const TERMINATE_CLEAN = 'terminate_clean';

    /**
     * Every action here sends a command over MQTT, so none of them do
     * anything useful (and would just sit forever waiting for a reply) if
     * the device isn't currently connected - gate all of them on
     * mqtt_connected in one place rather than repeating the check in every
     * action's own visible() closure.
     */
    /** Today's feedings with a switch each, to skip one just for today. */
    public static function feedingsToday(): Action
    {
        return Action::make('Feedings Today')
            ->icon('heroicon-o-calendar-days')
            ->visible(fn(Device $record) => self::visible($record, self::SKIP_FEEDING))
            ->modalHeading('Feedings Today')
            ->modalDescription('Switch a feeding off to skip it just for today. The feeding plan stays as it is.')
            ->modalSubmitActionLabel('Save')
            ->schema(function (Device $record) {
                $feedings = $record->definition()->feedingsToday($record);

                if ($feedings === []) {
                    return [Placeholder::make('none')->hiddenLabel()->content('No feedings are planned for today.')];
                }

                return array_map(fn(array $feeding, string $id) => Toggle::make('feedings.' . $id)
                    ->label(Time::toTimeFromSeconds($feeding['t']))
                    ->helperText('Amount: ' . implode(' + ', $feeding['amounts']) . ($feeding['past'] ? ' (over)' : ''))
                    ->default(!$feeding['skipped'])
                    ->disabled($feeding['past']), $feedings, array_keys($feedings));
            })
            ->action(function (Device $record, array $data) {
                $record->refresh();
                $definition = $record->definition();

                try {
                    $definition->skipFeedingsToday($record, array_keys(array_filter($data['feedings'] ?? [], fn($on) => !$on)));
                } catch (Throwable $e) {
                    Log::error('[Feeder] Skipping a feeding failed', ['device' => $record->id, 'exception' => $e]);
                    Notification::make()->title('The feeder could not be reached. Nothing was changed.')->danger()->send();

                    return;
                }

                $skipped = array_filter($definition->feedingsToday($record), fn(array $feeding) => $feeding['skipped']);

                Notification::make()
                    ->title($skipped === []
                        ? 'All feedings run today'
                        : 'Skipped today: ' . implode(', ', array_map(fn(array $feeding) => Time::toTimeFromSeconds($feeding['t']), $skipped)))
                    ->success()
                    ->send();
            });
    }

    private static function visible(Device $record, string $action): bool
    {
        return (bool) $record->mqtt_connected && $record->definition()->hasAction($action);
    }

    /**
     * Updates what our installer put on a camera - PetKit's own firmware is
     * "Check OTA". Runs over telnet, so like the reboot it does not need MQTT.
     */
    public static function update(): Action
    {
        return Action::make('Update')
            ->visible(fn(Device $record) => CameraInstaller::supports($record))
            ->mountUsing(function (Schema $schema, Device $record) {
                $latest = app(UpdateCheck::class)->latestInstaller($record);

                if ($latest === null) {
                    self::haltUpdate('No update information available', 'The latest version for this device could not be looked up.');
                }

                try {
                    $camera = app(CameraInstaller::class)->inspect($record);
                } catch (Throwable $e) {
                    // Installing takes the same way, so there is nothing to ask.
                    self::updateFailed($record, $e);
                }

                if ($camera['running']) {
                    self::haltUpdate('An update is being installed', 'The camera restarts when it is done.');
                }

                $installed = $camera['installed'];

                if (filled($installed) && version_compare($installed, $latest, '>=')) {
                    Notification::make()
                        ->success()
                        ->title('Up to date')
                        ->body("Version {$installed} is installed.")
                        ->send();
                    throw new Halt();
                }

                $message = filled($installed)
                    ? "Version {$latest} is available, {$installed} is installed. Do you want to install it?"
                    : "The installed version could not be determined. Do you want to install the latest version, {$latest}?";

                if ($camera['failure'] !== null) {
                    $message .= " The last attempt failed: {$camera['failure']}";
                }

                $schema->fill(['message' => $message]);
            })
            ->schema([
                Placeholder::make('message_display')
                    ->hiddenLabel()
                    ->content(fn(Get $get): string => $get('message') ?? ''),
                Hidden::make('message'),
            ])
            ->modalHeading('Update')
            ->modalDescription('This takes a few minutes and restarts the camera. Do not unplug it meanwhile.')
            ->modalSubmitActionLabel('Install')
            ->action(function (Device $record, $livewire) {
                // Looked up again: what the form sends back is not to be trusted.
                $latest = app(UpdateCheck::class)->latestInstaller($record);

                if ($latest === null) {
                    self::haltUpdate('No update information available', 'The latest version for this device could not be looked up.');
                }

                try {
                    $started = app(CameraInstaller::class)->start($record, $latest);
                } catch (Throwable $e) {
                    self::updateFailed($record, $e);
                }

                if (! $started) {
                    self::haltUpdate('An update is being installed', 'The camera restarts when it is done.');
                }

                Log::info('[Telnet] Installer started', ['device' => $record->id, 'version' => $latest]);

                Notification::make()
                    ->success()
                    ->title("Installing version {$latest}")
                    ->body('The camera restarts when it is done.')
                    ->send();

                // Straight on to the installer's output, for the same record.
                $livewire->replaceMountedAction('updateLog', context: last($livewire->mountedActions)['context'] ?? []);
            });
    }

    /**
     * The installer's output, read from the camera every few seconds. The
     * last lines are kept a while, because the reboot at the end clears them.
     */
    public static function updateLog(): Action
    {
        return Action::make('updateLog')
            ->label('Update log')
            ->icon('heroicon-o-command-line')
            ->color('gray')
            ->visible(fn(Device $record) => CameraInstaller::supports($record))
            ->modalHeading('Update log')
            ->modalDescription('Output of the installer on the camera, refreshed every 3 seconds.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(function (Device $record) {
                $key = "camera-update-log.{$record->getKey()}";
                $note = null;

                try {
                    $lines = app(CameraInstaller::class)->log($record);
                } catch (Throwable) {
                    $lines = [];
                    $note = 'The camera does not answer. At the end of an update it restarts, which takes a minute or two.';
                }

                if ($lines !== []) {
                    Cache::put($key, $lines, now()->addHour());
                } else {
                    $lines = Cache::get($key, []);
                    $note ??= $lines === []
                        ? 'No installer output on the camera.'
                        : 'The camera has restarted since, which cleared its log. This is the last output.';
                }

                return view('filament.camera-update-log', ['lines' => $lines, 'note' => $note]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private static function updateFailed(Device $record, Throwable $e): never
    {
        Log::warning('[Telnet] Update failed', ['device' => $record->id, 'error' => $e->getMessage()]);

        self::haltUpdate('The camera cannot be updated', $e->getMessage());
    }

    private static function haltUpdate(string $title, string $body): never
    {
        Notification::make()
            ->warning()
            ->title($title)
            ->body(e($body))
            ->send();

        throw new Halt();
    }

    public static function actions()
    {
        return [
            Action::make('Check OTA')
                ->label('Check OTA')
                // An unknown device type has no firmware repository entry to
                // check against (OTA::getAvailable() filters on device_type),
                // and handing an OTA to a device we cannot talk to is the last
                // thing we want to offer.
                ->visible(fn(Device $record) => (bool) $record->mqtt_connected && $record->isSupported() && !($record->isNextGen() ?? false))
                ->mountUsing(function (Schema $schema, Device $record) {
                    $available = app(OTA::class)->getAvailable($record);

                    // The version already installed is offered as well.
                    if (!$available || $available['version'] == $record->firmware) {
                        Notification::make()
                            ->danger()
                            ->title('No OTA available')
                            ->send();
                        throw new Halt();
                    }

                    $record->update([
                        'ota_available' => 1,
                        'available_version' => $available['version'],
                    ]);

                    $schema->fill(['version' => $available['version']]);
                })
                ->schema([
                    Placeholder::make('version_display')
                        ->label('Update Available')
                        ->content(fn(Get $get): string => $get('version') ?? ''),
                    Hidden::make('version'),
                ])
                ->modalHeading('Update Available')
                ->modalDescription('Do you want to install this update?')
                ->modalSubmitActionLabel('Install')
                ->action(function (Device $record, array $data) {

                    $record->update([
                        'ota_state' => 1,
                    ]);
                }),
            self::update(),
            self::updateLog(),
            Action::make('Start Cleaning')
                ->visible(fn(Device $record) => self::visible($record, self::START_CLEAN))
                ->action(function (Device $record) {
                    $record->definition()->startCleaning($record);
                }),
            Action::make('Deodorize')
                ->visible(fn(Device $record) => self::visible($record, self::DEODORIZE))
                ->action(function (Device $record) {
                    $record->definition()->deodorize($record);
                }),
            Action::make('Level')
                ->visible(fn(Device $record) => self::visible($record, self::LEVEL))
                ->action(function (Device $record) {
                    $record->definition()->level($record);
                }),
            Action::make('Power On')
                ->visible(fn(Device $record) => self::visible($record, self::POWER_ON))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->powerOn($record);
                }),
            Action::make('Power Off')
                ->visible(fn(Device $record) => self::visible($record, self::POWER_OFF))
                ->requiresConfirmation()
                ->modalDescription('Powers the litter box off. Cleaning, deodorizing and the light stop until it is powered on again.')
                ->action(function (Device $record) {
                    $record->definition()->powerOff($record);
                }),
            Action::make('Smooth Litter')
                ->visible(fn(Device $record) => self::visible($record, self::SMOOTH))
                ->action(function (Device $record) {
                    $record->definition()->smooth($record);
                }),
            Action::make('Calibrate Litter')
                ->visible(fn(Device $record) => self::visible($record, self::CALIBRATE))
                ->requiresConfirmation()
                ->modalDescription('Starts the litter-weight calibration routine. Run it only after the tray has been filled and levelled according to the app instructions.')
                ->action(function (Device $record) {
                    $record->definition()->calibrate($record);
                }),
            Action::make('Start Maintenance')
                ->visible(fn(Device $record) => self::visible($record, self::START_MAINTENANCE))
                ->action(function (Device $record) {
                    $record->definition()->startMaintenance($record);
                }),
            Action::make('Stop Maintenance')
                ->visible(fn(Device $record) => self::visible($record, self::STOP_MAINTENANCE))
                ->action(function (Device $record) {
                    $record->definition()->stopMaintenance($record);
                }),
            Action::make('Dump Litter')
                ->visible(fn(Device $record) => self::visible($record, self::CLEAN_LITTER))
                ->action(function (Device $record) {
                    $record->definition()->cleanLitter($record);
                }),
            Action::make('Reset N50')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_N50))
                ->action(function (Device $record) {
                    $record->definition()->resetN50($record);
                }),
            Action::make('Reset N60')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_N60))
                ->action(function (Device $record) {
                    $record->definition()->resetN60($record);
                }),
            Action::make('Reset Cardboard')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_CARDBOARD))
                ->action(function (Device $record) {
                    $record->definition()->resetCardboard($record);
                }),
            Action::make('Reset Desiccant')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_DESICCANT))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->resetDesiccant($record);
                }),
            Action::make('Start Odour')
                ->visible(fn(Device $record) => self::visible($record, self::START_ODOUR))
                ->action(function (Device $record) {
                    $record->definition()->startOdour($record);
                }),
            Action::make('Start Lightning')
                ->visible(fn(Device $record) => self::visible($record, self::START_LIGHTNING))
                ->action(function (Device $record) {
                    $record->definition()->startLightning($record);
                }),
            Action::make('Stop Lightning')
                ->visible(fn(Device $record) => self::visible($record, self::STOP_LIGHTNING))
                ->action(function (Device $record) {
                    $record->definition()->stopLightning($record);
                }),
            Action::make('Start Feeding')
                ->visible(fn(Device $record) => self::visible($record, self::START_FEEDING))
                ->schema(function (Device $record) {
                    $settings = $record->configuration['settings'] ?? [];
                    $definition = $record->definition();

                    if ($definition::FEEDER_COUNT > 1) {
                        return [
                            TextInput::make('amount1')
                                ->label('Hopper 1 Amount')
                                ->numeric()
                                ->minValue(0)
                                ->required()
                                ->default($settings['amount1'] ?? 1),
                            TextInput::make('amount2')
                                ->label('Hopper 2 Amount')
                                ->numeric()
                                ->minValue(0)
                                ->required()
                                ->default($settings['amount2'] ?? 1),
                        ];
                    }

                    return [
                        TextInput::make('amount')
                            ->label('Amount')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->default($settings['amount'] ?? 10),
                    ];
                })
                ->modalHeading('Start Feeding')
                ->modalSubmitActionLabel('Feed')
                ->action(function (Device $record, array $data) {
                    $definition = $record->definition();

                    if ($definition::FEEDER_COUNT > 1) {
                        $definition->startFeeding($record, (int) $data['amount1'], (int) $data['amount2']);
                    } else {
                        $definition->startFeeding($record, (int) $data['amount']);
                    }
                }),
            self::feedingsToday(),
            Action::make('Reset Add Water')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_ADD_WATER))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->resetAddWater($record);
                }),
            Action::make('Reset Cube')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_CUBE))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->resetCube($record);
                }),
            Action::make('Drain and Flush')
                ->visible(fn(Device $record) => self::visible($record, self::DRAIN_AND_FLUSH))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->drainAndFlush($record);
                }),
            Action::make('Refill')
                ->visible(fn(Device $record) => self::visible($record, self::REFILL))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->refill($record);
                }),
            Action::make('Drain')
                ->visible(fn(Device $record) => self::visible($record, self::DRAIN))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->drain($record);
                }),
            Action::make('Deep Clean')
                ->visible(fn(Device $record) => self::visible($record, self::DEEP_CLEAN))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->deepClean($record);
                }),
            // Reboot is only offered for NextGen devices, over telnet - older
            // devices' MQTT reboot RPC was never reliably reverse-engineered
            // and has been removed. Deliberately NOT gated on mqtt_connected
            // like everything else here - it's a different transport, and
            // this is exactly the recovery path you'd reach for when the
            // device is stuck/unresponsive over MQTT but still reachable on
            // the network.
            Action::make('Reboot (Telnet)')
                ->label('Reboot')
                ->visible(fn(Device $record) => (bool) ($record->isNextGen() ?? false))
                ->requiresConfirmation()
                ->modalDescription('Reboots the device over telnet using its built-in root credentials.')
                ->action(function (Device $record) {
                    $ipAddress = $record->configuration()->ipAddress ?? null;

                    if (empty($ipAddress)) {
                        Notification::make()
                            ->danger()
                            ->title('No IP address known for this device')
                            ->send();

                        return;
                    }

                    $username = config('petkit.telnet_username');
                    $password = config('petkit.telnet_password');

                    if (empty($username) || empty($password)) {
                        Notification::make()
                            ->danger()
                            ->title('Telnet credentials not configured')
                            ->body('Set them under System -> Configuration -> Devices')
                            ->send();

                        return;
                    }

                    try {
                        $telnet = new TelnetClient($ipAddress);
                        $telnet->login($username, $password);
                        $telnet->exec('reboot');
                        $telnet->close();

                        Notification::make()
                            ->success()
                            ->title('Reboot command sent via Telnet')
                            ->send();
                    } catch (Throwable $e) {
                        Log::warning('[Telnet] Reboot failed', [
                            'device' => $record->id,
                            'ip' => $ipAddress,
                            'error' => $e->getMessage(),
                        ]);

                        Notification::make()
                            ->danger()
                            ->title('Telnet reboot failed')
                            ->body($e->getMessage())
                            ->send();
                    }
                }),
            Action::make('Reset State')
                ->visible(fn(Device $record) => self::visible($record, self::RESET_WORKING_STATE))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->resetWorkingState($record);
                }),
            // Pack a waste bag (start_action:9) - this is the companion
            // app's manual "pack now" button and the only thing that
            // triggers the device's NFC bag-authentication call to the
            // Petkit cloud (dev_package_auth), so it gets a confirmation
            // like the other consequential maintenance actions above.
            Action::make('Pack Waste Bag')
                ->visible(fn(Device $record) => self::visible($record, self::PACK_WASTE_BAG))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->packWasteBag($record);
                }),
            // Reset to home position (start_action:3, "复位" in the app) -
            // runs the pan motor back to its parked position.
            Action::make('Recover')
                ->visible(fn(Device $record) => self::visible($record, self::RECOVER))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->definition()->recover($record);
                }),
            // The sealing door is a single toggle in the vendor app too -
            // it always sends start_action:11 and lets the device decide
            // open vs. close from its own hall sensors, see PurobotUltra's
            // toggleDoor().
            Action::make('Toggle Sealing Door')
                ->visible(fn(Device $record) => self::visible($record, self::TOGGLE_DOOR))
                ->action(function (Device $record) {
                    $record->definition()->toggleDoor($record);
                }),
            // Pause/resume/stop whichever cycle is currently running
            // (cleaning, litter dump, recover, smooth...) - the vendor app
            // sends the same stop/continue/end_action code as the
            // in-progress start_action, read back from the device's own
            // reported work mode rather than guessed here.
            Action::make('Pause')
                ->visible(fn(Device $record) => self::visible($record, self::PAUSE_CLEAN))
                ->action(function (Device $record) {
                    $record->definition()->pauseClean($record);
                }),
            Action::make('Continue')
                ->visible(fn(Device $record) => self::visible($record, self::CONTINUE_CLEAN))
                ->action(function (Device $record) {
                    $record->definition()->continueClean($record);
                }),
            Action::make('Terminate')
                ->visible(fn(Device $record) => self::visible($record, self::TERMINATE_CLEAN))
                ->action(function (Device $record) {
                    $record->definition()->terminateClean($record);
                }),
            // Available to every device: the `error` field is model-level (set e.g.
            // by a failed OTA, see DevOtaCompleteController), so clearing it does not need
            // per-device logic. Shown only while there is an error to clear.
            Action::make('Reset Error')
                ->label('Reset Error')
                ->visible(fn(Device $record) => (bool) $record->mqtt_connected && filled($record->error))
                ->requiresConfirmation()
                ->action(function (Device $record) {
                    $record->update(['error' => null]);
                }),
        ];
    }
}
