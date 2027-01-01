<?php

namespace App\Petkit\Devices\PuraMax;

use App\DTOs\DeviceConfigurationDTO;
use App\DTOs\MultiRangeDTO;
use App\DTOs\SandFullWeightDTO;
use App\Homeassistant\BinarySensor;
use App\Homeassistant\Button;
use App\Homeassistant\Attributes\SettingSwitch;
use App\Homeassistant\Number;
use App\Homeassistant\Select;
use App\Homeassistant\Sensor;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Petkit\Devices\Concerns\DelayedCleaningOptions;
use App\Petkit\Devices\Concerns\CleaningIntervalOptions;
use App\Petkit\Devices\Concerns\HasIpAddress;
use App\Petkit\Devices\Concerns\HasLitterBoxCleaning;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use WendellAdriel\ValidatedDTO\Casting\BooleanCast;
use WendellAdriel\ValidatedDTO\Casting\DTOCast;
use WendellAdriel\ValidatedDTO\Casting\IntegerCast;
use WendellAdriel\ValidatedDTO\Casting\StringCast;
use WendellAdriel\ValidatedDTO\Casting\ArrayCast;
use App\Petkit\Devices\Concerns\HasDeviceStatus;

class Configuration extends DeviceConfigurationDTO implements ConfigurationInterface
{
    use HasIpAddress;
    use HasLitterBoxCleaning;
    use HasDeviceStatus;

