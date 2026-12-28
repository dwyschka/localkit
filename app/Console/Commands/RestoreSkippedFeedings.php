<?php

namespace App\Console\Commands;

use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A feeder keeps the plan it was last sent, so after a day with a skipped
 * feeding it needs the full one again.
 */
class RestoreSkippedFeedings extends Command
{
    protected $signature = 'app:restore-skipped-feedings';

    protected $description = 'Send feeders their full plan again once the day of a skipped feeding is over';

    public function handle(): int
    {
        foreach (Device::all() as $device) {
            $definition = $device->definition();

            if (! method_exists($definition, 'restoreSkippedFeedings')) {
                continue;
            }

            try {
                if ($definition->restoreSkippedFeedings($device)) {
                    Log::info('[Feeder] Full feeding plan sent again after a skip', ['device' => $device->id]);
                }
            } catch (Throwable $e) {
                Log::error('[Feeder] Sending the full feeding plan failed, trying again', [
                    'device' => $device->id,
                    'exception' => $e,
                ]);
            }
        }

        return self::SUCCESS;
    }
}
