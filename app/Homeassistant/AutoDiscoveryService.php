<?php

namespace App\Homeassistant;

use App\Helpers\HomeassistantHelper;
use App\Models\Device;
use ReflectionClass;
use ReflectionAttribute;
use App\Models\BluetoothDevice;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use PhpMqtt\Client\Contracts\MqttClient;

class AutoDiscoveryService
{

    public function __construct(protected MqttClient $mqttClient)
    {
    }

    public function discover(ConfigurationInterface $configuration, Device|BluetoothDevice $device)
    {
        $reflectionClass = new ReflectionClass($configuration);

        $properties = $reflectionClass->getProperties();
        foreach ($properties as $property) {
            $propertyAttributes = $property->getAttributes();
            if (empty($propertyAttributes)) {
                continue;
            }
            /** @var ReflectionAttribute $attr */
            foreach ($propertyAttributes as $attr) {
                $instance = $attr->newInstance();

                if (!($instance instanceof BaseEntity)) {
                    continue;
                }

                $instance->setDevice($device);

                $this->mqttClient->publish($instance->toTopic(), $instance->toPayload(), 0, true);
            }
        }

        // Feeders additionally expose their schedule in the OpenPetBowl
        // format for the Dispenser Schedule Card.
        $definition = $device instanceof BluetoothDevice ? $device->device() : $device->definition();
        if (method_exists($definition, 'toScheduleCard')) {
            $scheduleEntity = new ScheduleCardEntity();
            $scheduleEntity->setDevice($device);
            $this->mqttClient->publish($scheduleEntity->toTopic(), $scheduleEntity->toPayload(), 0, true);
        }

        // Discovery configs are retained, so an entity that changed type
        // (say sensor -> number) would otherwise linger in Home Assistant
        // under its old topic. An empty retained payload removes it there.
        if (method_exists($configuration, 'retiredDiscoveryEntities')) {
            foreach ($configuration->retiredDiscoveryEntities() as [$entity, $technicalName]) {
                $this->mqttClient->publish(HomeassistantHelper::configTopic($technicalName, $entity, $device), '', 0, true);
            }
        }
    }


}
