<?php

namespace App\MQTT;

use App\Http\Resources\MQTT\AddWaterReset;
use App\Models\Device;

/**
 * Lifts the block on automatic top-ups (`addWaterFrequent`: two automatic
 * top-ups within an hour stop them for 8 hours).
 *
 * The W7H firmware (409, `parse_service_invoke_msg` in `ctrl`) compares the
 * service name with `add_water_Reset`, case-sensitive, and reads one parameter
 * with the same name, which must be 1.
 */
class AddWaterResetMessage
{
    public static function send(Device $device): AnswerDTO {
        return new AnswerDTO(
            topic: sprintf('/sys/%s/%s/thing/service/add_water_Reset', $device->productKey(), $device->deviceName()),
            message: AddWaterReset::make($device),
        );
    }
}
