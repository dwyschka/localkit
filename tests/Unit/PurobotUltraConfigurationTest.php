<?php

namespace Tests\Unit;

use App\DTOs\PetkitDTOInterface;
use App\DTOs\UserHomeModeDTO;
use App\Petkit\Devices\Concerns\DelayedCleaningOptions;
use App\Petkit\Devices\PurobotUltra\Configuration;
use App\Petkit\Devices\PurobotUltra\Device;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The T6's settings are not a design, they are a transcription: the device
 * reported its whole `app_conf` section and every key in it has to exist here
 * under exactly that name, because propertyChange() diffs the stored settings
 * and forwards the changed keys straight to the device. A renamed or dropped
 * key is a setting that silently stops working.
 *
 * Deliberately a plain PHPUnit TestCase: none of this needs the database, and
 * the Feature suite's app boot does not come up outside the container.
 */
class PurobotUltraConfigurationTest extends TestCase
{
    /** The 56 app_conf keys a real T6 reported on firmware 951. */
    private const APP_CONF = [
        'timestamp_enable', 'night', 'microphone', 'cameraLight', 'toiletLight',
        'userHomeMode', 'lightMode', 'lightMultiRange', 'lightAssist', 'toneMode',
        'toneMultiRange', 'manualLock', 'clickOkEnable', 'camera', 'cameraMultiRange',
        'distrubMultiRange', 'cameraRangeTable', 'schedule', 'moveDetection',
        'moveSensitivity', 'detectInterval', 'detectMultiRange', 'soundEnable',
        'systemSoundEnable', 'volume', 'selectedSound', 'upload', 'log_upload',
        'autoIntervalMin', 'autoWork', 'fixedTimeClear', 'avoidRepeat', 'underweight',
        'lightest', 'kitten', 'sandType', 'sandSetUseConfig', 'sandFullWeight',
        'stillTime', 'unit', 'disturbMode', 'softMode', 'bury', 'deepClean',
        'sandSaving', 'preLive', 'tumbling', 'wanderDetection', 'petDetection',
        'toiletDetection', 'spary_tip_en', 'bag_tip_en', 'phDetection', 'voice',
        'packageStandard', 'capacity',
    ];

    private function own(ReflectionClass $r): array
    {
        $own = [];
        foreach ($r->getProperties(\ReflectionProperty::IS_PUBLIC) as $p) {
            if ($p->getDeclaringClass()->getName() === $r->getName()) {
                $own[] = $p->getName();
            }
        }

        return $own;
    }

    public function test_every_app_conf_key_exists_as_a_property(): void
    {
        $own = $this->own(new ReflectionClass(Configuration::class));

        foreach (self::APP_CONF as $key) {
            $this->assertContains($key, $own, "app_conf key '$key' has no property");
        }
    }

    /**
     * The firmware's own spelling, kept on purpose. 'spary_tip_en' is
     * misspelled in the device and correcting it here would address a setting
     * that does not exist.
     */
    public function test_wire_keys_keep_the_firmwares_spelling(): void
    {
        $own = $this->own(new ReflectionClass(Configuration::class));

        $this->assertContains('spary_tip_en', $own);
        $this->assertNotContains('spray_tip_en', $own);

        // This device calls the OSD clock timestamp_enable; the T7 calls the
        // same thing timeDisplay, and mixing them up is a silent no-op.
        $this->assertContains('timestamp_enable', $own);
        $this->assertNotContains('timeDisplay', $own);
    }

    public function test_rules_defaults_and_casts_cover_every_property_exactly(): void
    {
        $r = new ReflectionClass(Configuration::class);
        $own = $this->own($r);
        $inst = $r->newInstanceWithoutConstructor();

        foreach (['rules', 'defaults', 'casts'] as $method) {
            $keys = array_keys($r->getMethod($method)->invoke($inst));

            // 'foo.*' validates the elements of $foo (sandFullWeight and
            // friends); it is a rule, not a key of its own.
            $keys = array_values(array_filter(
                $keys,
                fn (string $key) => !str_contains($key, '.') && !str_contains($key, '*')
            ));

            $this->assertSame([], array_values(array_diff($own, $keys)),
                "$method() is missing properties");
            $this->assertSame([], array_values(array_diff($keys, $own)),
                "$method() has entries without a property");
        }
    }

    /** Defaults are the values the real device reported, not invented ones. */
    public function test_defaults_match_the_device(): void
    {
        $r = new ReflectionClass(Configuration::class);
        $d = $r->getMethod('defaults')->invoke($r->newInstanceWithoutConstructor());

        $this->assertTrue($d['timestamp_enable']);
        $this->assertFalse($d['toiletLight']);
        $this->assertTrue($d['clickOkEnable']);
        $this->assertFalse($d['sandSaving']);
        $this->assertTrue($d['phDetection']);
        $this->assertTrue($d['wanderDetection']);
        $this->assertTrue($d['bag_tip_en']);
        $this->assertFalse($d['spary_tip_en']);
        $this->assertSame([6, 9, 10, 22], $d['packageStandard']);
        $this->assertSame([3500, 5800, 3000, 3500, 3500], $d['sandFullWeight']);
        $this->assertSame(['homeMode' => 0, 'mic' => -1, 'camera' => -1, 'ptz' => -1],
            $d['userHomeMode']);
    }

