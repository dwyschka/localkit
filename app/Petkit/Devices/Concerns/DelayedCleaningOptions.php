<?php

namespace App\Petkit\Devices\Concerns;

/**
 * The Delayed Cleaning intervals (the device's `stillTime`) offered by the
 * self-cleaning litter boxes.
 *
 * The same firmware setting is exposed twice: the panel renders it as a
 * Filament Select, and Home Assistant receives it as a select entity. Each
 * side used to carry its own copy and the four litter boxes drifted apart -
 * PuraMax offered 8 values, the T6 11, the T7 5 and the T5 its own 12, while
 * every Home Assistant entity advertised the same incomplete list of 8. That
 * list also could not represent 1200 s, the default of both Purobot models.
 *
 * There is exactly one hand-written list here, VALUES, and it is the form
 * Home Assistant needs. Everything else is derived from it: the dropdown's
 * int keys and its labels. That matters because an attribute argument has to
 * be a constant expression, so the entity cannot call a method - if the
 * dropdown kept a second constant, the two could drift again, which is the
 * whole reason this class exists.
 *
 * All four boxes share it. The T5's app offers the step from 60 to 3600 in
 * whole minutes (docs/t5-ctrl-mqtt.md), so it accepts this set; it keeps its
 * own `auto_interval_min`, which is a different firmware setting.
 */
final class DelayedCleaningOptions
{
    /**
     * The selectable intervals, ascending, in seconds.
     *
     * Strings, not ints: Home Assistant's `options` must be an array of
     * strings, and this constant is read directly as that attribute argument.
     *
     * The shortest interval and the 10-minute steps beyond 15 minutes are the
     * ones #89 added; a merged feature is not reverted.
     *
     * @var list<string>
     */
    public const VALUES = ['0', '30', '60', '300', '600', '900', '1200', '1800', '2400', '3000', '3600'];

    /**
     * Seconds => label, for the Filament dropdown.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::VALUES as $value) {
            $seconds = (int) $value;
            $options[$seconds] = self::label($seconds);
        }

        return $options;
    }

    /**
     * "0" is Off; anything under a minute is spoken in seconds, then in whole
     * minutes. All three boxes used to spell 3600 differently - PuraMax said
     * "1 Hour" - so the wording lives here, once.
     */
    private static function label(int $seconds): string
    {
        if ($seconds === 0) {
            return 'Off';
        }

        if ($seconds < 60) {
            return $seconds.' Seconds';
        }

        $minutes = intdiv($seconds, 60);

        return $minutes === 1 ? '1 Minute' : $minutes.' Minutes';
    }
}
