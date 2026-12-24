<?php

namespace App\Http\Controllers;

use App\Management\Ptz;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Relays one pan command from the live view to the device's rptz server
 * (see {@see Ptz}). A plain JSON route rather than a Livewire action, because
 * a Livewire round trip re-renders the form and would tear down the live view
 * the user is watching while they pan.
 */
class CameraPtzController extends Controller
{
    public function __construct(private readonly Ptz $ptz)
    {
    }

    public function __invoke(Request $request, Device $device): JsonResponse
    {
        $validated = $request->validate([
            'cmd' => ['required', 'string', Rule::in(Ptz::COMMANDS)],
        ]);

        $result = $this->ptz->send($device, $validated['cmd']);

        return response()->json(
            array_filter(['ok' => $result['ok'], 'error' => $result['error'] ?? null], fn($v) => $v !== null),
            $result['status'],
        );
    }
}
