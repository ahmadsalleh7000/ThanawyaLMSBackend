<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class PushDeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'in:android,ios'],
            'locale' => ['sometimes', 'in:ar,en'],
        ]);
        $accessToken = $request->user()->currentAccessToken();
        // Cookie (SPA) sessions have no token to tie the registration to.
        abort_unless($accessToken instanceof PersonalAccessToken, 409, 'Push registration requires a mobile app session.');

        // A device token moves with whoever signs in on that phone.
        PushDevice::updateOrCreate(['token' => $data['token']], [
            'user_id' => $request->user()->id,
            'personal_access_token_id' => $accessToken->id,
            'platform' => $data['platform'],
            'locale' => $data['locale'] ?? 'ar',
        ]);

        return response()->json(['message' => 'Device registered.'], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:512']]);
        PushDevice::where('user_id', $request->user()->id)->where('token', $data['token'])->delete();

        return response()->json(['message' => 'Device removed.']);
    }
}
