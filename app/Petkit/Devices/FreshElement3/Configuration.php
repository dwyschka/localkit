<?php

namespace App\Petkit\Devices\FreshElement3;

use App\DTOs\DeviceConfigurationDTO;
use App\DTOs\RangeDTO;
use App\Homeassistant\Button;
use App\Homeassistant\Attributes\SettingSwitch;
use App\Homeassistant\Number;
use App\Homeassistant\Select;
use App\Homeassistant\Sensor;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use WendellAdriel\ValidatedDTO\Casting\BooleanCast;
use WendellAdriel\ValidatedDTO\Casting\DTOCast;
use WendellAdriel\ValidatedDTO\Casting\IntegerCast;
use WendellAdriel\ValidatedDTO\Casting\StringCast;
use WendellAdriel\ValidatedDTO\Casting\ArrayCast;
use App\Petkit\Devices\Concerns\HasFeedersDesiccant;
use App\Petkit\Devices\Concerns\HasIpAddress;
use App\Petkit\Devices\Concerns\HasDeviceStatus;

class Configuration extends DeviceConfigurationDTO implements ConfigurationInterface
{
    use HasDeviceStatus;
    use HasIpAddress;

    use HasFeedersDesiccant;
    // Internal only - not published to Home Assistant itself. This device
    // has no weight sensor or pet_discern topic, so nothing currently
    // resolves a real pet_id here; stays null until it does.
    public ?int $lastUsedByPetId;

