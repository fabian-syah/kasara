<?php

namespace App\Http\Controllers;

use App\Models\TvDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TvDeviceController extends Controller
{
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
                'name' => $d->name,
                'branch' => $d->branch ? [
                    'id' => $d->branch->id,
                    'name' => $d->branch->name,
                ] : null,
                'status' => $d->isOnline() ? 'online' : 'offline',
                'is_revoked' => $d->is_revoked,
                'pairing_code' => $d->paired_at ? null : $d->pairing_code,
                'pairing_expires_at' => $d->paired_at ? null : $d->pairing_expires_at?->toIso8601String(),
                'online_since' => $d->isOnline() ? $d->online_since?->setTimezone('Asia/Jakarta')->toIso8601String() : null,
                'last_seen_at' => $d->last_seen_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                'app_version' => $d->app_version,
                'current_page' => $d->current_page,
                'paired_at' => $d->paired_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            ]);

        return response()->json($devices);
    }

    /**
     * POST /api/admin/tv-devices (super_admin only)
     * Creates a TV slot with a short-lived pairing code.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $code = strtoupper(Str::random(6));
        while (TvDevice::where('pairing_code', $code)->exists()) {
            $code = strtoupper(Str::random(6));
        }

        $device = TvDevice::create([
            'name' => $validated['name'],
            'branch_id' => $validated['branch_id'] ?? null,
            'pairing_code' => $code,
            'pairing_expires_at' => now()->addMinutes(15),
            'is_revoked' => false,
            'paired_by' => $request->user()?->id,
        ]);

        return response()->json([
            'id' => $device->id,
            'name' => $device->name,
            'branch_id' => $device->branch_id,
            'pairing_code' => $device->pairing_code,
            'pairing_expires_at' => $device->pairing_expires_at?->toIso8601String(),
        ], 201);
    }

    /**
     * POST /api/tv/pair (public, rate-limited)
     * Exchanges a valid pairing code for a read-only bearer token (shown once).
     */
    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pairing_code' => 'required|string|max:12',
            'app_version' => 'nullable|string|max:32',
        ]);

        $device = TvDevice::where('pairing_code', strtoupper(trim($validated['pairing_code'])))
            ->where('is_revoked', false)
            ->first();

        if (!$device || ($device->pairing_expires_at && $device->pairing_expires_at->isPast())) {
            return response()->json(['message' => 'Kode pairing tidak valid atau sudah kedaluwarsa.'], 422);
        }

        $plainToken = 'tv_' . Str::random(48);
        $now = now();

        $device->update([
            'token_hash' => hash('sha256', $plainToken),
            'pairing_code' => null,
            'pairing_expires_at' => null,
            'paired_at' => $now,
            'online_since' => $now,
            'last_seen_at' => $now,
            'app_version' => $validated['app_version'] ?? $device->app_version,
        ]);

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
     * POST /api/admin/tv-devices/{tvDevice}/revoke (super_admin only)
     */
    public function revoke(TvDevice $tvDevice): JsonResponse
    {
        $tvDevice->update([
            'is_revoked' => true,
            'token_hash' => null,
            'pairing_code' => null,
            'pairing_expires_at' => null,
        ]);

        return response()->json(['message' => 'Token perangkat TV berhasil dicabut.']);
    }
}
