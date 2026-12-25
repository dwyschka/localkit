<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * All log messages read the same: "[Area] What happened", in English, with
 * everything variable in the context.
 *
 * Levels: error = something is broken or lost, warning = something outside of
 * localkit did not play along, info = a rare event worth knowing, debug =
 * everything that happens per message or request.
 *
 * Context: 'device' and 'bluetooth_device' are database ids, keys are
 * snake_case. Unexpected errors pass 'exception' => $e (with its trace),
 * expected ones such as an offline camera only 'error' => the message.
 */
class LogConventionTest extends TestCase
{
    private const AREAS = [
        'BLE', 'Camera', 'Cloud', 'Device', 'Feeder', 'HTTP', 'Integration',
        'Media', 'MQTT', 'OTA', 'Storage', 'Telnet',
    ];

    private const LEVELS = 'debug|info|notice|warning|error|critical|alert|emergency';

    public function test_every_log_message_names_its_area(): void
    {
        $pattern = sprintf('/^\'\[(%s)\] /', implode('|', self::AREAS));
        $checked = 0;

        foreach ($this->sources() as $path => $code) {
            preg_match_all('/(?:Log::|Log::(?:stack|channel)\(.*\)->|logger\(\)->)(?:' . self::LEVELS . ')\(\s*(.*)/', $code, $matches, PREG_SET_ORDER);

            foreach ($matches as [$call, $argument]) {
                $this->assertMatchesRegularExpression($pattern, $argument, "$path: $call");
                $checked++;
            }
        }

        $this->assertGreaterThan(50, $checked);
    }

    public function test_device_ids_are_logged_under_one_key(): void
    {
        foreach ($this->sources() as $path => $code) {
            preg_match_all('/Log::(?:' . self::LEVELS . ')\(.*?\);/s', $code, $matches);

            foreach ($matches[0] as $call) {
                $this->assertDoesNotMatchRegularExpression("/'(device_id|deviceId|bluetooth_device_id|msg|e|req|stderr)' =>/", $call, $path);
            }
        }
    }

    /** @return iterable<string, string> */
    private function sources(): iterable
    {
        foreach (Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 2) . '/app') as $file) {
            yield $file->getRelativePathname() => $file->getContents();
        }
    }
}
