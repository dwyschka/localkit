<?php

namespace App\Petkit\Storage;

use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The token in the upload URL handed out by `dev_oss_sts_info_new_v2`.
 *
 * Self-contained: expiry (8 hex digits) followed by a signature over the expiry
 * and the folder it opens. The firmware uploads to
 * `{parUrl}{pathPrefix}/{fileId}`, so a device never needs another folder.
 */
class UploadToken
{
    private const EXPIRY_LENGTH = 8;

    /** Keeps the whole token at 48 characters, the length devices always got. */
    private const SIGNATURE_LENGTH = 40;

    public static function issue(string $pathPrefix): string
    {
        // The longest validity the response advertises: whether the firmware
        // renews after par_ttl or only after cycle_ttl is not known.
        $ttl = max((int) config('localkit.storage.cycle_ttl'), (int) config('localkit.storage.par_ttl'));
        $expiry = sprintf('%08x', now()->addSeconds($ttl)->timestamp);

        return $expiry . self::sign($expiry, $pathPrefix);
    }

    public static function allows(string $token, string $object): bool
    {
        $segments = explode('/', $object);

        // {deviceType}/{deviceId}/{fileId}; dot segments would leave the folder.
        if (count($segments) < 3 || array_intersect($segments, ['', '.', '..']) !== [] || str_contains($object, '\\')) {
            return false;
        }

        $expiry = substr($token, 0, self::EXPIRY_LENGTH);
        $signature = substr($token, self::EXPIRY_LENGTH);

        return hash_equals(self::sign($expiry, $segments[0] . '/' . $segments[1]), $signature)
            && hexdec($expiry) >= now()->timestamp;
    }

    private static function sign(string $expiry, string $pathPrefix): string
    {
        return substr(hash_hmac('sha256', $expiry . '|' . $pathPrefix, self::secret()), 0, self::SIGNATURE_LENGTH);
    }

    /**
     * Generated on first use. Not APP_KEY, because installations that never
     * changed it share the public one from .env.example.
     */
    private static function secret(): string
    {
        return Setting::firstOrCreate(['key' => 'upload_token.secret'], ['value' => Str::random(64)])->value;
    }
}
