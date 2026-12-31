<?php

use App\Http\Controllers\CameraLiveController;
use App\Http\Controllers\CameraPtzController;
use App\Http\Controllers\CameraThumbnailController;
use App\Http\Controllers\CameraWhipController;
use App\Http\Controllers\HttpsHintDismissController;
use App\Http\Controllers\LogDownloadController;
use App\Http\Controllers\MediaDownloadController;
use App\Http\Controllers\MediaFileController;
use App\Http\Controllers\PetMediaController;
use App\Http\Controllers\Petkit\AppFeedPlanController;
use App\Http\Controllers\Petkit\ObjectStorageController;
use App\Http\Controllers\Petkit\RepositoryController;
use App\Management\Webrtc;
use Illuminate\Support\Facades\Route;

// PetKit app (cloud) daily-feed endpoints - same paths the app calls on the
// PetKit API host. Used to temporarily disable ("skip once") individual
// scheduled feedings; also exposed under /6 for parity with device routes.
foreach (['d3', 'd4', 'd4h', 'd4sh'] as $feederType) {
    Route::post($feederType . '/removeDailyFeed', [AppFeedPlanController::class, 'removeDailyFeed']);
    Route::post($feederType . '/restoreDailyFeed', [AppFeedPlanController::class, 'restoreDailyFeed']);
    Route::post($feederType . '/dailyFeeds', [AppFeedPlanController::class, 'dailyFeeds']);
}

// Answers 404 while the firmware proxy is off. Checked per request, not here:
// it can be switched in the panel, and routes are cached.
Route::any('repository/{path}', RepositoryController::class)->where('path', '.*');

// Dismiss the "you are on plain HTTP" hint for this session. A plain POST
// rather than a Livewire call: the hint also greets the login page, which has
// no Livewire component of its own to ask.
Route::post('https-hint/dismiss', HttpsHintDismissController::class)
    ->name('https-hint.dismiss');

// Plain (non-Livewire) route so the file streams instead of being read fully
// into memory and base64-encoded through the Livewire AJAX payload.
Route::get('logs/{file}/download', LogDownloadController::class)
    ->middleware('auth')
    ->name('logs.download');

// Same reasoning as logs.download - streams straight from the disk instead
// of through Livewire's memory-buffering file-download support.
Route::get('media/download/{path}', MediaDownloadController::class)
    ->middleware('auth')
    ->where('path', '.*')
    ->name('media.download');

// Decrypted camera capture, looked up by the fileId reported via
// dev_upload_file_info_v2 (see DevUploadFileInfoV2Controller / MediaFile).
Route::get('media/file/{fileId}', MediaFileController::class)
    ->middleware('auth')
    ->name('media.file');

// Cached still-frame thumbnail (ffmpeg) for a device's camera stream.
Route::get('camera/{device}/thumbnail', CameraThumbnailController::class)
    ->middleware('auth')
    ->name('camera.thumbnail');

// Live view: the device's RTSP stream remuxed to MPEG-TS for mpegts.js. Not a
// Livewire route, so the bytes stream out instead of being buffered.
Route::get('camera/{device}/live.ts', CameraLiveController::class)
    ->middleware('auth')
    ->name('camera.live');

// Live view over WebRTC: only the signalling is relayed, the media goes straight
// from the device to the browser.
Route::post('camera/{device}/whip', [CameraWhipController::class, 'store'])
    ->middleware('auth')
    ->name('camera.whip');
Route::delete('camera/{device}/whip/{session}', [CameraWhipController::class, 'destroy'])
    ->where('session', Webrtc::SESSION_PATTERN)
    ->middleware('auth')
    ->name('camera.whip.end');

// Pan motor (devices implementing HasPtz): relays one command to the device's
// rptz server, so neither the device nor its password is exposed to the browser.
Route::post('camera/{device}/ptz', CameraPtzController::class)
    ->middleware('auth')
    ->name('camera.ptz');

// Pet discern reference photo, fetched directly by the device (see
// DevDiscernPicResource) - no auth, extensionless on purpose.
Route::get('pet/media/{id}', PetMediaController::class)
    ->name('pet.media');

// Redirect /pets/{pet}/activities and /devices/{device}/activities to unified activities page
Route::get('pets/{pet}/activities', fn ($pet) => redirect(\App\Filament\Pages\ActivitiesPage::getUrl(['pets' => [$pet]])))
    ->middleware('auth');

Route::get('devices/{device}/activities', fn ($device) => redirect(\App\Filament\Pages\ActivitiesPage::getUrl(['devices' => [$device]])))
    ->middleware('auth');

/*
 * OCI-compatible object storage emulation used by PetKit cameras.
 * Upload URL (pre-authenticated) is prefixed with `/p/{token}`; the read/domain
 * URL is not. `{object}` captures the full object path after `/o/`.
 * Answers 404 while recordings are off (checked per request, see above).
 */
Route::match(['put', 'post'], 'oci/p/{token}/n/{namespace}/b/{bucket}/o/{object}', [ObjectStorageController::class, 'put'])
    ->where('object', '.*');

Route::get('oci/n/{namespace}/b/{bucket}/o/{object}', [ObjectStorageController::class, 'get'])
    ->where('object', '.*');
