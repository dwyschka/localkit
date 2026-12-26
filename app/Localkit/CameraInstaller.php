<?php

namespace App\Localkit;

use App\Models\Device;
use App\Petkit\TelnetClient;
use InvalidArgumentException;
use RuntimeException;

/**
 * Talks to a camera about the installer that put Localkit on it: which version
 * it left behind, and to run a newer one.
 */
class CameraInstaller
{
    /** Device types there are installers for, and the names those go by. */
    private const TYPES = [
        'd4h' => 'd4h',
        'd4sh' => 'd4sh2',
        'w7h' => 'w7h',
        't5' => 't5',
        't6' => 't6',
        't7' => 't7',
    ];

    /**
     * Written by the installers to /system or /opt, depending on the model.
     * The quotes keep the echoed command, which the terminal may wrap
     * anywhere, from looking like the closing "done".
     */
    private const READ_VERSION = 'cat /*/localkit/version 2>/dev/null; echo do""ne';

    /** Exists while an installer runs, so that there is never a second one. */
    private const LOCK = '/tmp/localkit-update.lock';

    private const SCRIPT = '/tmp/localkit-update.sh';

    private const LOG = '/tmp/localkit-update.log';

    /** Installed version of a camera that answers but has no version file. */
    public const NO_VERSION_FILE = '';

    /** Not isNextGen(): the T5 has an installer, but no live view. */
    public static function supports(Device $device): bool
    {
        return isset(self::TYPES[$device->device_type]);
    }

    public static function type(Device $device): ?string
    {
        return self::TYPES[$device->device_type] ?? null;
    }

    /**
     * An installed version of null could not be read.
     *
     * @return array{installed: ?string, running: bool, failure: ?string}
     *
     * @throws RuntimeException when the camera cannot be asked
     */
    public function inspect(Device $device): array
    {
        return $this->session($device, function (TelnetClient $telnet) {
            $version = $telnet->exec(self::READ_VERSION);

            // The brackets keep the echoed command from matching itself.
            $state = $telnet->exec(sprintf(
                '[ -d %s ] && echo run""ning; grep "[[]FAIL[]]" %s 2>/dev/null; echo do""ne',
                self::LOCK,
                self::LOG,
            ));

            return [
                'installed' => $this->parseVersion($version),
                'running' => preg_match('/^\s*running\s*$/m', $state) === 1,
                'failure' => preg_match('/^\s*\[FAIL\] (.+?)\s*$/m', $state, $matches) ? $matches[1] : null,
            ];
        });
    }

    /**
     * Starts the installer and leaves it alone: it takes minutes and reboots
     * the camera at the end, which no telnet session or request would survive.
     *
     * @return bool false when one is running already
     *
     * @throws RuntimeException when the camera cannot be asked
     */
    public function start(Device $device, string $version): bool
    {
        // Ends up in a root shell.
        if (! preg_match('/^\d+(\.\d+)*$/', $version) || ! self::supports($device)) {
            throw new InvalidArgumentException("No installer {$version} for {$device->device_type}");
        }

        // The wget on the cameras cannot do HTTPS. The installer's own links
        // follow the scheme it was fetched with.
        $url = sprintf(
            '%s/scripts/%s/%s/install',
            preg_replace('/^https:/', 'http:', rtrim((string) config('localkit.ota_repository'), '/')),
            self::type($device),
            $version,
        );

        // Downloaded first: piped into sh, half a script would run as well.
        // No $ or #, TelnetClient would take them for the prompt.
        $command = sprintf(
            'mkdir %1$s 2>/dev/null && { (trap "" HUP; '
            . 'if wget -q -O %2$s %4$s; then sh %2$s || echo "[FAIL] The installer stopped early"; '
            . 'else echo "[FAIL] The camera could not download the installer"; fi; '
            . 'rmdir %1$s) </dev/null >%3$s 2>&1 & echo star""ted; } || echo bu""sy',
            self::LOCK,
            self::SCRIPT,
            self::LOG,
            escapeshellarg($url),
        );

        return $this->session($device, function (TelnetClient $telnet) use ($command) {
            $output = $telnet->exec($command);

            return match (true) {
                preg_match('/^\s*started\s*$/m', $output) === 1 => true,
                preg_match('/^\s*busy\s*$/m', $output) === 1 => false,
                default => throw new RuntimeException('The camera did not confirm that the installer was started.'),
            };
        });
    }

    private function parseVersion(string $output): ?string
    {
        // Between the echoed command and the prompt.
        if (preg_match('/^\s*(\d+(?:\.\d+)+)\s*$/m', $output, $matches)) {
            return $matches[1];
        }

        // Without the closing line the answer is incomplete and proves nothing.
        return preg_match('/^\s*done\s*$/m', $output) ? self::NO_VERSION_FILE : null;
    }

    private function session(Device $device, callable $callback): mixed
    {
        $ip = $device->configuration()->ipAddress ?? null;
        $username = config('petkit.telnet_username');
        $password = config('petkit.telnet_password');

        if (blank($ip)) {
            throw new RuntimeException('No IP address known for this device.');
        }

        if (blank($username) || blank($password)) {
            throw new RuntimeException('Telnet credentials are not configured (System -> Configuration -> Devices).');
        }

        $telnet = app()->makeWith(TelnetClient::class, ['host' => $ip]);

        try {
            $telnet->login($username, $password);

            return $callback($telnet);
        } finally {
            $telnet->close();
        }
    }
}
