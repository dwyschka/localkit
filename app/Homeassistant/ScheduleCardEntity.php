<?php

namespace App\Homeassistant;

/**
 * MQTT discovery entity that exposes a feeder's schedule using the
 * OpenPetBowl attributes consumed by cristianchelu/dispenser-schedule-card.
 *
 * The schedule/capabilities/device_id payload lives in the device state JSON
 * under `feeding_schedule.attributes` (see
 * HandlesFeederSchedule::toScheduleCard()), published on the regular device
 * state topic; this discovery config extracts it into entity attributes.
 */
class ScheduleCardEntity extends BaseEntity
{
    protected $technicalName = 'feeding_schedule';
    protected $entity = 'sensor';

    public string $name = 'Feeding Schedule';
    public string $icon = 'mdi:calendar-clock';

    public function payload(): array
    {
        $config = parent::payload();

        $config['state_topic'] = '~';
        $config['value_template'] = '{{ value_json.feeding_schedule.state }}';
        $config['json_attributes_topic'] = '~';
        $config['json_attributes_template'] = '{{ value_json.feeding_schedule.attributes | tojson }}';

        return $config;
    }
}