    #[Sensor(
        technicalName: 'bowl_weight',
        name: 'Bowl Weight',
        icon: 'mdi:scale',
        unitOfMeasurement: 'g',
        valueTemplate: '{{ value_json.states.weight }}',
        entityCategory: 'diagnostic'
    )]
    public ?int $weight;

    // The D3 hopper sensor reports 2 (enough), 1 (running low) or 0 (empty).
    // Kept as its own state so alerts can use the level itself - states.error
    // is cleared again as soon as the hopper is refilled.
    #[Sensor(
        technicalName: 'food_level',
        name: 'Food Level',
        icon: 'mdi:food-drumstick',
        valueTemplate: "{{ 'Empty' if value_json.states.food == 0 else ('Low' if value_json.states.food == 1 else ('Ok' if value_json.states.food == 2 else 'Unknown')) }}",
        entityCategory: 'diagnostic'
    )]
    public ?int $food;

    #[SettingSwitch(
        technicalName: 'manual_lock',
        name: 'Child lock',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.manualLock }}',
        commandTemplate: '{"manualLock":{{ value }}}'
    )]
    public bool $manualLock;

    #[SettingSwitch(
        technicalName: 'light_mode',
        name: 'Indicator Light',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.lightMode }}',
        commandTemplate: '{"lightMode":{{ value }}}'
    )]
    public bool $lightMode;

    public RangeDTO $lightRange;

    #[SettingSwitch(
        technicalName: 'sound_enable',
        name: 'Voice for Food Dispensing',
        icon: 'mdi:volume-low',
        valueTemplate: '{{ value_json.settings.soundEnable }}',
        commandTemplate: '{"soundEnable":{{ value }}}'
    )]
    public bool $soundEnable;

    #[SettingSwitch(
        technicalName: 'system_sound_enable',
        name: 'Voice Prompt',
        icon: 'mdi:desktop-classic',
        valueTemplate: '{{ value_json.settings.systemSoundEnable }}',
        commandTemplate: '{"systemSoundEnable":{{ value }}}'
    )]
    public bool $systemSoundEnable;

    #[Number(
        technicalName: 'volume',
        name: 'Volume',
        commandTopic: 'setting/set',
        icon: 'mdi:speaker',
        valueTemplate: '{{ value_json.settings.volume }}',
        commandTemplate: '{"volume":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 9,
        step: 1
    )]
    public int $volume;

    #[Sensor(
        technicalName: 'selected_sound',
        name: 'Selected Sound',
        icon: 'mdi:music-note',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.selectedSound }}'
    )]
    public int $selectedSound;

    #[Select(
        technicalName: 'language',
        name: 'Language',
        options: ['en_US', 'zh_CN'],
        commandTopic: 'setting/set',
        icon: 'mdi:translate',
        valueTemplate: '{{ value_json.settings.language }}',
        commandTemplate: '{"language": "{{value}}"}',
        entityCategory: 'config'
    )]
    public string $language;

    #[SettingSwitch(
        technicalName: 'surplus_control',
        name: 'Surplus Control',
        icon: 'mdi:scale',
        valueTemplate: '{{ value_json.settings.surplusControl }}',
        commandTemplate: '{"surplusControl":{{ value }}}'
    )]
    public bool $surplusControl;

    #[Number(
        technicalName: 'surplus',
        name: 'Surplus',
        commandTopic: 'setting/set',
        icon: 'mdi:food-drumstick',
        valueTemplate: '{{ value_json.settings.surplus }}',
        commandTemplate: '{"surplus":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 500,
        step: 10
    )]
    public int $surplus;

    #[SettingSwitch(
        technicalName: 'disturb_mode',
        name: 'Do Not Disturb',
        icon: 'mdi:sleep',
        valueTemplate: '{{ value_json.settings.disturbMode }}',
        commandTemplate: '{"disturbMode":{{ value }}}'
    )]
    public bool $disturbMode;

    public RangeDTO $disturbRange;

    public array $d3SoundFirmware;

    #[Sensor(
        technicalName: 'num_limit',
        name: 'Num Limit',
        icon: 'mdi:information-outline',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.numLimit }}'
    )]
    public int $numLimit;

    #[Select(
        technicalName: 'amount',
        name: 'Amount',
        options: [
            '10',
            '15',
            '20',
            '25',
            '30',
            '35',
            '40',
            '45',
            '50'
        ],
        commandTopic: 'setting/set',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.settings.amount }}',
        commandTemplate: ' {"amount": "{{value}}"}',
        entityCategory: 'config'
    )]
    public int $amount;

    public array $schedule;


    protected function rules(): array
    {
        return [
            'ipAddress' => ['nullable', 'string'],
            'error' => ['nullable', 'string'],
            'workingState' => ['nullable', 'string'],
            'lastUsedByPetId' => ['nullable', 'integer'],
            'lastUsedByName' => ['nullable', 'string'],
            'weight' => ['nullable', 'integer'],
            'food' => ['nullable', 'integer', 'min:0', 'max:2'],
            'manualLock' => ['bool'],
            'lightMode' => ['bool'],
            'lightRange' => [],
            'soundEnable' => ['bool'],
            'systemSoundEnable' => ['bool'],
            'volume' => ['integer', 'min:0', 'max:9'],
            'selectedSound' => ['integer'],
            'language' => ['string'],
            'surplusControl' => ['bool'],
            'surplus' => ['integer', 'min:0'],
            'disturbMode' => ['bool'],
            'disturbRange' => [],
            'd3SoundFirmware' => ['array'],
            'numLimit' => ['integer', 'min:0'],
            'desiccantDurability' => ['integer', 'min:0', 'max:90'],
            'desiccantNextChange' => ['integer', 'min:0'],
            'amount' => ['integer', 'min:1', 'max:100'],
            'schedule' => ['array']
        ];
    }

    protected function defaults(): array
    {
        return [
            'ipAddress' => null,
            'error' => null,
            'workingState' => 'IDLE',
            'lastUsedByPetId' => null,
            'lastUsedByName' => null,
            'weight' => null,
            'food' => null,
            'manualLock' => false,
            'lightMode' => true,
            'soundEnable' => false,
            'systemSoundEnable' => true,
            'volume' => 4,
            'selectedSound' => -1,
            'language' => 'en_US',
            'surplusControl' => true,
            'surplus' => 60,
            'disturbMode' => false,
            'd3SoundFirmware' => [],
            'numLimit' => 5,
            'desiccantDurability' => 30,
            'desiccantNextChange' => 0,
            'amount' => 10,
            'schedule' => [],
            'lightRange' => ['from' => 0, 'till' => 1440],
            'disturbRange' => ['from' => 1320, 'till' => 360],
        ];
    }

    protected function casts(): array
    {
        return [
            'amount' => new IntegerCast(),
            'volume' => new IntegerCast(),
            'selectedSound' => new IntegerCast(),
            'surplus' => new IntegerCast(),
            'numLimit' => new IntegerCast(),
            'schedule' => new ArrayCast(),
            'd3SoundFirmware' => new ArrayCast(),
            'manualLock' => new BooleanCast(),
            'lightMode' => new BooleanCast(),
            'soundEnable' => new BooleanCast(),
            'systemSoundEnable' => new BooleanCast(),
            'surplusControl' => new BooleanCast(),
            'disturbMode' => new BooleanCast(),
            'ipAddress' => new StringCast(),
            'error' => new StringCast(),
            'workingState' => new StringCast(),
            'lastUsedByPetId' => new IntegerCast(),
            'lastUsedByName' => new StringCast(),
            'language' => new StringCast(),
            'lightRange' => new DTOCast(RangeDTO::class),
            'disturbRange' => new DTOCast(RangeDTO::class),
        ];
    }

    public static function fromDevice(Device|BluetoothDevice $device): self
    {
        $config = $device->configuration;

        $data = [];

        // Load consumables
        $data['desiccantDurability'] = $config['consumables']['desiccantDurability'] ?? null;
        $data['desiccantNextChange'] = $config['consumables']['desiccantNextChange'] ?? null;

        // Load states
        $data['ipAddress'] = $config['states']['ipAddress'] ?? null;
        $data['workingState'] = $config['states']['state'] ?? null;
        $data['error'] = $config['states']['error'] ?? null;
        $data['lastUsedByPetId'] = $config['states']['lastUsedByPetId'] ?? null;
        $data['lastUsedByName'] = $config['states']['lastUsedByName'] ?? null;
        $data['weight'] = $config['states']['weight'] ?? null;
        $data['food'] = $config['states']['food'] ?? null;

        // Load settings
        $data['manualLock'] = $config['settings']['manualLock'] ?? null;
        $data['lightMode'] = $config['settings']['lightMode'] ?? null;
        $data['lightRange'] = $config['settings']['lightRange'] ?? null;
        $data['soundEnable'] = $config['settings']['soundEnable'] ?? null;
        $data['systemSoundEnable'] = $config['settings']['systemSoundEnable'] ?? null;
        $data['volume'] = $config['settings']['volume'] ?? null;
        $data['selectedSound'] = $config['settings']['selectedSound'] ?? null;
        $data['language'] = $config['settings']['language'] ?? null;
        $data['surplusControl'] = $config['settings']['surplusControl'] ?? null;
        $data['surplus'] = $config['settings']['surplus'] ?? null;
        $data['disturbMode'] = $config['settings']['disturbMode'] ?? null;
        $data['disturbRange'] = $config['settings']['disturbRange'] ?? null;
        $data['d3SoundFirmware'] = $config['settings']['d3SoundFirmware'] ?? null;
        $data['numLimit'] = $config['settings']['numLimit'] ?? null;
        $data['amount'] = $config['settings']['amount'] ?? null;

        // Load schedule
        $data['schedule'] = $config['schedule'] ?? null;

        // Filter out null values to let defaults() handle missing data
        return new self(array_filter($data, fn($value) => $value !== null));
    }

    public function toArray(): array
    {
        return [
            'consumables' => [
                'desiccantDurability' => $this->desiccantDurability,
                'desiccantNextChange' => $this->desiccantNextChange,
            ],
            'states' => [
                'state' => $this->workingState,
                'error' => $this->error,
                'ipAddress' => $this->ipAddress,
                'lastUsedByPetId' => $this->lastUsedByPetId,
                'lastUsedByName' => $this->lastUsedByName,
                'weight' => $this->weight,
                'food' => $this->food,
            ],
            'settings' => [
                'manualLock' => $this->manualLock,
                'lightMode' => $this->lightMode,
                'lightRange' => $this->lightRange->toArray(),
                'soundEnable' => $this->soundEnable,
                'systemSoundEnable' => $this->systemSoundEnable,
                'volume' => $this->volume,
                'selectedSound' => $this->selectedSound,
                'language' => $this->language,
                'surplusControl' => $this->surplusControl,
                'surplus' => $this->surplus,
                'disturbMode' => $this->disturbMode,
                'disturbRange' => $this->disturbRange->toArray(),
                'd3SoundFirmware' => $this->d3SoundFirmware,
                'numLimit' => $this->numLimit,
                'amount' => $this->amount,
            ],
            'schedule' => $this->schedule
        ];
    }

}
