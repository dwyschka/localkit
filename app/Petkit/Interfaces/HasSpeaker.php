<?php

namespace App\Petkit\Interfaces;

/**
 * Marks a device configuration whose camera has a loudspeaker, so the live view
 * can offer to talk through it (see {@see \App\Management\Webrtc::canTalk()}).
 * The Purobot Crystal (T7) is the one camera without: it only has a microphone.
 */
interface HasSpeaker extends HasCamera
{

}
