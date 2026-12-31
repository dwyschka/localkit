# Dispenser Schedule Card (Home Assistant)

Localkit can expose every feeder's schedule as a Home Assistant entity in the
[OpenPetBowl](https://github.com/cristianchelu/dispenser-schedule-card/blob/main/docs/openpetbowl.md)
format used by [cristianchelu/dispenser-schedule-card](https://github.com/cristianchelu/dispenser-schedule-card).
Supported feeders: `d3`, `d4`, `d4h`, `d4sh`.

## 1. Enable the Home Assistant integration

Turn on **System → Configuration → Home Assistant** in the Localkit panel.
Localkit then publishes a `sensor.<feeder>_feeding_schedule` entity for every
feeder with the attributes:

- `device_id` - the Localkit device id (serial number) the services expect
- `capabilities` - compartments, amount limits, supported actions
- `schedule` - rows with `key`, `hour`, `minute`, `values`, `weekdays`,
  `status` / `native_status` and `today`

Skipped feedings ("Skip once") show up in the card as `skipped`
(`native_status: cancelled`).

## 2. Install the companion services

The card edits schedules and skips meals by calling Home Assistant services
named in `capabilities.actions`. Localkit ships those services as a small
custom component:

1. Copy `homeassistant/custom_components/localkit_schedule/` into your Home
   Assistant `config/custom_components/` directory.
2. Restart Home Assistant.
3. Go to **Settings → Devices & services → Add integration → Localkit
   Schedule** and enter your Localkit URL (e.g. `http://localkit.local:8080`).
   If you set `LOCALKIT_SCHEDULE_TOKEN`, also enter the same token.

The component registers `localkit_schedule.add_entry`, `edit_entry`,
`remove_entry`, `set_schedule`, `skip_today` and `unskip_today`, and forwards
them to Localkit's `/6/schedule/{device}/...` endpoints. Localkit updates the
schedule/skip tables and immediately pushes a fresh `feed` payload to the
feeder.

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
