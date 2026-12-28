<?php

namespace App\MQTT;

use App\Helpers\PetkitHeader;
use App\Http\Resources\MQTT\DevBLEDevice;
use App\Http\Resources\MQTT\DevDeviceInfo;
use App\Http\Resources\MQTT\DevFeedGet;
use App\Http\Resources\MQTT\DevMultiConfig;
use App\Http\Resources\MQTT\DevScheduleGet;
use App\Http\Resources\MQTT\DevServerInfo;
use App\Http\Resources\MQTT\StateReport;
use App\Models\Device;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;

class UserGet
{

    public static function replyToState(string $deviceId, string $deviceName, $message): AnswerDTO {

        $message = self::toStateReply($message);

        return new AnswerDTO(
            topic: sprintf('/%s/%s/user/get', $deviceId, $deviceName),
            message: $message,
        );
    }

    public static function reply(string $deviceId, string $deviceName, $message): ?AnswerDTO {

        $dataType = $message?->params?->dataType ?? null;

        switch ($dataType) {
            case 'dev_device_info':
                $message = self::toDevDeviceInfo($message);
                break;
            case 'dev_schedule_get':
                $message = self::toDevScheduleGet($message);
                break;
            case 'dev_ble_device':
                $message = self::toDevBLEDevice($message);
                break;
            case 'dev_multi_config':
                $message = self::toDevMultiConfig($message);
                break;
            case 'dev_serverinfo':
                $message = self::toDevServerInfo($message);
                break;
            case 'dev_feed_get':
                $message = self::toDevFeedGet($message);
                break;

        }
        // Not the message: dev_device_info carries the device secret.
        Log::debug('[MQTT] Answering user/get', ['device_name' => $deviceName, 'data_type' => $dataType]);

        return new AnswerDTO(
            topic: sprintf('/%s/%s/user/get', $deviceId, $deviceName),
            message: $message,
        );
    }

    private static function toDevDeviceInfo($message): JsonResource
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevDeviceInfo::make($device);
    }

    private static function toDevScheduleGet($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevScheduleGet::make($device);
    }

    private static function toDevBLEDevice($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevBLEDevice::make($device);
    }

    private static function toDevMultiConfig($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevMultiConfig::make($device);
    }

    private static function toDevServerInfo($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevServerInfo::make($device);
    }

    private static function toStateReply($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return StateReport::make($device);
    }

    private static function toDevFeedGet($message)
    {
        $head = $message->params->XDevice;
        $deviceId = PetkitHeader::petkitId($head);
        $device = Device::wherePetkitId($deviceId)->firstOrFail();

        return DevFeedGet::make($device);
    }
}
