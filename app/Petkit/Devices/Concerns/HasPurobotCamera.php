<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Attributes\SettingSwitch;
use App\Homeassistant\BinarySensor;
use App\Homeassistant\Number;

/**
 * The camera and detection settings the two Purobot litter boxes share.
 *
 * PurobotCrystal (T7) and PurobotUltra (T6) publish these ten entities with
 * identical definitions: the camera switch and its light, the light assist,
 * pet/move detection and their sensitivities, tumbling, toilet detection and
 * the "light" state indicator.
 *
 * Deliberately not every setting the two share. `softMode` is called "Loose
 * Stool Recognition" on the T7 and "Loose Stool Mode" on the T6 and
 * `manualLock`/`moveDetection` sit under different section comments; those
 * stay in the classes so no device's entity is renamed or regrouped by a
 * refactor. `night`/`microphone` are in HasCameraEntities because the fountains
 * share them too.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasPurobotCamera
{
    #[SettingSwitch(
        technicalName: 'camera',
        name: 'Camera Switch',
        icon: 'mdi:camera',
        valueTemplate: '{{ value_json.settings.camera }}',
        commandTemplate: '{"camera":{{ value }}}'
    )]
    public bool $camera;

    #[SettingSwitch(
        technicalName: 'camera_light',
        name: 'Camera Light',
        icon: 'mdi:track-light',
        valueTemplate: '{{ value_json.settings.cameraLight }}',
        commandTemplate: '{"cameraLight":{{ value }}}'
    )]
    public bool $cameraLight;

    #[SettingSwitch(
        technicalName: 'light_assist',
        name: 'Light Assist for Cleaning',
        icon: 'mdi:lightbulb-auto',
        valueTemplate: '{{ value_json.settings.lightAssist }}',
        commandTemplate: '{"lightAssist":{{ value }}}'
    )]
    public bool $lightAssist;

    #[SettingSwitch(
        technicalName: 'pet_detection',
        name: 'Pet Appearance Detection',
        icon: 'mdi:cat',
        valueTemplate: '{{ value_json.settings.petDetection }}',
        commandTemplate: '{"petDetection":{{ value }}}'
    )]
    public bool $petDetection;

    #[SettingSwitch(
        technicalName: 'tumbling',
        name: 'Tumbling',
        icon: 'mdi:rotate-3d-variant',
        valueTemplate: '{{ value_json.settings.tumbling }}',
        commandTemplate: '{"tumbling":{{ value }}}'
    )]
    public bool $tumbling;

    // Toilet / spray (deodorant) settings
    #[SettingSwitch(
        technicalName: 'toilet_detection',
        name: 'Toilet Video Recording',
        icon: 'mdi:toilet',
        valueTemplate: '{{ value_json.settings.toiletDetection }}',
        commandTemplate: '{"toiletDetection":{{ value }}}'
    )]
    public bool $toiletDetection;

    #[Number(
        technicalName: 'move_sensitivity',
        name: 'Move Sensitivity',
        commandTopic: 'setting/set',
        icon: 'mdi:speaker',
        valueTemplate: '{{ value_json.settings.moveSensitivity }}',
        commandTemplate: '{"moveSensitivity":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 9,
        step: 1
    )]
    public int $moveSensitivity;

    #[Number(
        technicalName: 'detect_interval',
        name: 'Detection Interval',
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        unitOfMeasurement: 's',
        valueTemplate: '{{ value_json.settings.detectInterval }}',
        commandTemplate: '{"detectInterval":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 300,
        step: 1
    )]
    public int $detectInterval;

    #[BinarySensor(
        technicalName: 'lightning',
        name: 'Light',
        icon: 'mdi:lightbulb',
        deviceClass: 'light',
        valueTemplate: '{{ value_json.states.lightning }}',
        entityCategory: 'diagnostic',
        payloadOn: '1',
        payloadOff: '0'
    )]
    public bool $lightning;
}
