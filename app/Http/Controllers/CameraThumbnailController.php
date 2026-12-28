<?php

namespace App\Http\Controllers;

use App\Management\Thumbnail;
use App\Models\Device;
use Illuminate\Http\Response;

use function Illuminate\Support\defer;

/**
 * Serves a still-frame JPEG thumbnail for a device's camera (see
 * {@see Thumbnail}). Only the very first one is waited for; after that the
 * stored picture is returned at once and renewed after the response.
 */
class CameraThumbnailController extends Controller
{
    public function __construct(private readonly Thumbnail $thumbnail)
    {
    }

    public function __invoke(Device $device): Response
    {
        $jpeg = $this->thumbnail->get($device);

        if ($jpeg === null) {
            $this->thumbnail->refresh($device);
            $jpeg = $this->thumbnail->get($device);
        } elseif ($this->thumbnail->due($device)) {
            defer(fn () => $this->thumbnail->refresh($device));
        }

        if ($jpeg === null) {
            return response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response($jpeg, Response::HTTP_OK, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=10',
        ]);
    }
}
