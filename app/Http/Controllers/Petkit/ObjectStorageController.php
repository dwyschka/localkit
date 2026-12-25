<?php

namespace App\Http\Controllers\Petkit;

use App\Http\Controllers\Controller;
use App\Petkit\Storage\DeviceObjectStorage;
use App\Petkit\Storage\UploadToken;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * OSS-protocol object storage emulation.
 *
 * PetKit cameras upload their captures with a plain HTTP PUT carrying Aliyun
 * OSS-style headers (Authorization: OSS <key>:<sig>, x-oss-security-token,
 * x-oss-object-acl) against the pre-authenticated URL handed out by
 * `dev_oss_sts_info_new_v2`, and read them back with a GET against the
 * domain URL. We don't verify those headers - uploads are gated by the token
 * in the URL, which only opens the folder of the device it was issued to (see
 * UploadToken). Reads are not gated.
 * The `{namespace}`/`{bucket}` path segments are cosmetic; every object is
 * keyed by its full path.
 */
class ObjectStorageController extends Controller
{
    public function __construct(private readonly DeviceObjectStorage $storage)
    {
    }

    /**
     * Store an uploaded object (PUT/POST to the pre-authenticated URL).
     *
     * Proxies the request body straight through to the backing disk as a
     * stream, so the upload isn't buffered fully into memory.
     */
    public function put(Request $request, string $token, string $namespace, string $bucket, string $object): Response
    {
        abort_unless((bool) config('localkit.storage.enabled'), 404);

        if (! UploadToken::allows($token, $object)) {
            Log::warning('[Storage] Upload rejected, invalid or expired token', [
                'object' => $object,
                'ip' => $request->ip(),
            ]);

            return response('Forbidden', Response::HTTP_FORBIDDEN);
        }

        $contents = $request->getContent(asResource: true);

        $error = null;

        try {
            $stored = $contents !== false && $this->storage->disk()->put($object, $contents);
        } catch (Throwable $e) {
            $stored = false;
            $error = $e->getMessage();
        }

        if (! $stored) {
            Log::error('[Storage] Upload failed', ['object' => $object, 'error' => $error]);

            return response('Storage backend unavailable', Response::HTTP_BAD_GATEWAY);
        }

        Log::info('[Storage] Object uploaded', [
            'object' => $object,
            'size' => $request->header('Content-Length'),
        ]);

        return response('', Response::HTTP_OK)
            ->header('ETag', '"' . md5($object) . '"');
    }

    /**
     * Serve a stored object (GET against the domain URL).
     */
    public function get(string $namespace, string $bucket, string $object): StreamedResponse|Response
    {
        abort_unless((bool) config('localkit.storage.enabled'), 404);

        $disk = $this->storage->disk();

        try {
            if (! $disk->exists($object)) {
                return response('Not Found', Response::HTTP_NOT_FOUND);
            }

            return $disk->response($object);
        } catch (Throwable $e) {
            Log::error('[Storage] Read failed', ['object' => $object, 'error' => $e->getMessage()]);

            return response('Storage backend unavailable', Response::HTTP_BAD_GATEWAY);
        }
    }
}
