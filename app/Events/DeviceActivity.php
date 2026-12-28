<?php

namespace App\Events;

use App\Models\Device;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something just happened on a device (a pet was detected, a feeding was
 * dispensed, ...). Fired right where the device reports it, carries plain
 * values only and knows nothing about who listens - see App\Integrations.
 */
class DeviceActivity
{
    use Dispatchable;

    public const TYPES = [
        'eat_start', 'eat_over', 'dispense', 'drink_start', 'drink_over', 'detect',
        'in_use_start', 'in_use_over', 'cleaning', 'maintenance', 'error_start', 'error_over',
    ];

    public function __construct(
        public Device $device,
        public string $type,
        public array $attributes = [],
    ) {
    }
}
