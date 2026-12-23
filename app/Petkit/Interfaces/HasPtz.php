<?php

namespace App\Petkit\Interfaces;

/**
 * Marks a device configuration whose camera can pan. So far that is only the
 * Purobot Ultra (T6) - the one device in the family with a pan motor.
 *
 * The motor belongs to the vendor's `ctrl` daemon, which also owns the end-stop
 * detection. raptor's `rptz -s` hands it the same dispatch message the vendor
 * app sends and exposes that as `GET /ptz?cmd=left|right|stop|rotate` on the
 * device's IP (see {@see \App\Management\Ptz}). Like {@see HasCamera}, that
 * needs nothing beyond the device's IP address.
 *
 * @property ?string $ipAddress The device's address on the LAN; without it there is no motor control.
 */
interface HasPtz extends HasCamera
{

}