    /**
     * userHomeMode has to leave this process whole. JsonHelper's diff recurses,
     * so a plain array would hand propertyChange() something like
     * ['userHomeMode' => ['ptz' => 1]] - three members short - and nobody knows
     * what the device does with that. The PetkitDTOInterface branch in
     * propertyChange() is what prevents it, and it only fires for a DTO.
     */
    public function test_user_home_mode_goes_over_the_wire_whole(): void
    {
        $r = new ReflectionClass(Configuration::class);
        $type = $r->getProperty('userHomeMode')->getType();

        $this->assertSame(UserHomeModeDTO::class, $type?->getName(),
            'userHomeMode must be a DTO, or propertyChange() sends a partial object');

        $dtoClass = new ReflectionClass(UserHomeModeDTO::class);
        $dto = $dtoClass->newInstanceWithoutConstructor();
        foreach (['homeMode' => 1, 'mic' => 1, 'camera' => 0, 'ptz' => -1] as $k => $v) {
            $dtoClass->getProperty($k)->setValue($dto, $v);
        }

        $this->assertInstanceOf(PetkitDTOInterface::class, $dto);
        $this->assertSame(
            ['homeMode' => 1, 'mic' => 1, 'camera' => 0, 'ptz' => -1],
            $dto->toPetkitConfiguration(),
            'all four members, always'
        );
    }

    /**
     * The polarity is the opposite of the key names, which is the single most
     * likely thing to get re-broken by someone "tidying up" the labels: the
     * form must not offer a plain on/off for a value whose -1 means
     * "unconfigured", and the options have to say what the value does.
     */
    public function test_the_form_offers_all_three_states_with_honest_labels(): void
    {
        $ui = file_get_contents(
            dirname(__DIR__, 2) . '/app/Petkit/Devices/PurobotUltra/UI.php'
        );

        foreach (['homeMode', 'camera', 'mic', 'ptz'] as $member) {
            $this->assertStringContainsString(
                "Select::make('configuration.settings.userHomeMode.$member')",
                $ui,
                "$member needs a Select - a Toggle cannot express -1"
            );
        }

        // Every one of them offers the unconfigured state.
        $this->assertSame(4, substr_count($ui, '-1 => '), 'each member needs its -1 option');

        // And the labels say "off"/"muted"/"locked", not just the key name.
        $this->assertStringContainsString('Camera off while home', $ui);
        $this->assertStringContainsString('Muted while home', $ui);
        $this->assertStringContainsString('Motor locked while home', $ui);
    }

    /**
     * No consumables and no spray unit, so none of the T7's cartridge/liner
     * properties may have come along with the copy.
     */
    public function test_the_t7s_own_hardware_did_not_come_along(): void
    {
        $own = $this->own(new ReflectionClass(Configuration::class));

        foreach (['n60Durability', 'n60NextChange', 'cardboardDurability',
                  'cardboardNextChange', 'autoSpray', 'deepSpray', 'urine',
                  'occult', 'microlight', 'downpos', 'petSensitivity',
                  'softModeClean', 'toiletLightAssist', 'wifiLightAssist'] as $key) {
            $this->assertNotContains($key, $own, "T7-only property '$key' leaked in");
        }
    }

    /**
     * Only the work modes two independent litter boxes agree on are offered.
     * ctrl_t6 passes the start number straight through to the HMI without
     * interpreting it, so this device's extra cycles (dump, smooth, melt,
     * correct, package) have no number that can be read out of the firmware -
     * and a guessed number moves a motor.
     */
    public function test_only_evidenced_actions_are_offered(): void
    {
        $r = new ReflectionClass(Device::class);
        $actions = $r->getProperty('actions')->getDefaultValue();

        $this->assertContains('start_clean', $actions);
        $this->assertContains('deodorize', $actions);
        $this->assertContains('start_lightning', $actions);

        $this->assertNotContains('reset_n60', $actions);
        $this->assertNotContains('reset_cardboard', $actions);
    }

    public function test_device_name(): void
    {
        $this->assertSame('Purobot Ultra', Device::deviceName());
    }

    /**
     * The T6 has no snapshot capture: no TAKE_SNAPSHOT action, no
     * `action/start` case, no Image entity and no Snapshot implementation.
     * The `lastSnapshot` property stays because HasStateFragments declares
     * its rule/default/cast, but it must not be published.
     */
    public function test_the_device_captures_no_snapshots(): void
    {
        $r = new ReflectionClass(Device::class);

        $this->assertNotContains(
            'take_snapshot',
            $r->getProperty('actions')->getDefaultValue()
        );

        $this->assertFalse($r->hasMethod('takeSnapshot'));

        $this->assertNotContains(
            'App\\Homeassistant\\Interfaces\\Snapshot',
            $r->getInterfaceNames()
        );

        $snapshotAttributes = array_filter(
            (new ReflectionClass(Configuration::class))->getProperty('lastSnapshot')->getAttributes(),
            fn ($a) => is_a($a->getName(), \App\Homeassistant\BaseEntity::class, true)
        );

        $this->assertSame([], array_values($snapshotAttributes),
            'lastSnapshot must not be published as a Home Assistant entity');
    }

    /**
     * The Delayed Cleaning list lives in DelayedCleaningOptions now, so the
     * form reads it instead of carrying its own copy. #89 added the shorter
     * intervals; they have to survive in the shared definition.
     */
    public function test_delayed_cleaning_ui_options_include_short_intervals(): void
    {
        $ui = file_get_contents(
            dirname(__DIR__, 2) . '/app/Petkit/Devices/PurobotUltra/UI.php'
        );

        $this->assertStringContainsString(
            "->options(DelayedCleaningOptions::options())",
            $ui,
            'the Delayed Cleaning Select has to read the shared definition'
        );

        $options = DelayedCleaningOptions::options();

        foreach ([0, 30, 60, 300, 600, 900, 1200, 1800, 2400, 3000, 3600] as $seconds) {
            $this->assertArrayHasKey(
                $seconds,
                $options,
                "Delayed Cleaning is missing $seconds seconds"
            );
        }
    }
}
