<?php

namespace App\Http\Controllers;

use App\Management\Rtsp;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;

/**
 * Streams a device's camera live into the browser.
 *
 * No browser can play RTSP, and most of these devices offer nothing else (the
 * player tries WebRTC first, see CameraWhipController). So ffmpeg opens the RTSP session and remuxes it into
 * MPEG-TS, which is written to the response as it arrives; mpegts.js feeds
 * those bytes to Media Source Extensions on the other end (see
 * public/js/localkit/camera-stream.js).
 *
 * Video is copied, never transcoded - the frames go out as the device encoded
 * them, which is what makes this affordable on the machines localkit runs on.
 * Audio is the exception: the devices send G.711/PCM, which MSE cannot decode,
 * so it is re-encoded to AAC (cheap). It is only included with ?audio=1, which
 * the player asks for once a viewer unmutes: some devices announce a microphone
 * but send next to nothing on it, and MSE only plays where both tracks have
 * data, so a broken audio track freezes the picture.
 *
 * The response never ends on its own. It stops when the browser disconnects,
 * which kills the ffmpeg process and with it the RTSP session - important,
 * because the devices only tolerate a handful of concurrent sessions.
 */
class CameraLiveController extends Controller
{
    public function __construct(private readonly Rtsp $rtsp)
    {
    }

    public function __invoke(Request $request, Device $device): StreamedResponse|Response
    {
        $audio = $request->boolean('audio') && config('camera.live.audio', true);
        $input = $this->rtsp->ffmpegInput($device, $audio);

        if ($input === null) {
            return response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $process = new Process([
            (string) config('camera.ffmpeg', 'ffmpeg'),
            '-hide_banner', '-loglevel', 'error',
            ...$input,
            ...$this->audioArguments($audio),
            '-c:v', 'copy',
            // Repeats SPS/PPS ahead of every keyframe. A viewer joining an
            // already running stream otherwise gets no decoder configuration
            // until the camera happens to send one in-band, and MSE cannot
            // initialise without it - the live view just stays black.
            '-bsf:v', 'dump_extra',
            '-f', 'mpegts',
            '-muxdelay', '0',
            '-muxpreload', '0',
            '-flush_packets', '1',
            // Microseconds. By default the muxer holds video back for up to ten
            // seconds while it waits for audio that is late.
            '-max_interleave_delta', '200000',
            'pipe:1',
        ]);

        // Zero disables Symfony's own timeout; the duration ceiling below is
        // enforced against wall clock instead, so a stalled camera cannot hold
        // the connection open forever either.
        $process->setTimeout(null);

        $maxDuration = (int) config('camera.live.max_duration', 3600);

        return response()->stream(
            function () use ($process, $device, $maxDuration): void {
                // Without this, PHP keeps running the generator after the
                // browser is gone and ffmpeg (plus its RTSP session) survives
                // until the request limit kills the worker.
                ignore_user_abort(false);

                // An MPEG-TS stream has to begin on a 0x47 sync byte. ffmpeg
                // resyncs past leading junk, but the browser side does not - it
                // fails the format probe and then sits there silently, which
                // looks exactly like a dead camera. A single PHP notice printed
                // with display_errors on is enough to cause it, so anything
                // buffered ahead of the stream is dropped here.
                for ($level = ob_get_level(); $level > 0; $level--) {
                    if (! @ob_end_clean()) {
                        break;
                    }
                }

                $startedAt = microtime(true);
                $process->start();

                // Only a stream that ended on its own is worth reporting - see
                // the stderr note below.
                $endedByUs = false;

                // Blocking iteration on purpose: the non-blocking variant
                // yields empty strings whenever no bytes are ready and spins a
                // core flat. A live camera delivers data continuously, so the
                // checks below still run several times a second.
                foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
                    if ($chunk !== '') {
                        echo $chunk;
                        flush();
                    }

                    if (connection_aborted() === 1 || ($maxDuration > 0 && microtime(true) - $startedAt > $maxDuration)) {
                        $endedByUs = true;
                        break;
                    }
                }

                $stderr = trim($process->getErrorOutput());
                $process->stop(1);

                // Once we stop reading, ffmpeg fills stderr with broken pipe
                // errors - which is what every viewer closing a tab looks
                // like. Only an ffmpeg that quit by itself says anything
                // about the camera.
                if (! $endedByUs && $stderr !== '') {
                    Log::warning('[Camera] Live stream ended unexpectedly', [
                        'device' => $device->getKey(),
                        'error' => $stderr,
                    ]);
                }
            },
            Response::HTTP_OK,
            [
                'Content-Type' => 'video/mp2t',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                // Stops nginx/Caddy from buffering the stream, which would
                // otherwise add seconds of latency or withhold it entirely.
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    /**
     * @return array<int, string>
     */
    private function audioArguments(bool $audio): array
    {
        if (! $audio) {
            return ['-an'];
        }

        // -ac 1 because the microphones are mono anyway, and upmixing only
        // widens the stream. No -map: when a device sends no audio track at
        // all, ffmpeg simply produces none.
        // atrim drops the sound from before the first keyframe: it would get a
        // negative timestamp, which wraps around to 26 hours in MPEG-TS. Not
        // quite from zero, because the AAC encoder shifts its output forward.
        return ['-af', 'atrim=start=0.1', '-c:a', 'aac', '-ar', '44100', '-ac', '1'];
    }
}
