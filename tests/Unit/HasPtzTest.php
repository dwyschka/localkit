<?php

namespace Tests\Unit;

use App\Petkit\Devices\EversweetUltra\Configuration as EversweetUltra;
use App\Petkit\Devices\PurobotCrystal\Configuration as PurobotCrystal;
use App\Petkit\Devices\PurobotUltra\Configuration as PurobotUltra;
use App\Petkit\Devices\YumshareDual2\Configuration as YumshareDual2;
use App\Petkit\Devices\YumshareSolo\Configuration as YumshareSolo;
use App\Petkit\Interfaces\HasCamera;
use App\Petkit\Interfaces\HasPtz;
use PHPUnit\Framework\TestCase;

/**
 * The pan controls render for every configuration that implements HasPtz, and
 * pressing one sends a motor command - so the interface must sit only on
 * devices that actually have a motor. The T5 carries dead PTZ code in its
 * firmware but no motor; only the T6 has one.
 */
class HasPtzTest extends TestCase
{
    public function test_only_the_purobot_ultra_can_pan(): void
    {
        $this->assertTrue(is_subclass_of(PurobotUltra::class, HasPtz::class));

        foreach ([PurobotCrystal::class, EversweetUltra::class, YumshareSolo::class, YumshareDual2::class] as $class) {
            $this->assertFalse(is_subclass_of($class, HasPtz::class), $class . ' has no pan motor');
        }
    }

    public function test_a_pannable_device_is_a_camera(): void
    {
        $this->assertTrue(is_subclass_of(HasPtz::class, HasCamera::class));
    }
}
