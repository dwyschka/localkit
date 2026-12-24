<?php

namespace App\Petkit\Devices\FreshElementSolo;

use App\DTOs\DeviceConfigurationDTO;
use App\DTOs\K3ConfigDTO;
use App\DTOs\MultiRangeDTO;
use App\DTOs\RangeDTO;
use App\DTOs\SandFullWeightDTO;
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

    // Grams per portion. Confirmed in the D4H/D4SH ctrl firmware: "factor" is
    // an alias of "factor1", stored unchecked; a feed dispenses amount / factor
    // whole portions (integer division) and real_amount reports portions *
    // factor. Both steps are skipped when factor <= 0, so 0 means amounts are
    // portion counts as-is - hence min 0, like the Yumshare Dual's factors.
    #[Number(
        technicalName: 'factor',
        name: 'Calibration Factor',
        commandTopic: 'setting/set',
        icon: 'mdi:tune-variant',
        valueTemplate: '{{ value_json.settings.factor }}',
        commandTemplate: '{"factor":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 100,
        step: 1
    )]
    public int $factor;
    // Internal only - not published to Home Assistant itself. This device
    // has no weight sensor or pet_discern topic, so nothing currently
    // resolves a real pet_id here; stays null until it does.
    public ?int $lastUsedByPetId;
    #[SettingSwitch(
        technicalName: 'food_warn',
        name: 'Refill alarm',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.foodWarn | string }}',
        commandTemplate: '{"foodWarn":{{ value }}}'
    )]
    public bool $foodWarn;

    #[SettingSwitch(
        technicalName: 'feed_sound',
        name: 'Food dispense prompt tone',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.feedSound }}',
        commandTemplate: '{"feedSound":{{ value }}}'
    )]
    public bool $feedSound;

    #[SettingSwitch(
        technicalName: 'multi_config',
        name: 'Multi Config',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.multiConfig }}',
        commandTemplate: '{"multiConfig":{{ value }}}'
    )]
    public bool $multiConfig;

    public RangeDTO $foodWarnRange;

    public RangeDTO $lightRange;

    #[SettingSwitch(
        technicalName: 'share_open',
        name: 'Share Open',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.shareOpen }}',
        commandTemplate: '{"shareOpen":{{ value }}}'
    )]
    public bool $shareOpen;

    #[SettingSwitch(
        technicalName: 'light_mode',
        name: 'Indicator Light',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.lightMode }}',
        commandTemplate: '{"lightMode":{{ value }}}'
    )]
    public bool $lightMode;

    public MultiRangeDTO $lightMultiRange;

    #[SettingSwitch(
        technicalName: 'manual_lock',
        name: 'Child lock',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.manualLock }}',
        commandTemplate: '{"manualLock":{{ value }}}'
    )]
    public bool $manualLock;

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
            'factor' => ['integer', 'min:0', 'max:100'],
            'error' => ['nullable', 'string'],
            'workingState' => ['nullable', 'string'],
            'lastUsedByPetId' => ['nullable', 'integer'],
            'lastUsedByName' => ['nullable', 'string'],
            'foodWarn' => ['bool'],
            'feedSound' => ['bool'],
            'multiConfig' => ['bool'],
            'desiccantDurability' => ['integer', 'min:0', 'max:90'],
            'desiccantNextChange' => [ 'integer', 'min:0'],
            'foodWarnRange' => [],
            'lightRange' => [],
            'shareOpen' => ['bool'],
            'lightMode' => ['bool'],
            'lightMultiRange' => [],
            'manualLock' => ['bool'],
            'amount' => ['integer', 'min:1', 'max:100'],
            'schedule' => ['array']
        ];
    }

    protected function defaults(): array
    {
        return [
            'ipAddress' => null,
            'factor' => 10,
            'error' => null,
            'workingState' => 'IDLE',
            'lastUsedByPetId' => null,
            'lastUsedByName' => null,
            'foodWarn' => true,
            'feedSound' => false,
            'multiConfig' => true,
            'shareOpen' => false,
            'lightMode' => false,
            'lightMultiRange' => [
                'name' => 'lightMultiRange',
                'ranges' => [['from' => 0, 'till' => 1440]],
            ],
            'manualLock' => false,
            'desiccantDurability' => 30,
            'desiccantNextChange' => 0,
            'amount' => 10,
            'schedule' => [],
            'foodWarnRange' => ['from' => 0, 'till' => 1440],
            'lightRange' => ['from' => 0, 'till' => 1440],
        ];
    }

    protected function casts(): array
    {
        return [
            'factor' => new IntegerCast(),
            'amount' => new IntegerCast(),
            'schedule' => new ArrayCast(),
            'multiConfig' => new BooleanCast(),
            'shareOpen' => new BooleanCast(),
            'lightMode' => new BooleanCast(),
            'lightMultiRange' => new DTOCast(MultiRangeDTO::class),
            'manualLock' => new BooleanCast(),
            'foodWarn' => new BooleanCast(),
            'feedSound' => new BooleanCast(),
            'ipAddress' => new StringCast(),
            'error' => new StringCast(),
            'workingState' => new StringCast(),
            'lastUsedByPetId' => new IntegerCast(),
            'lastUsedByName' => new StringCast(),
            'foodWarnRange' => new DTOCast(RangeDTO::class),
            'lightRange' => new DTOCast(RangeDTO::class),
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

        // Load settings
        $data['factor'] = $config['settings']['factor'] ?? null;
        $data['shareOpen'] = $config['settings']['shareOpen'] ?? null;
        $data['multiConfig'] = $config['settings']['multiConfig'] ?? null;
        $data['lightMode'] = $config['settings']['lightMode'] ?? null;
        $data['lightMultiRange'] = $config['settings']['lightMultiRange'] ?? null;
        $data['manualLock'] = $config['settings']['manualLock'] ?? null;
        $data['foodWarn'] = $config['settings']['foodWarn'] ?? null;
        $data['feedSound'] = $config['settings']['feedSound'] ?? null;
        $data['amount'] = $config['settings']['amount'] ?? null;
        $data['lightRange'] = $config['settings']['lightRange'] ?? null;
        $data['foodWarnRange'] = $config['settings']['foodWarnRange'] ?? null;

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
            ],
            'settings' => [
                'factor' => $this->factor,
                'shareOpen' => $this->shareOpen,
                'multiConfig' => $this->multiConfig,
                'lightMode' => $this->lightMode,
                'lightMultiRange' => $this->lightMultiRange->toArray(),
                'manualLock' => $this->manualLock,
                'foodWarn' => $this->foodWarn,
                'feedSound' => $this->feedSound,
                'amount' => $this->amount,
                'lightRange' => $this->lightRange->toArray(),
                'foodWarnRange' => $this->foodWarnRange->toArray(),
            ],
            'schedule' => $this->schedule
        ];
    }

    /**
     * Discovery entries this device no longer publishes, cleared from Home
     * Assistant on the next discovery (see AutoDiscoveryService::discover()).
     * factor used to be a read-only sensor; it is a number now.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function retiredDiscoveryEntities(): array
    {
        return [['sensor', 'factor']];
    }
}
