<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceScheduleSkip extends Model
{
    protected $fillable = ['device_id', 'schedule_key', 'item_id', 't', 'day'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
