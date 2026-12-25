<?php

namespace App\Homeassistant;

use App\Events\DeviceActivity;
use App\Events\DeviceUpdated;
use App\Helpers\HomeassistantHelper;
use App\Models\BluetoothDevice;
use App\Integrations\Integration;
use Illuminate\Support\Str;

/**
 * Publishes device state and activity to Home Assistant over MQTT. Commands
 * coming back from Home Assistant are handled by `localkit:homeassistant`.
 */
class HomeassistantIntegration implements Integration
{
    public function enabled(): bool
    {
        // Re-read so a long-running listener follows changes made in the panel.
        Settings::apply();

        return Publisher::enabled();
    }

    public function deviceUpdated(DeviceUpdated $event): void
    {
        $device = $event->device;
        $definition = $device instanceof BluetoothDevice ? $device->device() : $device->definition();

        Publisher::publish([
            [HomeassistantHelper::deviceTopic($device), $definition->toHomeassistant(), true],
        ]);
    }

    public function deviceActivity(DeviceActivity $event): void
    {
        $entity = new Event(
            technicalName: 'history_event',
            name: 'Activity',
            eventTypes: DeviceActivity::TYPES,
            icon: 'mdi:history',
        );
        $entity->setDevice($event->device);
        $payload = $entity->payload();

        // Discovery is retained (so the entity survives a HA restart even
        // between activities), but the event itself is not - a stale
        // retained "last event" would just refire on every reconnect.
        Publisher::publish([
            [$entity->toTopic(), json_encode($payload), true],
            [$payload['state_topic'], json_encode([
                'event_type' => Str::lower($event->type),
                ...$event->attributes,
            ]), false],
        ]);
    }
}
