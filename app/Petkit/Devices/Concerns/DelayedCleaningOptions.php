<?php

namespace App\Petkit\Devices\Concerns;

/**
 * The Delayed Cleaning intervals (the device's `stillTime`) offered by the
 * self-cleaning litter boxes.
 *
 * The same firmware setting is exposed twice: the panel renders it as a
 * Filament Select, and Home Assistant receives it as a select entity. Each
 * side used to carry its own copy and the three litter boxes drifted apart -
 * PuroMax offered 8 values, the T6 11 and the T7 5, while every Home Assistant
 * entity advertised the same incomplete list of 8. That list also could not
 * represent 1200 s, the default of both Purobot models.
 *
 * OPTIONS is the single source of truth. SECONDS is the flat representation
 * Home Assistant needs (its `options` must be an array of strings, and PHP
 * turns numeric array keys into integers, so the keys cannot be reused
 * directly); DelayedCleaningOptionsTest asserts the two stay in step.
 */
final class DelayedCleaningOptions
{
    /**
     * Seconds => label, ascending. The shortest interval is the one #89 added;
     * it and the 10-minute steps beyond 15 minutes are kept, since a merged
     * feature is not reverted.
     *
     * @var array<int, string>
     */
    public const OPTIONS = [
        0 => 'Off',
        30 => '30 Seconds',
        60 => '1 Minute',
        300 => '5 Minutes',
        600 => '10 Minutes',
        900 => '15 Minutes',
        1200 => '20 Minutes',
        1800 => '30 Minutes',
        2400 => '40 Minutes',
        3000 => '50 Minutes',
        3600 => '60 Minutes',
    ];

    /**
     * OPTIONS' keys as the strings sent to Home Assistant.
     *
     * @var list<string>
     */
    public const SECONDS = [
        '0',
        '30',
        '60',
        '300',
        '600',
        '900',
        '1200',
        '1800',
        '2400',
        '3000',
        '3600',
    ];
}
