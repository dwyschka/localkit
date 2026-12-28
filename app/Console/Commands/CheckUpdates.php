<?php

namespace App\Console\Commands;

use App\Localkit\UpdateCheck;
use Illuminate\Console\Command;

class CheckUpdates extends Command
{
    protected $signature = 'app:check-updates';

    protected $description = 'Announces new versions of Localkit and of the camera installers in the panel';

    public function handle(UpdateCheck $check): int
    {
        if (! config('localkit.update_check')) {
            $this->info('Looking for updates is switched off.');

            return self::SUCCESS;
        }

        $updates = $check->updates();
        $check->announce($updates);

        foreach ($updates as $update) {
            $this->line("{$update['name']}: " . ($update['installed'] ?? 'older version') . " -> {$update['latest']}");
        }

        foreach ($check->unknown() as $name) {
            $this->line("{$name}: installed version unknown");
        }

        foreach ($check->unreachable() as $host) {
            $this->line("{$host}: no version information");
        }

        return self::SUCCESS;
    }
}
