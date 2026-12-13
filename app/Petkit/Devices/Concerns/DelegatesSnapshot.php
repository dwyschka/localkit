<?php

namespace App\Petkit\Devices\Concerns;

/**
 * Implements `Snapshot` for a Device by delegating to its Configuration DTO.
 *
 * `LocalkitHomeassistant` and `Models/Device` publish the snapshot topic by
 * calling `$definition->toSnapshot()` on the *Device*, and the bytes live in
 * the Configuration (`TakeSnapshot` writes `$configuration->lastSnapshot`).
 * Five camera devices therefore each carried the same three-line delegation:
 *
 *     public function toSnapshot(): ?string
 *     {
 *         return $this->configurationDefinition()->toSnapshot();
 *     }
 *
 * A using class still has to declare `implements Snapshot` - the interface is
 * what the publishing code checks - and its Configuration has to implement it
 * too, which HasCameraStream provides.
 */
trait DelegatesSnapshot
{
    public function toSnapshot(): ?string
    {
        return $this->configurationDefinition()->toSnapshot();
    }
}
