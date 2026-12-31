"""Config flow for Localkit Schedule."""
from __future__ import annotations

from typing import Any

import voluptuous as vol

from homeassistant import config_entries
from homeassistant.core import callback

DOMAIN = "localkit_schedule"
CONF_URL = "url"
CONF_TOKEN = "token"


class LocalkitScheduleConfigFlow(config_entries.ConfigFlow, domain=DOMAIN):
    """Ask for the Localkit base URL and optional API token."""

    VERSION = 1

    async def async_step_user(self, user_input: dict[str, Any] | None = None):
        errors: dict[str, str] = {}

        if user_input is not None:
            url = user_input.get(CONF_URL, "").strip()
            if not url.startswith(("http://", "https://")):
                errors[CONF_URL] = "invalid_url"
            else:
                await self.async_set_unique_id(url.rstrip("/"))
                self._abort_if_unique_id_configured()
                return self.async_create_entry(title="Localkit Schedule", data={
                    CONF_URL: url.rstrip("/"),
                    CONF_TOKEN: user_input.get(CONF_TOKEN) or None,
                })

        schema = vol.Schema(
            {
                vol.Required(CONF_URL, default="http://localkit.local"): str,
                vol.Optional(CONF_TOKEN): str,
            }
        )
        return self.async_show_form(step_id="user", data_schema=schema, errors=errors)

    @staticmethod
    @callback
    def async_get_options_flow(config_entry):
        return LocalkitScheduleOptionsFlow(config_entry)


class LocalkitScheduleOptionsFlow(config_entries.OptionsFlow):
    def __init__(self, config_entry):
        self.config_entry = config_entry

    async def async_step_init(self, user_input: dict[str, Any] | None = None):
        if user_input is not None:
            return self.async_create_entry(title="", data=user_input)

        data = self.config_entry.data
        schema = vol.Schema(
            {
                vol.Required(CONF_URL, default=data.get(CONF_URL, "")): str,
                vol.Optional(CONF_TOKEN, default=data.get(CONF_TOKEN) or ""): str,
            }
        )
        return self.async_show_form(step_id="init", data_schema=schema)
