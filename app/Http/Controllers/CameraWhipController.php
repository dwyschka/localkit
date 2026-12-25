<?php

namespace App\Http\Controllers;

use App\Management\Webrtc;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * WebRTC signalling between the live view and the device (see {@see Webrtc}),
 * shaped like WHIP: POST the offer, get the answer, DELETE the session.
 */
class CameraWhipController extends Controller
{
    /** rwd reads at most 16 KiB, headers included. */
    private const MAX_OFFER = 15000;

    public function __construct(private readonly Webrtc $webrtc)
    {
    }

    public function store(Request $request, Device $device): Response
    {
        $offer = $request->getContent();

        if (! str_starts_with($offer, 'v=0') || strlen($offer) > self::MAX_OFFER) {
            return response('', Response::HTTP_BAD_REQUEST);
        }

        $answer = $this->webrtc->connect($device, $offer);

        if ($answer === null) {
            return response('', Response::HTTP_BAD_GATEWAY);
        }

        return response($answer['sdp'], Response::HTTP_CREATED, [
            'Content-Type' => 'application/sdp',
            'Location' => route('camera.whip.end', [
                'device' => $device->getKey(),
                'session' => $answer['session'],
            ], absolute: false),
        ]);
    }

    public function destroy(Device $device, string $session): Response
    {
        $this->webrtc->disconnect($device, $session);

        return response()->noContent();
    }
}
