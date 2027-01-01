<?php

namespace App\Petkit\Devices\YumshareSolo2;

use App\DTOs\DeviceConfigurationDTO;
use App\DTOs\MultiRangeDTO;
use App\DTOs\RangeDTO;
use App\Homeassistant\BinarySensor;
use App\Homeassistant\Button;
use App\Homeassistant\Attributes\SettingSwitch;
use App\Homeassistant\Interfaces\Video;
use App\Homeassistant\Number;
use App\Homeassistant\Select;
use App\Homeassistant\Sensor;
use App\Models\BluetoothDevice;
use App\Models\Device;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use App\Petkit\Interfaces\HasCamera;
use App\Petkit\Interfaces\HasSpeaker;
use WendellAdriel\ValidatedDTO\Casting\ArrayCast;
use WendellAdriel\ValidatedDTO\Casting\BooleanCast;
use WendellAdriel\ValidatedDTO\Casting\DTOCast;
use WendellAdriel\ValidatedDTO\Casting\IntegerCast;
use WendellAdriel\ValidatedDTO\Casting\StringCast;
use App\Petkit\Devices\Concerns\HasCameraEntities;
use App\Petkit\Devices\Concerns\HasCameraStream;
use App\Petkit\Devices\Concerns\HasIpAddress;
use App\Petkit\Devices\Concerns\HasStateFragments;
use App\Petkit\Devices\Concerns\HasFeedersDesiccant;
use App\Petkit\Devices\Concerns\HasDeviceStatus;

class Configuration extends DeviceConfigurationDTO implements ConfigurationInterface, Video, HasCamera, HasSpeaker
{
    use HasCameraStream;
    use HasIpAddress;
    use HasStateFragments;
    use HasDeviceStatus;

    use HasFeedersDesiccant;

    use HasCameraEntities;

    // Basic settings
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