    // Internal only - not published to Home Assistant itself, but resolved
    // to a name for lastUsedByName below whenever the weight sensor
    // matches a pet on pet_out (see setLastUsedBy()).
    public ?int $lastUsedByPetId;
    #[Sensor(
        technicalName: 'litter_weight',
        name: 'Litter Weight',
        icon: 'mdi:information-outline',
        deviceClass: 'weight',
        unitOfMeasurement: 'g',
        valueTemplate: '{{ value_json.litter.weight }}',
        entityCategory: 'diagnostic'
    )]
    public int $litterWeight;

    #[Sensor(
        technicalName: 'used_times',
        name: 'Used Times',
        icon: 'mdi:counter',
        valueTemplate: '{{ value_json.litter.usedTimes }}',
        entityCategory: 'diagnostic'
    )]
    public int $litterUsedTimes;

    #[Sensor(
        technicalName: 'litter_percent',
        name: 'Litter Percentage',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.litter.percent }}',
        entityCategory: 'diagnostic'
    )]
    public int $litterPercent;

    #[SettingSwitch(
        technicalName: 'share_open',
        name: 'Share Open',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.shareOpen }}',
        commandTemplate: '{"shareOpen":{{ value }}}'
    )]
    public bool $shareOpen;


    #[Select(
        technicalName: 'sand_type',
        name: 'Litter Type',
        options: [
            'Betonit/Mineral',
            'Tofu',
            'Sand'
        ],
        commandTopic: 'setting/set',
        icon: 'mdi:information-outline',
        valueTemplate: '
                {% if value_json.settings.sandType == 1 %}
                  Betonit/Mineral
                {% elif value_json.settings.sandType == 2 %}
                  Tofu
                {% else %}
                  Sand
                {% endif %}
        ',
        commandTemplate: '
                {% if value == "Betonit/Mineral" %}
                  {"sandType": 1}
                {% elif value == "Tofu" %}
                  {"sandType": 2}
                {% else %}
                  {"sandType": 3}
                {% endif %}
        ',
        entityCategory: 'config'
    )]
    public int $sandType;

    #[SettingSwitch(
        technicalName: 'manual_lock',
        name: 'Child lock',
        icon: 'mdi:lock',
        valueTemplate: '{{ value_json.settings.manualLock }}',
        commandTemplate: '{"manualLock":{{ value }}}'
    )]
    public bool $manualLock;

    #[SettingSwitch(
        technicalName: 'click_ok_enable',
        name: 'Click OK Enable',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.clickOkEnable }}',
        commandTemplate: '{"clickOkEnable":{{ value }}}'
    )]
    public bool $clickOkEnable;

    #[SettingSwitch(
        technicalName: 'display',
        name: 'Set Screen Display',
        icon: 'mdi:monitor',
        valueTemplate: '{{ value_json.settings.lightMode }}',
        commandTemplate: '{"lightMode":{{ value }}}'
    )]
    public bool $lightMode;

    #[SettingSwitch(
        technicalName: 'auto_work',
        name: 'Auto Cleaning',
        icon: 'mdi:broom',
        valueTemplate: '{{ value_json.settings.autoWork }}',
        commandTemplate: '{"autoWork":{{ value }}}'
    )]
    public bool $autoWork;


    #[SettingSwitch(
        technicalName: 'downpos',
        name: 'Uninterrupted Rotation',
        icon: 'mdi:cached',
        valueTemplate: '{{ value_json.settings.downpos }}',
        commandTemplate: '{"downpos":{{ value }}}'
    )]
    public bool $downpos;
    #[BinarySensor(
        technicalName: 'deep_refresh',
        name: 'Deep Refresh',
        icon: 'mdi:refresh',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.deepRefresh }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $deepRefresh;



    #[Select(
        technicalName: 'unit',
        name: 'Unit',
        options: [
            'Kilogram',
            'Pound',
        ],
        commandTopic: 'setting/set',
        icon: 'mdi:weight',
        valueTemplate: '
                {% if value_json.settings.unit == 0 %}
                  Kilogram
                {% else %}
                  Pound
                {% endif %}
        ',
        commandTemplate: '
                {% if value == "Pound" %}
                  {"unit": 1}
                {% else %}
                  {"unit": 0}
                {% endif %}
        ',
        entityCategory: 'config'
    )]
    public int $unit;

    #[Select(
        technicalName: 'language',
        name: 'Language',
        options: [
            'English',
            'German',
            'Spanish',
            'Chinese',
            'Italiano',
            'Japanese',
            'Portuguese',
            'Turkish',
            'Russian',
            'French',
        ],
        commandTopic: 'setting/set',
        icon: 'mdi:information-outline',
        valueTemplate: '
                {% if value_json.settings.language == "en_US" %}
                    English
                {% elif value_json.settings.language == "de_DE" %}
                    German
                {% elif value_json.settings.language == "es_ES" %}
                    Spanish
                {% elif value_json.settings.language == "zh_CN" %}
                    Chinese
                {% elif value_json.settings.language == "ja_JP" %}
                    Japanese
                {% elif value_json.settings.language == "it_IT" %}
                    Italiano
                {% elif value_json.settings.language == "pt_PT" %}
                    Portuguese
                {% elif value_json.settings.language == "tr_TR" %}
                    Turkish
                {% elif value_json.settings.language == "ru_RU" %}
                    Russian
                {% else %}
                    French
                {% endif %}
        ',
        commandTemplate: '
{% if value == "English" %}
    {"language": "en_US"}
{% elif value == "German" %}
    {"language": "de_DE"}
{% elif value == "Spanish" %}
    {"language": "es_ES"}
{% elif value == "Chinese" %}
    {"language": "zh_CN"}
{% elif value == "Japanese" %}
    {"language": "ja_JP"}
{% elif value == "Italiano" %}
    {"language": "it_IT"}
{% elif value == "Portuguese" %}
    {"language": "pt_PT"}
{% elif value == "Turkish" %}
    {"language": "tr_TR"}
{% elif value == "Russian" %}
    {"language": "ru_RU"}
{% else %}
    {"language": "fr_FR"}
{% endif %}
        ',
        entityCategory: 'config'
    )]
    public string $language;


    #[SettingSwitch(
        technicalName: 'underweight',
        name: 'Disable auto cleaning for light weight',
        icon: 'mdi:feather',
        valueTemplate: '{{ value_json.settings.underweight }}',
        commandTemplate: '{"underweight":{{ value }}}'
    )]
    public bool $underweight;


    #[SettingSwitch(
        technicalName: 'sand_saving',
        name: 'Litter-saving Mode',
        icon: 'mdi:content-save',
        valueTemplate: '{{ value_json.settings.sandSaving }}',
        commandTemplate: '{"sandSaving":{{ value }}}'
    )]
    public bool $sandSaving;

    #[SettingSwitch(
        technicalName: 'fixed_time_refresh',
        name: 'Scheduled Deodorizing',
        icon: 'mdi:spray-bottle',
        valueTemplate: '{{ value_json.settings.fixedTimeRefresh }}',
        commandTemplate: '{"fixedTimeRefresh":{{ value }}}'
    )]
    public bool $fixedTimeRefresh;

    #[Select(
        technicalName: 'stop_time',
        name: 'Stop Time',
        // Same value set as auto_interval_min; what stopTime means on the
        // device is still unknown, so this is a value list, not a semantic.
        options: CleaningIntervalOptions::VALUES,
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.stopTime }}',
        commandTemplate: '{"stopTime": {{value}}}',
        entityCategory: 'config'
    )]
    public int $stopTime;

    public SandFullWeightDTO $sandFullWeight;

    #[SettingSwitch(
        technicalName: 'disturb_mode',
        name: 'Do not disturb',
        icon: 'mdi:bell',
        valueTemplate: '{{ value_json.settings.disturbMode }}',
        commandTemplate: '{"disturbMode":{{ value }}}'
    )]
    public bool $disturbMode;

    public MultiRangeDTO $disturbMultiRange;
    public MultiRangeDTO $lightMultiRange;


    public array $sandSetUseConfig;
    #[SettingSwitch(
        technicalName: 'deep_clean',
        name: 'Deep Cleaning',
        icon: 'mdi:broom',
        valueTemplate: '{{ value_json.settings.deepClean }}',
        commandTemplate: '{"deepClean":{{ value }}}'
    )]
    public bool $deepClean;
    #[SettingSwitch(
        technicalName: 'remove_sand',
        name: 'Remove Sand',
        icon: 'mdi:broom',
        valueTemplate: '{{ value_json.settings.removeSand }}',
        commandTemplate: '{"removeSand":{{ value }}}'
    )]
    public bool $removeSand;

    #[SettingSwitch(
        technicalName: 'bury',
        name: 'Waste Covering',
        icon: 'mdi:broom',
        valueTemplate: '{{ value_json.settings.bury }}',
        commandTemplate: '{"bury":{{ value }}}'
    )]
    public bool $bury;
    #[Number(
        technicalName: 'pet_in_tip_limit',
        name: 'Pet In Tip Limit',
        commandTopic: 'setting/set',
        icon: 'mdi:scale',
        valueTemplate: '{{ value_json.settings.petInTipLimit }}',
        commandTemplate: '{"petInTipLimit":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 10000,
        step: 1
    )]
    public int $petInTipLimit;

    #[Number(
        technicalName: 'n50Durability',
        name: 'N50 Durability',
        commandTopic: 'setting/set',
        icon: 'mdi:diamond-stone',
        valueTemplate: '{{ value_json.consumables.n50Durability }}',
        commandTemplate: '{"n50Durability":{{ value }}}',
        payloadOn: 1,
        payloadOff: 0,
        entityCategory: 'config',
        min: 0,
        max: 90,
        step: 1
    )]
    public int $n50Durability;

    #[Sensor(
        technicalName: 'durabilityInDays',
        name: 'Next N50 Change in Days',
        icon: 'mdi:update',
        unitOfMeasurement: 'd',
        valueTemplate: '{{ ((value_json.consumables.n50NextChange - as_timestamp(now())) / 86400) | round(1) }}',
        entityCategory: 'diagnostic'
    )]
    public mixed $n50NextChange;
    #[Button(
        technicalName: 'action_reset_n50',
        name: 'Reset N50',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "reset_n50"}',
        availabilityTemplate: 'online',
    )]
    private $actionResetN50 = 9;

    #[Button(
        technicalName: 'action_maintenance_start',
        name: 'Maintenance Start',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "start_maintenance"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionMaintenance = 9;

    #[Button(
        technicalName: 'action_maintenance_stop',
        name: 'Maintenance Stop',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "stop_maintenance"}',
        availabilityTemplate: '{% if value_json.states.state == "MAINTENANCE" %}online{% else %}offline{% endif %}',
    )]
    private $actionStopMaintenance = 9;

    #[Button(
        technicalName: 'action_lightning_start',
        name: 'Lightning Start',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "start_lightning"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionStartLightning = 1;

    #[Button(
        technicalName: 'action_lightning_stop',
        name: 'Lightning Stop',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "stop_lightning"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionStopLightning = 1;

    #[Button(
        technicalName: 'action_odour_start',
        name: 'Odour Start',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "start_odour"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionStartOdour = 1;

    #[Button(
        technicalName: 'action_cleaning_start',
        name: 'Cleaning Start',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "start_cleaning"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionCleaning = 1;

    #[Button(
        technicalName: 'action_dump_litter',
        name: 'Dump Litter',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "dump_litter"}',
        availabilityTemplate: '{% if value_json.states.state == "IDLE" %}online{% else %}offline{% endif %}',
    )]
    private $actionDumpLitter = 1;

    protected function rules(): array
    {
        return [
            'ipAddress' => ['nullable', 'string'],
            'error' => ['nullable', 'string'],
            'workingState' => ['nullable', 'string'],
            'lastUsedByPetId' => ['nullable', 'integer'],
            'lastUsedByName' => ['nullable', 'string'],
            'litterWeight' => ['integer', 'min:0'],
            'litterUsedTimes' => ['integer', 'min:0'],
            'litterPercent' => ['integer', 'min:0', 'max:100'],
            'shareOpen' => ['bool'],
            'typeCode' => ['integer'],
            'sandType' => ['integer', 'in:0,1,2,3'],
            'manualLock' => ['bool'],
            'clickOkEnable' => ['bool'],
            'lightMode' => ['bool'],
            'autoWork' => ['bool'],
            'fixedTimeClear' => ['integer'],
            'downpos' => ['bool'],
            'language' => ['string', 'min:5', 'max:5'],
            'deepRefresh' => ['bool'],
            'autoIntervalMin' => ['integer', 'min:0'],
            'stillTime' => ['integer', 'min:0'],
            'unit' => ['bool'],
            'avoidRepeat' => ['bool'],
            'underweight' => ['bool'],
            'kitten' => ['bool'],
            'sandSaving' => ['bool'],
            'fixedTimeRefresh' => ['bool'],
            'stopTime' => ['integer', 'min:0'],
            'sandFullWeight' => ['array', 'size:5'],
            'sandFullWeight.*' => ['integer', 'min:0'],
            'disturbMode' => ['bool'],
            'disturbMultiRange' => ['array'],
            'lightMultiRange' => ['array'],
            'sandSetUseConfig' => ['array'],
            'lightest' => ['integer', 'min:0'],
            'deepClean' => ['bool'],
            'removeSand' => ['bool'],
            'bury' => ['bool'],
            'petInTipLimit' => ['integer', 'min:0'],
            'n50Durability' => ['integer', 'min:0', 'max:90'],
            'n50NextChange' => ['nullable']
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
            'litterWeight' => 0,
            'litterUsedTimes' => 0,
            'litterPercent' => 100,
            'shareOpen' => false,
            'typeCode' => 0,
            'sandType' => 0,
            'manualLock' => false,
            'clickOkEnable' => true,
            'lightMode' => false,
            'autoWork' => true,
            'fixedTimeClear' => 0,
            'downpos' => false,
            'deepRefresh' => false,
            'autoIntervalMin' => 0,
            'stillTime' => 30,
            'unit' => 0,
            'language' => 'de_DE',
            'avoidRepeat' => true,
            'underweight' => false,
            'kitten' => false,
            'sandSaving' => false,
            'fixedTimeRefresh' => false,
            'stopTime' => 600,
            'sandFullWeight' => [],
            'disturbMode' => false,
            'disturbMultiRange' => [
                'name' => 'disturbMultiRange',
                'ranges' => [
                    ['from' => 0, 'till' => 1440]
                ]
            ],
            'lightMultiRange' => [
                'name' => 'lightMultiRange',
                'ranges' => [
                   ['from' => 0, 'till' => 1440]
                ]
            ],
            'sandSetUseConfig' => [
                [40, 60, 85],
                [40, 60, 85],
                [40, 60, 85],
                [40, 60, 85]
            ],
            'lightest' => 1840,
            'deepClean' => false,
            'removeSand' => true,
            'bury' => false,
            'petInTipLimit' => 15,
            'n50Durability' => 30,
            'n50NextChange' => 0
        ];
    }

    protected function casts(): array
    {
        return [
            'ipAddress' => new StringCast(),
            'error' => new StringCast(),
            'workingState' => new StringCast(),
            'lastUsedByPetId' => new IntegerCast(),
            'lastUsedByName' => new StringCast(),
            'litterWeight' => new IntegerCast(),
            'litterUsedTimes' => new IntegerCast(),
            'litterPercent' => new IntegerCast(),
            'shareOpen' => new BooleanCast(),
            'typeCode' => new IntegerCast(),
            'sandType' => new IntegerCast(),
            'manualLock' => new BooleanCast(),
            'clickOkEnable' => new BooleanCast(),
            'lightMode' => new BooleanCast(),
            'autoWork' => new BooleanCast(),
            'fixedTimeClear' => new IntegerCast(),
            'downpos' => new BooleanCast(),
            'deepRefresh' => new BooleanCast(),
            'autoIntervalMin' => new IntegerCast(),
            'stillTime' => new IntegerCast(),
            'unit' => new IntegerCast(),
            'language' => new StringCast(),
            'avoidRepeat' => new BooleanCast(),
            'underweight' => new BooleanCast(),
            'kitten' => new BooleanCast(),
            'sandSaving' => new BooleanCast(),
            'fixedTimeRefresh' => new BooleanCast(),
            'stopTime' => new IntegerCast(),
            'sandFullWeight' => new DTOCast(SandFullWeightDTO::class),
            'disturbMode' => new BooleanCast(),
            'disturbMultiRange' => new DTOCast(MultiRangeDTO::class),
            'lightMultiRange' => new DTOCast(MultiRangeDTO::class),
            'sandSetUseConfig' => new ArrayCast(),
            'lightest' => new IntegerCast(),
            'deepClean' => new BooleanCast(),
            'removeSand' => new BooleanCast(),
            'bury' => new BooleanCast(),
            'petInTipLimit' => new IntegerCast(),
            'n50Durability' => new IntegerCast(),

        ];
    }

    /**
     * Create DTO from Device model
     */
    public static function fromDevice(Device|BluetoothDevice $device): self
    {
        $config = $device->configuration;

        $data = [];

        $data['workingState'] = $device->working_state;
        $data['error'] = $device->error;
        $data['ipAddress'] = $config['states']['ipAddress'] ?? null;
        $data['lastUsedByPetId'] = $config['states']['lastUsedByPetId'] ?? null;
        $data['lastUsedByName'] = $config['states']['lastUsedByName'] ?? null;

        // Load consumables
        $data['n50Durability'] = $config['consumables']['n50Durability'] ?? null;
        $data['n50NextChange'] = $config['consumables']['n50NextChange'] ?? null;

        // Load litter
        $data['litterWeight'] = $config['litter']['weight'] ?? null;
        $data['litterUsedTimes'] = $device->histories()->whereDate('created_at', now()->toDateTime())->where('type', '=', 'IN_USE')->count();
        $data['litterPercent'] = $config['litter']['percent'] ?? null;

        // Load settings
        $data['shareOpen'] = $config['settings']['shareOpen'] ?? null;
        $data['typeCode'] = $config['settings']['typeCode'] ?? null;
        $data['sandType'] = $config['settings']['sandType'] ?? null;
        $data['manualLock'] = $config['settings']['manualLock'] ?? null;
        $data['clickOkEnable'] = $config['settings']['clickOkEnable'] ?? null;
        $data['lightMode'] = $config['settings']['lightMode'] ?? null;
        $data['autoWork'] = $config['settings']['autoWork'] ?? null;
        $data['fixedTimeClear'] = $config['settings']['fixedTimeClear'] ?? null;
        $data['downpos'] = $config['settings']['downpos'] ?? null;
        $data['deepRefresh'] = $config['settings']['deepRefresh'] ?? null;
        $data['autoIntervalMin'] = $config['settings']['autoIntervalMin'] ?? null;
        $data['stillTime'] = $config['settings']['stillTime'] ?? null;
        $data['unit'] = $config['settings']['unit'] ?? null;
        $data['language'] = $config['settings']['language'] ?? null;
        $data['avoidRepeat'] = $config['settings']['avoidRepeat'] ?? null;
        $data['underweight'] = $config['settings']['underweight'] ?? null;
        $data['kitten'] = $config['settings']['kitten'] ?? null;
        $data['sandSaving'] = $config['settings']['sandSaving'] ?? null;
        $data['fixedTimeRefresh'] = $config['settings']['fixedTimeRefresh'] ?? null;
        $data['stopTime'] = $config['settings']['stopTime'] ?? null;
        $data['sandFullWeight'] = $config['settings']['sandFullWeight'] ?? null;
        $data['disturbMode'] = $config['settings']['disturbMode'] ?? null;
        $data['disturbMultiRange'] = $config['settings']['disturbMultiRange'] ?? null;
        $data['lightMultiRange'] = $config['settings']['lightMultiRange'] ?? null;
        $data['sandSetUseConfig'] = $config['settings']['sandSetUseConfig'] ?? null;
        $data['lightest'] = $config['settings']['lightest'] ?? null;
        $data['deepClean'] = $config['settings']['deepClean'] ?? null;
        $data['removeSand'] = $config['settings']['removeSand'] ?? null;
        $data['bury'] = $config['settings']['bury'] ?? null;
        $data['petInTipLimit'] = $config['settings']['petInTipLimit'] ?? null;


        // Filter out null values to let defaults() handle missing data
        return new self(array_filter($data, fn($value) => $value !== null));
    }

    /**
     * Convert to the array format expected by your system
     */
    public function toArray(): array
    {
        return [
            'consumables' => [
                'n50Durability' => $this->n50Durability,
                'n50NextChange' => $this->n50NextChange
            ],
            'states' => [
                'error' => $this->error,
                'state' => $this->workingState,
                'ipAddress' => $this->ipAddress,
                'lastUsedByPetId' => $this->lastUsedByPetId,
                'lastUsedByName' => $this->lastUsedByName,
            ],
            'litter' => [
                'weight' => $this->litterWeight,
                'usedTimes' => $this->litterUsedTimes,
                'percent' => $this->litterPercent,
            ],
            'settings' => [
                'shareOpen' => $this->shareOpen,
                'typeCode' => $this->typeCode,
                'sandType' => $this->sandType,
                'manualLock' => $this->manualLock,
                'clickOkEnable' => $this->clickOkEnable,
                'lightMode' => $this->lightMode,
                'autoWork' => $this->autoWork,
                'fixedTimeClear' => $this->fixedTimeClear,
                'downpos' => $this->downpos,
                'deepRefresh' => $this->deepRefresh,
                'autoIntervalMin' => $this->autoIntervalMin,
                'stillTime' => $this->stillTime,
                'unit' => $this->unit,
                'language' => $this->language,
                'avoidRepeat' => $this->avoidRepeat,
                'underweight' => $this->underweight,
                'kitten' => $this->kitten,
                'sandSaving' => $this->sandSaving,
                'fixedTimeRefresh' => $this->fixedTimeRefresh,
                'stopTime' => $this->stopTime,
                'sandFullWeight' => $this->sandFullWeight,
                'disturbMode' => $this->disturbMode,
                'disturbMultiRange' => $this->disturbMultiRange,
                'lightMultiRange' => $this->lightMultiRange,
                'sandSetUseConfig' => $this->sandSetUseConfig,
                'lightest' => $this->lightest,
                'deepClean' => $this->deepClean,
                'removeSand' => $this->removeSand,
                'bury' => $this->bury,
                'petInTipLimit' => $this->petInTipLimit
            ]
        ];
    }

}
