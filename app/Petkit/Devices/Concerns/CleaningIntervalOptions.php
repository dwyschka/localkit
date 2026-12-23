<?php

namespace App\Petkit\Devices\Concerns;

/**
 * The intervals the self-cleaning litter boxes' "Time Interval Of Each
 * Cleaning" (`autoIntervalMin`) select accepts.
 *
 * This is deliberately not DelayedCleaningOptions. That list is the
 * delayed-cleaning / `stillTime` setting, which #89 widened to 11 values
 * including 1200 s; `autoIntervalMin` is a different firmware setting that
 * never accepted those. The two were documented as the same list, they are
 * not, and merging them would offer the device intervals it rejects.
 *
 * The values were hand-copied into PuraMax, PurobotCrystal and PurobotUltra
 * (identical in all three) and into PuraMax's `stopTime`. They are named here
 * so the four cannot drift; a test asserts the three `auto_interval_min`
 * entities still agree.
 *
 * `stopTime` uses the same set, but nothing confirms it means the same thing -
 * the panel's own helper text says "The meaning is currently unknown". It
 * references this list as "the values the firmware accepts", not as a shared
 * semantic.
 *
 * PurobotMax (T5) is not a user of this list: its firmware takes
 * `0, 300…7200` and it keeps its own.
 */
final class CleaningIntervalOptions
{
    /**
     * Strings, not ints: Home Assistant's `options` must be an array of
     * strings, and this constant is read directly as that attribute argument.
     *
     * @var list<string>
     */
    public const VALUES = ['0', '30', '60', '300', '600', '900', '1800', '3600'];
}
