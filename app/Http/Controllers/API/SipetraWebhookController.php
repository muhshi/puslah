<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SipetraProfileSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SipetraWebhookController extends Controller
{
    public function userUpdated(Request $request, SipetraProfileSyncService $syncService): JsonResponse
    {
        $configuredSecret = (string) config('services.sipetra.webhook_secret');
        $incomingSecret = (string) $request->header('X-Sipetra-Webhook-Secret', '');

        if ($configuredSecret === '' || ! hash_equals($configuredSecret, $incomingSecret)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $payload = $request->validate([
            'id' => ['required'],
            'email' => ['nullable', 'email'],
            'name' => ['nullable', 'string'],
        ]);

        $sipetraId = $payload['id'];
        $email = isset($payload['email']) ? strtolower(trim((string) $payload['email'])) : null;

        $user = User::where('sipetra_id', $sipetraId)->first();
        if (! $user && $email) {
            $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        }

        if (! $user) {
            return response()->json(['status' => 'ignored', 'reason' => 'user_not_found'], 200);
        }

        $syncService->syncFromOAuthPayload($user, $request->all());

        return response()->json([
            'status' => 'synced',
            'user_id' => $user->id,
        ]);
    }
}
