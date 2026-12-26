<?php

namespace App\Management;

use App\Models\Device;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The last still frame of every camera.
 *
 * Kept on disk rather than in the cache, so there is still a picture to show
 * once a camera is offline, also after an update of localkit. Grabbing a frame
 * takes seconds and one of the few RTSP sessions a device tolerates, so viewers
 * get the stored one and a new one is fetched behind their back.
 */
class Thumbnail
{
    public function __construct(private readonly Rtsp $rtsp)
    {
    }

    /**
     * URL of the picture, or null when there is none and no way to get one. It
     * changes with every new picture and whenever one is due, which is what
     * makes an open device list ask again.
     */
    public function url(Device $device): ?string
    {
        $takenAt = $this->takenAt($device);

        if ($takenAt === null && ! $this->rtsp->available($device)) {
            return null;
        }

        return $this->rtsp->thumbnailUrl($device)
            .sprintf('?v=%d-%d', $takenAt ?? 0, intdiv(now()->getTimestamp(), $this->ttl()));
    }

    /** Whether the picture is only the last one of a camera now out of reach. */
    public function offline(Device $device): bool
    {
        return ! $device->mqtt_connected || $this->failedAt($device) !== null;
    }

    public function get(Device $device): ?string
    {
        return $this->disk()->get($this->path($device));
    }

    /** Whether a new picture should be fetched now. */
    public function due(Device $device): bool
    {
        $takenAt = $this->takenAt($device);

        // An offline camera keeps its last picture. Without one it is worth a
        // try, as the camera may well answer without being connected to us.
        if ($takenAt !== null && ! $device->mqtt_connected) {
            return false;
        }

        $last = max($takenAt ?? 0, $this->failedAt($device) ?? 0);

        return now()->getTimestamp() - $last >= $this->ttl();
    }

    /** Fetches a new picture if one is due and nobody else is at it. */
    public function refresh(Device $device): void
    {
        $lock = Cache::lock("camera-thumbnail:{$device->getKey()}", (int) config('camera.thumbnail.timeout', 10) + 5);

        $lock->get(function () use ($device) {
            if (! $this->due($device)) {
                return;
            }

            $jpeg = $this->capture($device);

            if ($jpeg === null) {
                Cache::forever($this->failedKey($device), now()->getTimestamp());

                return;
            }

            // Moved into place, so nobody is served half a picture.
            $path = $this->path($device);
            $this->disk()->put("{$path}.new", $jpeg);
            $this->disk()->move("{$path}.new", $path);
            Cache::forget($this->failedKey($device));
        });
    }

    public function delete(Device $device): void
    {
        $this->disk()->delete($this->path($device));
        Cache::forget($this->failedKey($device));
    }

    /**
     * Grab one frame from the device's RTSP stream. Returns the raw JPEG bytes
     * or null when the camera is unavailable.
     */
    private function capture(Device $device): ?string
    {
        $input = $this->rtsp->ffmpegInput($device);

        if ($input === null) {
            return null;
        }

        $process = new Process([
            (string) config('camera.ffmpeg', 'ffmpeg'),
            '-hide_banner', '-loglevel', 'error',
            '-y',
            ...$input,
            '-an',
            '-frames:v', '1',
            '-q:v', '3',
            '-f', 'image2pipe',
            '-vcodec', 'mjpeg',
            'pipe:1',
        ]);
        $process->setTimeout((float) config('camera.thumbnail.timeout', 10));

        try {
            $process->run();
        } catch (Throwable $e) {
            // Includes the timeout: a camera that is powered down accepts the
            // TCP connection but never sends a keyframe.
            Log::warning('[Camera] Thumbnail capture aborted', [
                'device' => $device->getKey(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $process->isSuccessful()) {
            Log::warning('[Camera] Thumbnail capture failed', [
                'device' => $device->getKey(),
                'error' => $process->getErrorOutput(),
            ]);

            return null;
        }

        $output = $process->getOutput();

        return $output !== '' ? $output : null;
    }

    private function takenAt(Device $device): ?int
    {
        $path = $this->path($device);

        return $this->disk()->exists($path) ? $this->disk()->lastModified($path) : null;
    }

    /** When the camera last failed to deliver, null if it did since. */
    private function failedAt(Device $device): ?int
    {
        return Cache::get($this->failedKey($device));
    }

    private function failedKey(Device $device): string
    {
        return "camera-thumbnail-failed:{$device->getKey()}";
    }

    private function path(Device $device): string
    {
        return "camera-thumbnails/{$device->getKey()}.jpg";
    }

    private function ttl(): int
    {
        return max(1, (int) config('camera.thumbnail.ttl', 60));
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
