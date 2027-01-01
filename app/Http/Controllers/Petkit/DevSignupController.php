<?php

namespace App\Http\Controllers\Petkit;

use Throwable;
use App\Http\Controllers\Controller;
use App\Http\Resources\DevSignupResource;
use App\Models\Device;
use App\Petkit\ProvisioningRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DevSignupController extends Controller
{

    public function __invoke(string $deviceType, Request $request)
    {


        $existing = Device::where('serial_number', $request->get('sn'))->first();

        // Gen2 D4H2 (Axera AX620Q) uses the same /6/d4h/* endpoints as D4H
        // gen1, but its signup GET carries a non-empty camelCase `chipId`
        // (and hardware revision) where the gen1 D4H Solo sends none.
        $isD4h2Signup = ($deviceType === 'd4h' && filled($request->query('chipId') ?? $request->input('chipId')))
            || ($deviceType === 'd4h' && (int) $request->get('hardware', 0) >= 2)
            || ($deviceType === 'd4h2')
            || ($existing && $existing->isD4h2());

        $update = [
            'firmware' => $request->get('firmware'),
            'hardware' => $request->filled('hardware') ? (int) $request->get('hardware') : ($existing?->hardware),
            'model_code' => $isD4h2Signup ? 1 : (int) ($existing?->model_code ?? 0),
            'mac' => $request->get('mac'),
            // UTC offset in hours (DST-aware) of the device's reported locale
            // (e.g. America/Los_Angeles), falling back to APP_TIMEZONE.
            'timezone' => (function ($tz) {
                try { return \Carbon\Carbon::now($tz)->utcOffset() / 60; }
                catch (\Throwable) { return \Carbon\Carbon::now(config('app.timezone'))->utcOffset() / 60; }
            })((string) $request->get('locale')),
            'locale' => $request->get('locale'),
            'bt_mac' => $request->get('bt_mac'),
            'ap_mac' => $request->get('ap_mac'),
            'chip_id' => $request->query('chipId') ?? $request->input('chipId') ?? $request->get('chipid'),
            'device_type' => $deviceType,
        ];

        Log::info('[Device] Sign-up received', ['serial' => $request->get('sn'), ...$update]);

        if($request->get('id')) {
            $update['petkit_id'] = $request->get('id');
        }

        // Everything from here on is wrapped: a device that gets a 500 back from
        // its sign-up has no id, no secret and no way to report the problem, so
        // it goes quiet. It gets an answer it can parse; the details stay in
        // our log, as this endpoint is open to anyone.
        try {
            /** @var Device $device */
            $device = Device::updateOrCreate([
                'serial_number' => $request->get('sn'),
            ], $update);

            // First sight of a device we set up over BLE from the panel: flag it
            // so the heartbeat starts its telnetd. The browser recorded the MAC
            // it saw advertised; match it against either address the device just
            // reported, and consume the mark so a later re-signup does not
            // re-arm telnet.
            // First sight of a device the panel is provisioning: flag it, so the
            // heartbeat starts its telnetd and the wizard knows which device its
            // run turned out to be about.
            ProvisioningRegistry::adopt($device);

            if (empty($device->secret) || empty($device->mqtt_subdomain)) {
                $device->update([
                    'secret' => $device->secret ?: Str::substr(md5(Str::random(16)), 0, 16),
                    'mqtt_subdomain' => $device->mqtt_subdomain ?: 'localkit',
                ]);
            }

            $device->update([
                'configuration' => $device->configuration()->toArray(),
            ]);

            $device->refresh();

            return new DevSignupResource($device);
        } catch (Throwable $e) {
            Log::error('[Device] Sign-up failed', [
                'serial' => $request->get('sn'),
                'device_type' => $deviceType,
                'exception' => $e,
            ]);

            return new JsonResponse(['result' => 'error', 'message' => 'Sign-up failed']);
        }
    }
}