    #[Select(
        technicalName: 'amount',
        name: 'Feed Amount',
        options: ['10', '15', '20', '25', '30', '35', '40', '45', '50'],
        commandTopic: 'setting/set',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.settings.amount }}',
        commandTemplate: '{"amount": {{value}}}',
        entityCategory: 'config'
    )]
    public int $amount;

    public array $schedule;

    // States
    // Internal only - not published to Home Assistant itself. This device
    // has no weight sensor or pet_discern topic, so nothing currently
    // resolves a real pet_id here; stays null until it does.
    public ?int $lastUsedByPetId;
    public bool $door;

    #[Sensor(
        technicalName: 'bowl',
        name: 'Bowl',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.states.bowl }}',
        entityCategory: 'diagnostic'
    )]
    public int $bowl;

    #[BinarySensor(
        technicalName: 'infrared',
        name: 'Infrared',
        valueTemplate: '{{ value_json.states.infrared ? "on": "off" }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $infrared;

    // Switches
    #[SettingSwitch(
        technicalName: 'food_warn',
        name: 'Refill alarm',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.foodWarn }}',
        commandTemplate: '{"foodWarn":{{ value }}}'
    )]
    public bool $foodWarn;

    public RangeDTO $foodWarnRange;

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
        icon: 'mdi:lightbulb',
        valueTemplate: '{{ value_json.settings.lightMode }}',
        commandTemplate: '{"lightMode":{{ value }}}'
    )]
    public bool $lightMode;

    public MultiRangeDTO $lightMultiRange;

    // Gen2 (AX620Q) exposes real configurable camera/detection ranges and
    // the raw range table the app uses for per-weekday camera work time.
    public array $cameraMultiRange;
    public array $cameraRangeTable;
    public array $cameraMultiNew;

    #[SettingSwitch(
        technicalName: 'multi_config',
        name: 'Multi Config',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.multiConfig }}',
        commandTemplate: '{"multiConfig":{{ value }}}'
    )]
    public bool $multiConfig;

    #[SettingSwitch(
        technicalName: 'share_open',
        name: 'Share Open',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.shareOpen }}',
        commandTemplate: '{"shareOpen":{{ value }}}'
    )]
    public bool $shareOpen;

    // Camera settings
    #[SettingSwitch(
        technicalName: 'camera',
        name: 'Camera Switch',
        icon: 'mdi:camera',
        valueTemplate: '{{ value_json.settings.camera }}',
        commandTemplate: '{"camera":{{ value }}}'
    )]
    public bool $camera;
    #[SettingSwitch(
        technicalName: 'time_display',
        name: 'Timestamp Display',
        icon: 'mdi:toggle-switch',
        valueTemplate: '{{ value_json.settings.timeDisplay }}',
        commandTemplate: '{"timeDisplay":{{ value }}}'
    )]
    public bool $timeDisplay;

    #[SettingSwitch(
        technicalName: 'eat_video',
        name: 'YUMSHARE Video/Photo Upload',
        icon: 'mdi:cloud-upload',
        valueTemplate: '{{ value_json.settings.eatVideo }}',
        commandTemplate: '{"eatVideo":{{ value }}}'
    )]
    public bool $eatVideo;

    // Detection settings
    #[SettingSwitch(
        technicalName: 'move_detection',
        name: 'Move Detection',
        icon: 'mdi:eye-arrow-left-outline',
        valueTemplate: '{{ value_json.settings.moveDetection }}',
        commandTemplate: '{"moveDetection":{{ value }}}'
    )]
    public bool $moveDetection;

    #[SettingSwitch(
        technicalName: 'move_tracking',
        name: 'Move Tracking',
        icon: 'mdi:eye-tracker',
        valueTemplate: '{{ value_json.settings.moveTracking }}',
        commandTemplate: '{"moveTracking":{{ value }}}'
    )]
    public bool $moveTracking;

    #[Number(
        technicalName: 'move_sensitivity',
        name: 'Move Sensitivity',
        commandTopic: 'setting/set',
        icon: 'mdi:speaker',
        valueTemplate: '{{ value_json.settings.moveSensitivity }}',
        commandTemplate: '{"moveSensitivity":{{ value }}}',
        entityCategory: 'config',
        min: 1,
        max: 9,
        step: 1
    )]
    public int $moveSensitivity;

    #[SettingSwitch(
        technicalName: 'pet_detection',
        name: 'Pet Visit Detection',
        icon: 'mdi:cat',
        valueTemplate: '{{ value_json.settings.petDetection }}',
        commandTemplate: '{"petDetection":{{ value }}}'
    )]
    public bool $petDetection;

    #[SettingSwitch(
        technicalName: 'pet_tracking',
        name: 'Pet Tracking',
        icon: 'mdi:cat',
        valueTemplate: '{{ value_json.settings.petTracking }}',
        commandTemplate: '{"petTracking":{{ value }}}'
    )]
    public bool $petTracking;

    #[Number(
        technicalName: 'pet_sensitivity',
        name: 'Pet Visit Sensitivity',
        commandTopic: 'setting/set',
        icon: 'mdi:speaker',
        valueTemplate: '{{ value_json.settings.petSensitivity }}',
        commandTemplate: '{"petSensitivity":{{ value }}}',
        entityCategory: 'config',
        min: 1,
        max: 9,
        step: 1
    )]
    public int $petSensitivity;

    #[SettingSwitch(
        technicalName: 'eat_detection',
        name: 'Pet Eat Detection',
        icon: 'mdi:bowl',
        valueTemplate: '{{ value_json.settings.eatDetection }}',
        commandTemplate: '{"eatDetection":{{ value }}}'
    )]
    public bool $eatDetection;

    #[Number(
        technicalName: 'eat_sensitivity',
        name: 'Pet Eat Sensitivity',
        commandTopic: 'setting/set',
        icon: 'mdi:speaker',
        valueTemplate: '{{ value_json.settings.eatSensitivity }}',
        commandTemplate: '{"eatSensitivity":{{ value }}}',
        entityCategory: 'config',
        min: 1,
        max: 9,
        step: 1
    )]
    public int $eatSensitivity;

    #[Sensor(
        technicalName: 'detect_interval',
        name: 'Detection Interval',
        icon: 'mdi:timer-outline',
        unitOfMeasurement: 's',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.detectInterval }}'
    )]
    public int $detectInterval;

    public array $detectMultiRange;

    #[Number(
        technicalName: 'tracker_limit',
        name: 'Tracker Limit',
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.trackerLimit }}',
        commandTemplate: '{"trackerLimit":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 10000,
        step: 1
    )]
    public int $trackerLimit;

    #[Number(
        technicalName: 'tracker_interval',
        name: 'Tracker Interval',
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.trackerInterval }}',
        commandTemplate: '{"trackerInterval":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 3600,
        step: 1
    )]
    public int $trackerInterval;

    // Sound settings
    #[SettingSwitch(
        technicalName: 'tone_mode',
        name: 'Do Not Disturb',
        icon: 'mdi:volume-off',
        valueTemplate: '{{ value_json.settings.toneMode }}',
        commandTemplate: '{"toneMode":{{ value }}}'
    )]
    public bool $toneMode;

    public MultiRangeDTO $toneMultiRange;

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

    #[SettingSwitch(
        technicalName: 'feed_sound',
        name: 'Feed Completion Sound',
        icon: 'mdi:volume-high',
        valueTemplate: '{{ value_json.settings.feedSound }}',
        commandTemplate: '{"feedSound":{{ value }}}'
    )]
    public bool $feedSound;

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

    // AI and other settings
    #[Sensor(
        technicalName: 'num_limit',
        name: 'Num Limit',
        icon: 'mdi:information-outline',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.numLimit }}'
    )]
    public int $numLimit;

    #[Sensor(
        technicalName: 'surplus_control',
        name: 'Surplus Food Control',
        icon: 'mdi:food-off',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.surplusControl }}'
    )]
    public int $surplusControl;

    #[Sensor(
        technicalName: 'surplus_standard',
        name: 'Surplus Food Standard',
        icon: 'mdi:food-off',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.surplusStandard }}'
    )]
    public int $surplusStandard;

    #[SettingSwitch(
        technicalName: 'smart_frame',
        name: 'Pet Tracking',
        icon: 'mdi:border',
        valueTemplate: '{{ value_json.settings.smartFrame }}',
        commandTemplate: '{"smartFrame":{{ value }}}'
    )]
    public bool $smartFrame;

    #[SettingSwitch(
        technicalName: 'vomit_detection',
        name: 'Vomit Detection',
        icon: 'mdi:emoticon-sick-outline',
        valueTemplate: '{{ value_json.settings.vomitDetection }}',
        commandTemplate: '{"vomitDetection":{{ value }}}'
    )]
    public bool $vomitDetection;

    #[SettingSwitch(
        technicalName: 'lapse_video',
        name: 'Time Lapse Video',
        icon: 'mdi:timelapse',
        valueTemplate: '{{ value_json.settings.lapseVideo }}',
        commandTemplate: '{"lapseVideo":{{ value }}}'
    )]
    public bool $lapseVideo;

    #[Number(
        technicalName: 'lapse_time',
        name: 'Time Lapse Interval',
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.lapseTime }}',
        commandTemplate: '{"lapseTime":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 1440,
        step: 1
    )]
    public int $lapseTime;

    #[Number(
        technicalName: 'lapse_end',
        name: 'Time Lapse End',
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.lapseEnd }}',
        commandTemplate: '{"lapseEnd":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 1440,
        step: 1
    )]
    public int $lapseEnd;

    #[Sensor(
        technicalName: 'model_code',
        name: 'Model Code',
        icon: 'mdi:identifier',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.modelCode }}'
    )]
    public int $modelCode;

    #[BinarySensor(
        technicalName: 'upload',
        name: 'Cloud Upload',
        icon: 'mdi:cloud-upload',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.upload }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $upload;

    #[Sensor(
        technicalName: 'service_status',
        name: 'Service Status',
        icon: 'mdi:information-outline',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.serviceStatus }}'
    )]
    public int $serviceStatus;

    #[BinarySensor(
        technicalName: 'feed_picture',
        name: 'Feeding Photo',
        icon: 'mdi:camera',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.feedPicture }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $feedPicture;

    public array $attire;

    #[BinarySensor(
        technicalName: 'auto_upgrade',
        name: 'Auto Upgrade',
        icon: 'mdi:cloud-download',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.autoUpgrade }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $autoUpgrade;

    public array $capacity;

    #[Sensor(
        technicalName: 'type_code',
        name: 'Type Code',
        icon: 'mdi:identifier',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.typeCode }}'
    )]
    public int $typeCode;

    #[Sensor(
        technicalName: 'hertz',
        name: 'Hertz',
        icon: 'mdi:repeat',
        valueTemplate: '{{ value_json.settings.hertz }}',
        entityCategory: 'diagnostic'
    )]
    public int $hertz;

    // Buttons
    protected function rules(): array
    {
        return [
            ...$this->stateRules(),

            'factor' => ['integer', 'min:0', 'max:100'],
            'amount' => ['integer', 'in:10,15,20,25,30,35,40,45,50'],
            'schedule' => ['array'],


            'desiccantDurability' => ['integer', 'min:0', 'max:90'],
            'desiccantNextChange' => [ 'integer', 'min:0'],

            'door' => ['bool'],
            'bowl' => ['integer'],
            'infrared' => ['bool'],

            // Settings
            'foodWarn' => ['bool'],
            'foodWarnRange' => [],
            'manualLock' => ['bool'],
            'lightMode' => ['bool'],
            'lightMultiRange' => [],
            'cameraMultiRange' => ['array'],
            'cameraRangeTable' => ['array'],
            'cameraMultiNew' => ['array'],
            'multiConfig' => ['bool'],
            'shareOpen' => ['bool'],

            // Camera
            'camera' => ['bool'],
            'microphone' => ['bool'],
            'night' => ['bool'],
            'timeDisplay' => ['bool'],
            'eatVideo' => ['bool'],

            // Detection
            'moveDetection' => ['bool'],
            'moveTracking' => ['bool'],
            'moveSensitivity' => ['integer', 'min:1', 'max:9'],
            'petDetection' => ['bool'],
            'petTracking' => ['bool'],
            'petSensitivity' => ['integer', 'min:1', 'max:9'],
            'eatDetection' => ['bool'],
            'eatSensitivity' => ['integer', 'min:1', 'max:9'],
            'detectInterval' => ['integer', 'min:0'],
            'detectMultiRange' => ['array'],
            'trackerLimit' => ['integer', 'min:0'],
            'trackerInterval' => ['integer', 'min:0'],

            // Sound
            'toneMode' => ['bool'],
            'toneMultiRange' => [],
            'soundEnable' => ['bool'],
            'systemSoundEnable' => ['bool'],
            'feedSound' => ['bool'],
            'volume' => ['integer', 'min:0', 'max:9'],
            'selectedSound' => ['integer'],

            // AI and other
            'numLimit' => ['integer'],
            'surplusControl' => ['integer'],
            'surplusStandard' => ['integer'],
            'smartFrame' => ['bool'],
            'vomitDetection' => ['bool'],
            'lapseVideo' => ['bool'],
            'lapseTime' => ['integer', 'min:0'],
            'lapseEnd' => ['integer', 'min:0'],
            'upload' => ['bool'],
            'serviceStatus' => ['integer'],
            'feedPicture' => ['bool'],
            'attire' => ['array'],
            'autoUpgrade' => ['bool'],
            'capacity' => ['array'],
            'typeCode' => ['integer'],
            'modelCode' => ['integer'],
            'hertz' => ['integer', 'min:50', 'max:60'],
        ];
    }

    protected function defaults(): array
    {
        return [
            ...$this->stateDefaults(),

            'factor' => 10,
            'amount' => 10,
            'schedule' => [],

            'desiccantDurability' => 30,
            'desiccantNextChange' => 0,

            'door' => false,
            'bowl' => -1,
            'infrared' => false,

            // Settings
            'foodWarn' => false,
            'foodWarnRange' => ['from' => 480, 'till' => 1200],
            'manualLock' => false,
            'lightMode' => false,
            'lightMultiRange' => [
                'name' => 'lightMultiRange',
                'ranges' => [['from' => 0, 'till' => 1440]],
            ],
            'cameraMultiRange' => [[0, 1440]],
            'cameraRangeTable' => $this->defaultRangeTable(),
            'cameraMultiNew' => [[
                'enable' => 1,
                'rpt' => '1,2,3,4,5,6,7',
                'time' => [[0, 1440]],
            ]],
            'multiConfig' => true,
            'shareOpen' => false,

            // Camera
            'camera' => true,
            'microphone' => true,
            'night' => true,
            'timeDisplay' => true,
            'eatVideo' => false,

            // Detection
            'moveDetection' => true,
            'moveTracking' => true,
            'moveSensitivity' => 1,
            'petDetection' => true,
            'petTracking' => true,
            'petSensitivity' => 3,
            'eatDetection' => true,
            'eatSensitivity' => 3,
            'detectInterval' => 0,
            'detectMultiRange' => [[0, 1440]],
            'trackerLimit' => 0,
            'trackerInterval' => 0,

            // Sound
            'toneMode' => false,
            'toneMultiRange' => [
                'name' => 'toneMultiRange',
                'ranges' => [['from' => 0, 'till' => 1440]],
            ],
            'soundEnable' => false,
            'systemSoundEnable' => false,
            'feedSound' => true,
            'volume' => 4,
            'selectedSound' => -1,

            // AI and other
            'numLimit' => 5,
            'surplusControl' => 60,
            'surplusStandard' => 2,
            'smartFrame' => true,
            'vomitDetection' => false,
            'lapseVideo' => false,
            'lapseTime' => 0,
            'lapseEnd' => 0,
            'upload' => false,
            'serviceStatus' => 2,
            'feedPicture' => false,
            'attire' => [
                'id' => -1,
                'binFile' => '',
                'binEncrypt' => '',
                'indate' => 4102415999,
                'binFile2' => '',
                'binEncrypt2' => ''
            ],
            'autoUpgrade' => false,
            'capacity' => [
                ['name' => 'fullVideo'],
                ['name' => 'eventImage'],
                ['name' => 'highLight'],
                ['name' => 'dynamicVideo']
            ],
            'typeCode' => 1,
            'modelCode' => 1,
            'hertz' => 50,
        ];
    }

    protected function casts(): array
    {
        return [
            ...$this->stateCasts(),

            // Basic types
            'factor' => new IntegerCast(),
            'amount' => new IntegerCast(),
            'schedule' => new ArrayCast(),

            'door' => new BooleanCast(),
            'bowl' => new IntegerCast(),
            'infrared' => new BooleanCast(),

            // Settings
            'foodWarn' => new BooleanCast(),
            'foodWarnRange' => new DTOCast(RangeDTO::class),
            'manualLock' => new BooleanCast(),
            'lightMode' => new BooleanCast(),
            'lightMultiRange' => new DTOCast(MultiRangeDTO::class),
            'cameraMultiRange' => new ArrayCast(),
            'cameraRangeTable' => new ArrayCast(),
            'cameraMultiNew' => new ArrayCast(),
            'multiConfig' => new BooleanCast(),
            'shareOpen' => new BooleanCast(),

            // Camera
            'camera' => new BooleanCast(),
            'microphone' => new BooleanCast(),
            'night' => new BooleanCast(),
            'timeDisplay' => new BooleanCast(),
            'eatVideo' => new BooleanCast(),

            // Detection
            'moveDetection' => new BooleanCast(),
            'moveTracking' => new BooleanCast(),
            'moveSensitivity' => new IntegerCast(),
            'petDetection' => new BooleanCast(),
            'petTracking' => new BooleanCast(),
            'petSensitivity' => new IntegerCast(),
            'eatDetection' => new BooleanCast(),
            'eatSensitivity' => new IntegerCast(),
            'detectInterval' => new IntegerCast(),
            'detectMultiRange' => new ArrayCast(),
            'trackerLimit' => new IntegerCast(),
            'trackerInterval' => new IntegerCast(),

            // Sound
            'toneMode' => new BooleanCast(),
            'toneMultiRange' => new DTOCast(MultiRangeDTO::class),
            'soundEnable' => new BooleanCast(),
            'systemSoundEnable' => new BooleanCast(),
            'feedSound' => new BooleanCast(),
            'volume' => new IntegerCast(),
            'selectedSound' => new IntegerCast(),

            // AI and other
            'numLimit' => new IntegerCast(),
            'surplusControl' => new IntegerCast(),
            'surplusStandard' => new IntegerCast(),
            'smartFrame' => new BooleanCast(),
            'vomitDetection' => new BooleanCast(),
            'lapseVideo' => new BooleanCast(),
            'lapseTime' => new IntegerCast(),
            'lapseEnd' => new IntegerCast(),
            'upload' => new BooleanCast(),
            'serviceStatus' => new IntegerCast(),
            'feedPicture' => new BooleanCast(),
            'attire' => new ArrayCast(),
            'autoUpgrade' => new BooleanCast(),
            'capacity' => new ArrayCast(),
            'typeCode' => new IntegerCast(),
            'modelCode' => new IntegerCast(),
            'hertz' => new IntegerCast(),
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
        $data['workingState'] = $device->working_state ?? null;
        $data['error'] = $device->error ?? null;

        if (isset($config['states'])) {
            $states = $config['states'];
            $data['ipAddress'] = $states['ipAddress'] ?? null;
            $data['lastUsedByPetId'] = $states['lastUsedByPetId'] ?? null;
            $data['lastUsedByName'] = $states['lastUsedByName'] ?? null;
            $data['door'] = $states['door'] ?? null;
            $data['bowl'] = $states['bowl'] ?? null;
            $data['infrared'] = $states['infrared'] ?? null;
            $data['stream'] = $states['stream'] ?? null;
        }

        // Load settings
        if (isset($config['settings'])) {
            $settings = $config['settings'];

            $data['shareOpen'] = $settings['shareOpen'] ?? null;
            $data['factor'] = $settings['factor'] ?? null;
            $data['amount'] = $settings['amount'] ?? null;
            $data['multiConfig'] = $settings['multiConfig'] ?? null;
            $data['lightMode'] = $settings['lightMode'] ?? null;
            $data['lightMultiRange'] = $settings['lightMultiRange'] ?? null;
            $data['cameraMultiRange'] = $settings['cameraMultiRange'] ?? null;
            $data['cameraRangeTable'] = $settings['cameraRangeTable'] ?? null;
            $data['cameraMultiNew'] = $settings['cameraMultiNew'] ?? null;
            $data['manualLock'] = $settings['manualLock'] ?? null;
            $data['foodWarnRange'] = $settings['foodWarnRange'] ?? null;
            $data['foodWarn'] = $settings['foodWarn'] ?? null;
            $data['typeCode'] = $settings['typeCode'] ?? null;
            $data['modelCode'] = $settings['modelCode'] ?? null;
            $data['autoUpgrade'] = $settings['autoUpgrade'] ?? null;
            $data['hertz'] = $settings['hertz'] ?? null;

            // Camera settings
            $data['camera'] = $settings['camera'] ?? null;
            $data['microphone'] = $settings['microphone'] ?? null;
            $data['night'] = $settings['night'] ?? null;
            $data['timeDisplay'] = $settings['timeDisplay'] ?? null;
            $data['eatVideo'] = $settings['eatVideo'] ?? null;

            // Detection settings
            $data['moveDetection'] = $settings['moveDetection'] ?? null;
            $data['moveTracking'] = $settings['moveTracking'] ?? null;
            $data['moveSensitivity'] = $settings['moveSensitivity'] ?? null;
            $data['petDetection'] = $settings['petDetection'] ?? null;
            $data['petTracking'] = $settings['petTracking'] ?? null;
            $data['petSensitivity'] = $settings['petSensitivity'] ?? null;
            $data['eatDetection'] = $settings['eatDetection'] ?? null;
            $data['eatSensitivity'] = $settings['eatSensitivity'] ?? null;
            $data['detectInterval'] = $settings['detectInterval'] ?? null;
            $data['detectMultiRange'] = $settings['detectMultiRange'] ?? null;
            $data['trackerLimit'] = $settings['trackerLimit'] ?? null;
            $data['trackerInterval'] = $settings['trackerInterval'] ?? null;

            // Sound settings
            $data['toneMode'] = $settings['toneMode'] ?? null;
            $data['toneMultiRange'] = $settings['toneMultiRange'] ?? null;
            $data['soundEnable'] = $settings['soundEnable'] ?? null;
            $data['systemSoundEnable'] = $settings['systemSoundEnable'] ?? null;
            $data['feedSound'] = $settings['feedSound'] ?? null;
            $data['volume'] = $settings['volume'] ?? null;
            $data['selectedSound'] = $settings['selectedSound'] ?? null;

            // AI and other settings
            $data['numLimit'] = $settings['numLimit'] ?? null;
            $data['surplusControl'] = $settings['surplusControl'] ?? null;
            $data['surplusStandard'] = $settings['surplusStandard'] ?? null;
            $data['smartFrame'] = $settings['smartFrame'] ?? null;
            $data['vomitDetection'] = $settings['vomitDetection'] ?? null;
            $data['lapseVideo'] = $settings['lapseVideo'] ?? null;
            $data['lapseTime'] = $settings['lapseTime'] ?? null;
            $data['lapseEnd'] = $settings['lapseEnd'] ?? null;
            $data['upload'] = $settings['upload'] ?? null;
            $data['attire'] = $settings['attire'] ?? null;
            $data['feedPicture'] = $settings['feedPicture'] ?? null;
            $data['serviceStatus'] = $settings['serviceStatus'] ?? null;
        }

        // Load schedule and capacity
        $data['schedule'] = $config['schedule'] ?? null;
        $data['capacity'] = $config['capacity'] ?? null;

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
                'door' => $this->door,
                'bowl' => $this->bowl,
                'stream' => $this->streamUrl(),
                'infrared' => $this->infrared,
            ],
            'settings' => [
                'shareOpen' => $this->shareOpen,
                'factor' => $this->factor,
                'amount' => $this->amount,
                'multiConfig' => $this->multiConfig,
                'lightMode' => $this->lightMode,
                'lightMultiRange' => $this->lightMultiRange->toArray(),
                'cameraMultiRange' => $this->cameraMultiRange,
                'cameraRangeTable' => $this->cameraRangeTable,
                'cameraMultiNew' => $this->cameraMultiNew,
                'manualLock' => $this->manualLock,
                'foodWarnRange' => $this->foodWarnRange->toArray(),
                'foodWarn' => $this->foodWarn,
                'typeCode' => $this->typeCode,
                'modelCode' => $this->modelCode,
                'autoUpgrade' => $this->autoUpgrade,
                'hertz' => $this->hertz,

                // Camera settings
                'camera' => $this->camera,
                'microphone' => $this->microphone,
                'night' => $this->night,
                'timeDisplay' => $this->timeDisplay,
                'eatVideo' => $this->eatVideo,

                // Detection settings
                'moveDetection' => $this->moveDetection,
                'moveTracking' => $this->moveTracking,
                'moveSensitivity' => $this->moveSensitivity,
                'petDetection' => $this->petDetection,
                'petTracking' => $this->petTracking,
                'petSensitivity' => $this->petSensitivity,
                'eatDetection' => $this->eatDetection,
                'eatSensitivity' => $this->eatSensitivity,
                'detectInterval' => $this->detectInterval,
                'detectMultiRange' => $this->detectMultiRange,
                'trackerLimit' => $this->trackerLimit,
                'trackerInterval' => $this->trackerInterval,

                // Sound settings
                'toneMode' => $this->toneMode,
                'toneMultiRange' => $this->toneMultiRange->toArray(),
                'soundEnable' => $this->soundEnable,
                'systemSoundEnable' => $this->systemSoundEnable,
                'feedSound' => $this->feedSound,
                'volume' => $this->volume,
                'selectedSound' => $this->selectedSound,

                // AI and other settings
                'numLimit' => $this->numLimit,
                'surplusControl' => $this->surplusControl,
                'surplusStandard' => $this->surplusStandard,
                'smartFrame' => $this->smartFrame,
                'vomitDetection' => $this->vomitDetection,
                'lapseVideo' => $this->lapseVideo,
                'lapseTime' => $this->lapseTime,
                'lapseEnd' => $this->lapseEnd,
                'upload' => $this->upload,
                'attire' => $this->attire,
                'feedPicture' => $this->feedPicture,
                'serviceStatus' => $this->serviceStatus,
            ],
            'schedule' => $this->schedule,
            'capacity' => $this->capacity,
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

    private function defaultRangeTable(): array
    {
        return array_map(fn (int $wday) => ['wday' => $wday, 'rangeSub' => [0]], range(0, 6));
    }
}
