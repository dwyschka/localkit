"""Localkit Schedule - OpenPetBowl services for dispenser-schedule-card.

Localkit publishes the schedule entity itself over MQTT discovery (attributes
`device_id`, `capabilities`, `schedule`). This small companion integration only
registers the Home Assistant services named in `capabilities.actions` and
forwards them to Localkit's HTTP API.
"""
from __future__ import annotations

import logging
from typing import Any

import aiohttp
import voluptuous as vol

from homeassistant.core import HomeAssistant, ServiceCall
from homeassistant.exceptions import HomeAssistantError
from homeassistant.helpers import config_validation as cv
from homeassistant.helpers.typing import ConfigType

_LOGGER = logging.getLogger(__name__)

DOMAIN = "localkit_schedule"
CONF_URL = "url"
CONF_TOKEN = "token"

SERVICE_MAP = {
    "set_schedule": "set",
    "add_entry": "add",
    "edit_entry": "edit",
    "remove_entry": "remove",
    "skip_today": "skip_today",
    "unskip_today": "unskip_today",
}

# The card sends arbitrary structured data (key/hour/minute/values/weekdays/
# label/schedule); accept it and only require device_id.
SERVICE_SCHEMA = vol.Schema(
    {
        vol.Required("device_id"): vol.Any(str, int),
    },
    extra=vol.ALLOW_EXTRA,
)

CONFIG_SCHEMA = vol.Schema(
    {DOMAIN: vol.Schema({vol.Optional(CONF_URL): cv.string, vol.Optional(CONF_TOKEN): cv.string})},
    extra=vol.ALLOW_EXTRA,
)


async def async_setup(hass: HomeAssistant, config: ConfigType) -> bool:
    hass.data.setdefault(DOMAIN, {})
    if DOMAIN in config:
        hass.data[DOMAIN]["yaml"] = dict(config[DOMAIN])
    _register_services(hass)
    return True


async def async_setup_entry(hass: HomeAssistant, entry) -> bool:
    hass.data.setdefault(DOMAIN, {})[entry.entry_id] = dict(entry.data)
    _register_services(hass)
    return True


async def async_unload_entry(hass: HomeAssistant, entry) -> bool:
    hass.data.get(DOMAIN, {}).pop(entry.entry_id, None)
    return True


def _connection(hass: HomeAssistant) -> tuple[str, str | None]:
    entries = hass.config_entries.async_entries(DOMAIN)
    if entries:
        data = entries[0].data
        return str(data[CONF_URL]).rstrip("/"), data.get(CONF_TOKEN)
    # YAML-configured fallback (localkit_schedule: {url: ...})
    settings = hass.data.get(DOMAIN, {}).get("yaml", {})
    url = settings.get(CONF_URL)
    if not url:
        raise HomeAssistantError("localkit_schedule is not configured")
    return str(url).rstrip("/"), settings.get(CONF_TOKEN)


def _register_services(hass: HomeAssistant) -> None:
    for service_name, endpoint in SERVICE_MAP.items():
        full_name = f"{DOMAIN}.{service_name}"
        if hass.services.has_service(DOMAIN, service_name):
            continue

        async def handler(call: ServiceCall, _endpoint: str = endpoint) -> Any:
            base_url, token = _connection(hass)
            data = {k: v for k, v in call.data.items() if k != "device_id"}
            device = call.data["device_id"]
            url = f"{base_url}/6/schedule/{device}/{_endpoint}"
            headers = {}
            if token:
                headers["X-Localkit-Token"] = str(token)

            try:
                async with aiohttp.ClientSession() as session:
                    async with session.post(url, json=data, headers=headers, timeout=30) as response:
                        body = await response.text()
                        if response.status >= 400:
                            raise HomeAssistantError(
                                f"Localkit rejected {_endpoint} ({response.status}): {body}"
                            )
            except aiohttp.ClientError as err:
                raise HomeAssistantError(f"Could not reach Localkit at {base_url}: {err}") from err

        hass.services.async_register(
            DOMAIN,
            service_name,
            handler,
            schema=SERVICE_SCHEMA,
        )
        _LOGGER.debug("Registered service %s", full_name)
