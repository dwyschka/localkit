# Dispenser Schedule Card (Home Assistant)

Localkit exposes every feeder's schedule as a Home Assistant entity in the
[OpenPetBowl](https://github.com/cristianchelu/dispenser-schedule-card/blob/main/docs/openpetbowl.md)
format used by [cristianchelu/dispenser-schedule-card](https://github.com/cristianchelu/dispenser-schedule-card).
Supported feeders: `d3`, `d4`, `d4h`, `d4sh`. **No custom component is needed.**

## 1. Enable the Home Assistant integration

Turn on **System → Configuration → Home Assistant** in the Localkit panel.
Localkit then publishes a `sensor.<feeder>_feeding_schedule` entity for every
feeder with the attributes:

- `device_id` - the Localkit device id (serial number) used by the services
- `capabilities` - compartments, amount limits, supported actions
- `schedule` - rows with `key`, `hour`, `minute`, `values`, `weekdays`,
  `status` / `native_status` and `today`

Temporarily disabled feedings ("Skip once") show up in the card as `skipped`
(`native_status: cancelled`).

This alone makes the card work read-only: it displays the schedule and today's
statuses without any extra Home Assistant configuration.

## 2. Allow editing and skipping from the card (built-in `rest_command`)

To edit entries or skip a meal for today, the card calls the services listed
in `capabilities.actions`. Those are plain Home Assistant `rest_command`
services, defined in a YAML package shipped with Localkit:

1. Copy `homeassistant/dispenser_schedule_rest_commands.yaml` into Home
   Assistant's `config/packages/` folder (or paste its contents into
   `configuration.yaml`).
2. Replace `http://localkit.local:8080` with the URL Home Assistant uses to
   reach Localkit.
3. If you set `LOCALKIT_SCHEDULE_TOKEN`, add the `X-Localkit-Token` header to
   the commands in that file.
4. Reload Home Assistant's YAML configuration / restart Home Assistant.

The six commands (`rest_command.localkit_add_entry`, `edit_entry`,
`remove_entry`, `set_schedule`, `skip_today`, `unskip_today`) call Localkit's
`/6/schedule/{device}/...` API. Localkit updates the schedule/skip tables and
immediately pushes a fresh `feed` payload to the feeder.

## 3. Add the card

```yaml
type: custom:dispenser-schedule-card
device:
  type: openpetbowl
  entity: sensor.my_feeder_feeding_schedule
```

Instead of `entity:` you can use the Home Assistant device id
(`device_id: <32-char HA device id>`); the card then auto-discovers the
`feeding_schedule` entity on that device.
