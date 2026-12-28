# Localkit

<p align="center">
<img src="public/images/logo.svg" width="150px" alt="Localkit">
</p>


This project aims to provide local control of Petkit devices. It communicates directly with your devices on your local network and creates entities in Home Assistant over MQTT for seamless integration.

## Requirements

As an internal MQTT broker, [localkit-broker](https://github.com/dwyschka/localkit-broker) is required for the system to function correctly.

## Supported Devices

**Litter boxes**
- **Petkit Pura Max** (`t4`)
- **Petkit Purobot Crystal** (`t7`)
- **Petkit Purobot Max** (`t5`)
- **Petkit Purobot Ultra** (`t6`)

**Feeders**
- **Petkit Fresh Element 3** (`d3`)
- **Petkit Fresh Element Solo** (`d4`)
- **Petkit Yumshare Solo** (`d4h`)
- **Petkit Yumshare Dual** (`d4sh`)

**Water fountains**
- **Petkit Eversweet Ultra** (`w7h`)

**Bluetooth accessories**
- **K3 Spray** (`k3`)
- **Eversweet Fountain** (`w5`)

### Everything else

A device whose type is not in that list is still registered, served and kept online: sign-up, server
info, device info and the heartbeat are answered with the parts of the protocol that do not depend on
the type, so the device stays on this server instead of going looking for PetKit's cloud. It shows up
in the device list as *Unknown Device (`<type>`)* with an **unknown device** badge, and that is where
it ends — no actions, no settings, no state reporting, because none of that is known for a type we
have never seen.

What it does give you is a starting point: everything such a device publishes over MQTT is written to
`storage/logs/localkit_unknown_topics.log`, which is the raw material for adding real support for it.

Want your model supported? Get in touch on [Discord](https://discord.gg/pprJVBsESd), open an
[issue](https://github.com/dwyschka/localkit/issues/new) or write to
[support@localkit.io](mailto:support@localkit.io). If the device already finished provisioning, a dump
of its app image helps a lot — see
[My Device Is Not Supported](https://localkit.io/unsupported-device.html).

## Provisioning

New devices can be pointed at Localkit over Bluetooth, straight from the panel — no PetKit app, no
cloud account and no DNS redirect. Open **Provisioning**, put the device into pairing mode, and hand
it your WiFi credentials, this server's address and its timezone.

Web Bluetooth needs a secure page and a Chromium-based browser: reach Localkit over HTTPS (the
container serves it on 443) or via `localhost`, in Chrome or Edge on desktop or Android. The page
says so itself when either is missing.

Credentials go from the browser to the device directly and never reach this server. If every device
joins the same network, enter it once under **System → Configuration → Devices** and the form opens
with it filled in. Localkit then stores that password, encrypted.

The Bluetooth provisioning protocol — both the Ingenic (`0xAAA0`) and ESP32/BLUFI (`0xFFFF`)
variants — was mapped by [petkit-local](https://github.com/alex-so-3/petkit-local); the
implementation here is our own.

## Recordings

Cameras upload their images and clips to Localkit. **System → Configuration → Storage** picks where
they are kept: a local folder (`storage/app/recordings`, mount a volume or network share there) or any
S3-compatible service, such as the bundled Garage. Switching does not move existing recordings.

## Home Assistant

Localkit integrates with Home Assistant over MQTT, automatically exposing your Petkit devices as entities via MQTT discovery. See the [Home Assistant integration guide](https://localkit.io/overview/homeassistant.html) for setup details.

## Running with Docker Compose

`docker-compose.yml` reads its secrets from `.env`. Generate them once, then start:

```sh
cp .env.example .env   # unless you have one already
./scripts/generate-secrets.sh
docker compose up -d
```

Coming from a version that shipped fixed credentials (up to 1.3)? See
[the migration steps](s3.md#umstieg-von-den-mitgelieferten-zugangsdaten).

## Documentation

For full setup instructions, the complete list of exposed entities, and detailed documentation, visit [localkit.io](https://localkit.io).

## Contact

- Discord: [discord.gg/pprJVBsESd](https://discord.gg/pprJVBsESd)
- GitHub: [issues](https://github.com/dwyschka/localkit/issues)
- Email: [support@localkit.io](mailto:support@localkit.io)

## Support

Localkit is free and stays free; no feature is held back for supporters. Supporting the project is
entirely optional — if it is useful to you and you would like to say thanks:

<p>
<a href="https://ko-fi.com/localkit"><img src="https://img.shields.io/badge/Ko--fi-Support-FF5E5B?logo=kofi&logoColor=white" alt="Ko-fi"></a>
<a href="https://buymeacoffee.com/localkit"><img src="https://img.shields.io/badge/Buy%20Me%20a%20Coffee-Support-FFDD00?logo=buymeacoffee&logoColor=black" alt="Buy Me a Coffee"></a>
</p>

## License

Localkit is licensed under the [GNU Affero General Public License v3.0 or later](LICENSE). You can use, change and share it freely. If you run a modified version for other people over a network, you have to make your changed source code available to them.
