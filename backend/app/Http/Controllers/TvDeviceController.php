<?php

namespace App\Http\Controllers;

use App\Models\TvDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class TvDeviceController extends Controller
{
    private const AUTO_ENROLL_ROLES = ['super_admin', 'analist'];

    /**
     * GET /api/admin/tv-devices (super_admin only)
     */
    public function index(): JsonResponse
    {
        $devices = TvDevice::with('branch:id,name')
            ->orderByDesc('last_seen_at')
            ->orderBy('name')
            ->get()
            ->map(fn (TvDevice $d) => [
                'id' => $d->id,
                'device_uuid' => $d->device_uuid,
                'name' => $d->name,
                'branch' => $d->branch ? [
                    'id' => $d->branch->id,
                    'name' => $d->branch->name,
                ] : null,
                'platform' => $d->platform,
                'status' => $d->isOnline() ? 'online' : 'offline',
                'is_revoked' => $d->is_revoked,
                'online_since' => $d->isOnline() ? $d->online_since?->setTimezone('Asia/Jakarta')->toIso8601String() : null,
                'last_seen_at' => $d->last_seen_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                'app_version' => $d->app_version,
                'current_page' => $d->current_page,
                'paired_at' => $d->paired_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            ]);

        return response()->json($devices);
    }

    /**
     * PATCH /api/admin/tv-devices/{tvDevice} (super_admin only)
     * Update TV display name and/or assigned branch.
     */
    public function update(Request $request, TvDevice $tvDevice): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $tvDevice->update($validated);
        $tvDevice->load('branch:id,name');

        return response()->json([
            'id' => $tvDevice->id,
            'name' => $tvDevice->name,
            'branch' => $tvDevice->branch ? [
                'id' => $tvDevice->branch->id,
                'name' => $tvDevice->branch->name,
            ] : null,
        ]);
    }

    /**
     * POST /api/tv/enroll (public, rate-limited)
     * Auto-enrolls a TV device without manual approval if:
     * 1. Valid TV_ENROLL_KEY (for Flutter Android TV), OR
     * 2. Valid Sanctum bearer token belonging to super_admin or analist (for Web /tv).
     *
     * Enforces TV_MAX_DEVICES (default 70) and permanently blocks revoked device_uuid.
     */
    public function enroll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_uuid' => 'required|string|max:64',
            'enroll_key' => 'nullable|string|max:128',
            'name' => 'nullable|string|max:100',
            'app_version' => 'nullable|string|max:32',
            'platform' => 'nullable|string|in:flutter,web',
        ]);

        $authorized = false;
        $enrolledByUserId = null;

        // 1. Check TV_ENROLL_KEY (constant-time compare)
        $configuredKey = (string) config('kasara.tv_enroll_key', '');
        $providedKey = (string) ($validated['enroll_key'] ?? '');
        if ($configuredKey !== '' && $providedKey !== '' && hash_equals($configuredKey, $providedKey)) {
            $authorized = true;
        }

        // 2. Fallback: Sanctum bearer token of super_admin or analist (for web /tv)
        if (!$authorized && ($bearer = $request->bearerToken())) {
            $accessToken = PersonalAccessToken::findToken($bearer);
            if ($accessToken && $accessToken->tokenable) {
                $user = $accessToken->tokenable;
                if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(self::AUTO_ENROLL_ROLES)) {
                    $authorized = true;
                    $enrolledByUserId = $user->id;
                }
            }
        }

        if (!$authorized) {
            return response()->json([
                'message' => 'Tidak diizinkan mendaftarkan TV. Login super_admin/analist atau gunakan TV_ENROLL_KEY yang valid.',
            ], 403);
        }

        $uuid = trim($validated['device_uuid']);
        $existing = TvDevice::where('device_uuid', $uuid)->first();

        // Revoked TVs may NEVER re-enroll
        if ($existing && $existing->is_revoked) {
            return response()->json([
                'code' => 'tv_revoked',
                'message' => 'Perangkat TV ini telah dicabut dan tidak dapat mendaftar ulang.',
            ], 403);
        }

        $maxDevices = max(1, (int) config('kasara.tv_max_devices', 70));
        if (!$existing) {
            $activeCount = TvDevice::where('is_revoked', false)->count();
            if ($activeCount >= $maxDevices) {
                return response()->json([
                    'message' => "Batas maksimum perangkat TV ({$maxDevices}) telah tercapai.",
                ], 429);
            }
        }

        $plainToken = 'tv_' . Str::random(48);
        $now = now();
        $platform = $validated['platform'] ?? ($enrolledByUserId ? 'web' : 'flutter');
        $defaultName = strtoupper($platform) . ' TV ' . substr($uuid, 0, 6);

        if ($existing) {
            $existing->update([
                'token_hash' => hash('sha256', $plainToken),
                'app_version' => $validated['app_version'] ?? $existing->app_version,
                'platform' => $platform,
                'online_since' => $existing->isOnline() ? ($existing->online_since ?? $now) : $now,
                'last_seen_at' => $now,
                'paired_at' => $existing->paired_at ?? $now,
            ]);
            $device = $existing;
        } else {
            $device = TvDevice::create([
                'device_uuid' => $uuid,
                'name' => trim((string) ($validated['name'] ?? '')) ?: $defaultName,
                'branch_id' => null,
                'token_hash' => hash('sha256', $plainToken),
                'is_revoked' => false,
                'app_version' => $validated['app_version'] ?? null,
                'platform' => $platform,
                'online_since' => $now,
                'last_seen_at' => $now,
                'paired_at' => $now,
                'paired_by' => $enrolledByUserId,
            ]);
        }

        return response()->json([
            'device_id' => $device->id,
            'name' => $device->name,
            'branch_id' => $device->branch_id,
            'token' => $plainToken,
            'heartbeat_interval_seconds' => 30,
        ]);
    }

    /**
     * POST /api/tv/heartbeat (authenticated via tv.auth)
     */
    public function heartbeat(Request $request): JsonResponse
    {
        /** @var TvDevice|null $device */
        $device = $request->attributes->get('tv_device');
        if (!$device) {
            return response()->json(['ok' => true, 'mode' => 'user_session']);
        }

        $validated = $request->validate([
            'current_page' => 'nullable|string|max:64',
            'app_version' => 'nullable|string|max:32',
        ]);

        $wasOnline = $device->isOnline();
        $now = now();

        $device->update([
            'online_since' => $wasOnline ? ($device->online_since ?? $now) : $now,
            'last_seen_at' => $now,
            'current_page' => $validated['current_page'] ?? $device->current_page,
            'app_version' => $validated['app_version'] ?? $device->app_version,
        ]);

        return response()->json([
            'ok' => true,
            'server_time' => $now->setTimezone('Asia/Jakarta')->toIso8601String(),
        ]);
    }

    /**
     * POST /api/tv/broadcasting/auth (authenticated via tv.auth)
     * Dedicated private Reverb channel auth for TV devices ONLY.
     * Restricts strictly to `private-tv-dashboard` and requires a non-revoked TV device token.
     */
    public function broadcastAuth(Request $request): JsonResponse
    {
        /** @var TvDevice|null $device */
        $device = $request->attributes->get('tv_device');
        if (!$device || $device->is_revoked) {
            return response()->json([
                'code' => $device?->is_revoked ? 'tv_revoked' : 'tv_token_required',
                'message' => $device?->is_revoked
                    ? 'Akses perangkat TV ini telah dicabut.'
                    : 'Channel private TV hanya dapat diakses menggunakan token perangkat TV.',
            ], 403);
        }

        $validated = $request->validate([
            'socket_id' => 'required|string|max:100',
            'channel_name' => 'required|string|max:128',
        ]);

        if ($validated['channel_name'] !== 'private-tv-dashboard') {
            return response()->json([
                'code' => 'tv_channel_forbidden',
                'message' => 'Token TV hanya diizinkan mengakses channel private-tv-dashboard.',
            ], 403);
        }

        $key = (string) config('broadcasting.connections.reverb.key', '');
        $secret = (string) config('broadcasting.connections.reverb.secret', '');
        if ($key === '' || $secret === '') {
            return response()->json([
                'code' => 'reverb_not_configured',
                'message' => 'Konfigurasi Reverb belum lengkap di server.',
            ], 503);
        }

        $signature = hash_hmac('sha256', "{$validated['socket_id']}:{$validated['channel_name']}", $secret);

        return response()->json([
            'auth' => "{$key}:{$signature}",
        ]);
    }

    /**
     * POST /api/admin/tv-devices/{tvDevice}/revoke (super_admin only)
     * Keeps token_hash (SHA-256) so subsequent requests from the revoked token
     * receive the explicit `code: "tv_revoked"` response instead of a generic 401.
     */
    public function revoke(TvDevice $tvDevice): JsonResponse
    {
        $tvDevice->update([
            'is_revoked' => true,
            'pairing_code' => null,
            'pairing_expires_at' => null,
        ]);

        return response()->json(['message' => 'Token perangkat TV berhasil dicabut.']);
    }
}
