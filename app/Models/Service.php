<?php

namespace App\Models;

use App\Homeassistant\Publisher;
use App\Management\S6;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Sushi\Sushi;
use function PHPSTORM_META\map;

class Service extends Model
{
    use Sushi;

    public const NAMES = [
        'localkit-homeassistant',
        'localkit-listen',
        'localkit-scheduler',
    ];

    protected $services = self::NAMES;
    protected $schema = [
        'name' => 'string',
        'statename' => 'string',
        'readonly' => 'boolean',
    ];

    public function getRows()
    {
        $runningServices = app(S6::class)->listRunningServices();
        $services = collect($this->services)
            // An integration's service only exists while the integration is on.
            ->reject(fn ($service) => $service === 'localkit-homeassistant' && ! Publisher::enabled())
            ->map(fn ($service) => [
                'name' => $service,
                'statename' => in_array($service, $runningServices) ? 'RUNNING' : 'STOPPED',
            ])
            ->values()->sortBy('statename')->toArray();

        return $services;
    }
}
