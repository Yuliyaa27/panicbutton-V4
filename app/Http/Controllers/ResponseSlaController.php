<?php

namespace App\Http\Controllers;

use App\Services\FirebaseRealtimeDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ResponseSlaController extends Controller
{
    public function update(Request $request, FirebaseRealtimeDatabase $firebase): JsonResponse
    {
        abort_unless(session('web_role') === 'admin', 403);

        $validated = $request->validate([
            'threshold_minutes' => ['required', 'integer', 'in:1,3,5,10,15,30'],
        ]);

        $settings = [
            'threshold_minutes' => (int) $validated['threshold_minutes'],
            'updated_at' => (int) floor(microtime(true) * 1000),
            'updated_by' => (string) session('web_user_email', 'admin'),
        ];

        $firebase->put(
            (string) config('services.firebase.public_url', ''),
            'system_settings/response_sla',
            $settings,
        );

        return response()->json(['status' => 'success', 'settings' => $settings]);
    }
}
