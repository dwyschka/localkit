<?php

namespace App\Models;

use Exception;
use App\Petkit\BluetoothDevices\K3\Configuration;
use App\Petkit\BluetoothDevices\K3\UI;
use App\Events\DeviceUpdated;
use App\Petkit\BluetoothDevices\K3;
use App\Petkit\BluetoothDevices\W5;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Throwable;

class BluetoothDevice extends Model
{

    protected $fillable = ['name', 'petkit_id', 'serial_number', 'mac', 'secret', 'type', 'configuration', 'interval', 'link_with'];

    public function setMacAttribute($value)
    {
        $this->attributes['mac'] = strtolower(str_replace(':', '', (string)$value));
    }

    protected $casts = [
        'configuration' => 'array'
    ];

    public static function booted()
    {
        self::updating(function (self $device) {
            $configuration = $device->configuration();

            $device->configuration = $configuration->toArray();

            if($device->isDirty('link_with') && $device->type === 'k3') {
                $oldLinkedDevice = Device::find($device->getOriginal('link_with'));
                if(!is_null($oldLinkedDevice)) {
                    $oldLinkedDevice->definition()->unlink($device);
                }
                $device->linkWith?->definition()?->link($device);
            }
        });

        self::creating(function (self $device) {
            $device->configuration = $device->configuration()->toArray();
        });

        self::updated(function (self $device) {
            if (isset($device->getChanges()['configuration'])) {
                try {
                    $device->device()->propertyChange($device);
                } catch (Throwable $e) {
                    Log::error('[BLE] Pushing changed properties failed', [
                        'bluetooth_device' => $device->id,
                        'exception' => $e,
                    ]);
                }
            }

            DeviceUpdated::dispatch($device);

        });
    }

    public function configuration()
    {

        return match ($this->type) {
            'k3' => Configuration::fromDevice($this),
            'w5' => W5\Configuration::fromDevice($this)
        };
    }

    public function ui()
    {
        if($this->type === null) {
            return null;
        }
        return match ($this->type) {
            'k3' => new UI($this),
            'w5' => new W5\UI($this)
        };
    }

    public function device()
    {

        return match ($this->type) {
            'k3' => new K3\Device($this),
            'w5' => new W5\Device($this)
        };
    }

    public function bluetoothDeviceType(): int {
        return match($this->type) {
            'w5' => 14,
            default => throw new Exception('No valid device')
        };
    }

    public function linkWith(): BelongsTo {
        return $this->belongsTo(Device::class, 'link_with', 'id');
    }
}
