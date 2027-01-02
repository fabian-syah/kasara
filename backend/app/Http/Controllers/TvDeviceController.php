<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\TvDevice;
use App\Models\TvPairingSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TvDeviceController extends Controller
{
    public const CENTRAL_ROLES = ['super_admin', 'analist'];

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * GET /api/admin/tv-devices (super_admin only)
     */
    public function index(): JsonResponse
    {
        $devices = TvDevice::with([
            'branch:id,name',
            'pairedByUser:id,name,full_name',
        ])
            ->orderByDesc('last_seen_at')
            ->orderBy('name')
            ->get()
            ->map(function (TvDevice $d) {
                $isOnline = $d->isOnline();
                return [
                    'id' => $d->id,
                    'device_uuid' => $d->device_uuid,
                    'name' => $d->name,
                    'branch' => $d->branch ? [
                        'id' => $d->branch->id,
                        'name' => $d->branch->name,
                    ] : null,
                    'platform' => TvDevice::normalizePlatform($d->platform, $d->paired_by !== null),
                    'status' => $isOnline ? 'online' : 'offline',
                    'is_revoked' => $d->is_revoked,
                    'online_since' => $isOnline ? $d->online_since?->setTimezone('Asia/Jakarta')->toIso8601String() : null,
                    'last_seen_at' => $d->last_seen_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                    'app_version' => $d->app_version,
                    'current_page' => $d->current_page,
                    'paired_at' => $d->paired_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                    'paired_by' => $d->pairedByUser ? [
                        'id' => $d->pairedByUser->id,
                        'name' => $d->pairedByUser->full_name ?: $d->pairedByUser->name,
                    ] : null,
                ];
            });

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
     * POST /api/tv/pairing/session (public, rate-limited per device_uuid)
     * Creates a one-time expiring QR pairing session for Flutter or Web TV.
     */
    public function createPairingSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_uuid' => 'required|string|max:64',
            'platform' => 'nullable|string|in:flutter,web',
            'app_version' => 'nullable|string|max:32',
        ]);

        $uuid = trim($validated['device_uuid']);
        $existing = TvDevice::where('device_uuid', $uuid)->first();
        if ($existing && $existing->is_revoked) {
            return response()->json([
                'code' => 'tv_revoked',
                'message' => 'Akses perangkat TV ini telah dicabut. Hubungi super_admin untuk membuka blokir.',
            ], 403);
        }

        // Invalidate any previous unconsumed sessions for this same device
        TvPairingSession::where('device_uuid', $uuid)
            ->whereNull('consumed_at')
            ->update(['expires_at' => now()->subSecond()]);

        $platform = TvDevice::normalizePlatform($validated['platform'] ?? null, false);
        $ttl = max(60, (int) config('kasara.tv_pairing_ttl_seconds', 300));
        $pairingCode = $this->generatePairingCode();
        $pairingSecret = Str::random(48);
        $expiresAt = now()->addSeconds($ttl);

        TvPairingSession::create([
            'device_uuid' => $uuid,
            'platform' => $platform,
            'app_version' => $validated['app_version'] ?? null,
            'pairing_code' => $pairingCode,
            'pairing_secret_hash' => hash('sha256', $pairingSecret),
            'expires_at' => $expiresAt,
        ]);

        $frontendBase = rtrim((string) config('kasara.tv_frontend_url', 'https://stokps.com'), '/');
        if (str_ends_with($frontendBase, '/api')) {
            $frontendBase = substr($frontendBase, 0, -4);
        }
        $activationUrl = "{$frontendBase}/tv/activate?code={$pairingCode}";

        return response()->json([
            'pairing_code' => $pairingCode,
            'pairing_secret' => $pairingSecret,
            'platform' => $platform,
            'expires_at' => $expiresAt->setTimezone('Asia/Jakarta')->toIso8601String(),
            'ttl_seconds' => $ttl,
            'poll_interval_seconds' => 3,
            'activation_url' => $activationUrl,
        ], 201);
    }

    /**
     * GET /api/tv/pairing/session/{code} (any authenticated Sanctum user)
     * Returns metadata for the mobile /tv/activate confirmation screen.
     */
    public function getPairingSessionInfo(Request $request, string $code): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Silakan login terlebih dahulu.'], 401);
        }

        $isCentral = method_exists($user, 'hasAnyRole') && $user->hasAnyRole(self::CENTRAL_ROLES);
        $userBranchId = $user->branch_id ?? null;
        $userOnlineShopId = $user->online_shop_id ?? null;

        if (!$isCentral && !$userBranchId && !$userOnlineShopId) {
            return response()->json([
                'code' => 'location_required',
                'message' => 'Akun Anda belum memiliki cabang atau toko online sehingga tidak dapat menghubungkan TV.',
            ], 403);
        }

        $normalizedCode = strtoupper(trim($code));
        $session = TvPairingSession::where('pairing_code', $normalizedCode)->first();
        if (!$session) {
            return response()->json([
                'code' => 'pairing_not_found',
                'message' => 'Kode aktivasi TV tidak ditemukan.',
            ], 404);
        }

        if ($session->isConsumed()) {
            return response()->json([
                'code' => 'pairing_already_used',
                'message' => 'Kode aktivasi ini sudah pernah digunakan.',
            ], 409);
        }

        if ($session->isApproved()) {
            return response()->json([
                'code' => 'pairing_already_used',
                'message' => 'Kode aktivasi ini sudah dihubungkan.',
            ], 409);
        }

        if ($session->isExpired()) {
            return response()->json([
                'code' => 'pairing_expired',
                'message' => 'Kode QR sudah kedaluwarsa. Scan ulang QR terbaru dari layar TV.',
            ], 410);
        }

        $assignedBranch = null;
        $assignedLocationLabel = null;
        if (!$isCentral) {
            if ($userBranchId) {
                $b = DB::table('branches')->select('id', 'name')->where('id', $userBranchId)->first();
                $assignedBranch = $b ? ['id' => $b->id, 'name' => $b->name] : null;
                $assignedLocationLabel = $b?->name;
            } elseif ($userOnlineShopId) {
                $s = DB::table('online_shops')->select('id', 'name')->where('id', $userOnlineShopId)->first();
                $assignedLocationLabel = $s?->name;
            }
        }

        $branches = $isCentral
            ? DB::table('branches')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            : [];

        return response()->json([
            'pairing_code' => $session->pairing_code,
            'platform' => TvDevice::normalizePlatform($session->platform),
            'platform_label' => TvDevice::normalizePlatform($session->platform) === 'web'
                ? 'Web Browser (/tv)'
                : 'Android TV (Flutter)',
            'app_version' => $session->app_version,
            'expires_at' => $session->expires_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'can_choose_branch' => $isCentral,
            'assigned_branch' => $assignedBranch,
            'assigned_location_label' => $assignedLocationLabel,
            'branches' => $branches,
        ]);
    }

    /**
     * POST /api/tv/pairing/approve (any authenticated Sanctum user)
     * Approves a pairing QR session. Branch/location is derived strictly from the user's role/account
     * on the backend (client branch_id is only allowed for super_admin / analist).
     */
    public function approvePairingSession(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Silakan login terlebih dahulu.'], 401);
        }

        $isCentral = method_exists($user, 'hasAnyRole') && $user->hasAnyRole(self::CENTRAL_ROLES);
        $userBranchId = $user->branch_id ?? null;
        $userOnlineShopId = $user->online_shop_id ?? null;

        if (!$isCentral && !$userBranchId && !$userOnlineShopId) {
            return response()->json([
                'code' => 'location_required',
                'message' => 'Akun Anda belum memiliki cabang atau toko online sehingga tidak dapat menghubungkan TV.',
            ], 403);
        }

        $validated = $request->validate([
            'pairing_code' => 'required|string|max:12',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        // Enforce branch/location scoping strictly by role
        $autoNameLabel = null;
        if (!$isCentral) {
            if (array_key_exists('branch_id', $validated) && $validated['branch_id'] !== null) {
                if (!$userBranchId || (int) $validated['branch_id'] !== (int) $userBranchId) {
                    return response()->json([
                        'code' => 'branch_mismatch',
                        'message' => 'Anda hanya dapat menghubungkan TV ke cabang atau toko akun Anda sendiri.',
                    ], 403);
                }
            }
            $branchId = $userBranchId ? (int) $userBranchId : null;
            if (!$branchId && $userOnlineShopId) {
                $shop = DB::table('online_shops')->select('id', 'name')->where('id', $userOnlineShopId)->first();
                $autoNameLabel = $shop?->name;
            }
        } else {
            $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        }

        $normalizedCode = strtoupper(trim($validated['pairing_code']));

        return DB::transaction(function () use ($normalizedCode, $branchId, $autoNameLabel, $user) {
            /** @var TvPairingSession|null $session */
            $session = TvPairingSession::where('pairing_code', $normalizedCode)
                ->lockForUpdate()
                ->first();

            if (!$session) {
                return response()->json([
                    'code' => 'pairing_not_found',
                    'message' => 'Kode aktivasi TV tidak ditemukan.',
                ], 404);
            }

            if ($session->isConsumed() || $session->isApproved()) {
                return response()->json([
                    'code' => 'pairing_already_used',
                    'message' => 'Kode aktivasi ini sudah pernah digunakan.',
                ], 409);
            }

            if ($session->isExpired()) {
                return response()->json([
                    'code' => 'pairing_expired',
                    'message' => 'Kode QR sudah kedaluwarsa. Scan ulang QR terbaru dari layar TV.',
                ], 410);
            }

            $existing = TvDevice::where('device_uuid', $session->device_uuid)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->is_revoked) {
                return response()->json([
                    'code' => 'tv_revoked',
                    'message' => 'Perangkat TV ini sedang diblokir/dicabut. Hubungi super_admin untuk membuka blokir.',
                ], 403);
            }

            $maxDevices = max(1, (int) config('kasara.tv_max_devices', 70));
            if (!$existing) {
                $activeCount = TvDevice::where('is_revoked', false)->count();
                if ($activeCount >= $maxDevices) {
                    return response()->json([
                        'code' => 'tv_limit_reached',
                        'message' => "Batas maksimum perangkat TV ({$maxDevices}) telah tercapai.",
                    ], 429);
                }
            }

            $branch = $branchId !== null
                ? DB::table('branches')->select('id', 'name')->where('id', $branchId)->first()
                : null;
            $labelForName = $branch?->name ?? $autoNameLabel;
            $platform = TvDevice::normalizePlatform($session->platform, true);
            $plainToken = 'tv_' . Str::random(48);
            $now = now();

            if ($existing) {
                $name = $existing->name ?: TvDevice::nextAutoName($branch?->id, $labelForName);
                $existing->update([
                    'name' => $name,
                    'branch_id' => $branch?->id,
                    'token_hash' => hash('sha256', $plainToken),
                    'platform' => $platform,
                    'app_version' => $session->app_version ?? $existing->app_version,
                    'online_since' => $existing->isOnline() ? ($existing->online_since ?? $now) : $now,
                    'last_seen_at' => $now,
                    'paired_at' => $now,
                    'paired_by' => $user->id,
                ]);
                $device = $existing;
            } else {
                $autoName = TvDevice::nextAutoName($branch?->id, $labelForName);
                $device = TvDevice::create([
                    'device_uuid' => $session->device_uuid,
                    'name' => $autoName,
                    'branch_id' => $branch?->id,
                    'token_hash' => hash('sha256', $plainToken),
                    'is_revoked' => false,
                    'platform' => $platform,
                    'app_version' => $session->app_version,
                    'online_since' => $now,
                    'last_seen_at' => $now,
                    'paired_at' => $now,
                    'paired_by' => $user->id,
                ]);
            }

            $session->update([
                'approved_at' => $now,
                'approved_by' => $user->id,
                'assigned_branch_id' => $branch?->id,
                'pending_token_encrypted' => Crypt::encryptString($plainToken),
            ]);

            return response()->json([
                'message' => 'TV berhasil dihubungkan.',
                'device' => [
                    'id' => $device->id,
                    'name' => $device->name,
                    'branch' => $branch ? ['id' => $branch->id, 'name' => $branch->name] : null,
                    'platform' => $device->platform,
                    'paired_at' => $device->paired_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                ],
            ]);
        });
    }

    /**
     * POST /api/tv/pairing/poll (public, rate-limited PER PAIRING SESSION, not per IP)
     * Releases the read-only TV token strictly ONCE to the TV holding the matching pairing_secret.
     */
    public function pollPairingSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_uuid' => 'required|string|max:64',
            'pairing_code' => 'required|string|max:12',
            'pairing_secret' => 'required|string|max:128',
        ]);

        $uuid = trim($validated['device_uuid']);
        $code = strtoupper(trim($validated['pairing_code']));
        $secretHash = hash('sha256', $validated['pairing_secret']);

        return DB::transaction(function () use ($uuid, $code, $secretHash) {
            /** @var TvPairingSession|null $session */
            $session = TvPairingSession::where('pairing_code', $code)
                ->lockForUpdate()
                ->first();

            if (!$session
                || !hash_equals($session->pairing_secret_hash, $secretHash)
                || $session->device_uuid !== $uuid) {
                return response()->json([
                    'code' => 'pairing_invalid',
                    'message' => 'Sesi aktivasi TV tidak valid.',
                ], 403);
            }

            if ($session->isConsumed()) {
                return response()->json([
                    'code' => 'pairing_already_used',
                    'message' => 'Sesi aktivasi ini sudah dipakai.',
                ], 409);
            }

            if ($session->isExpired()) {
                return response()->json([
                    'code' => 'pairing_expired',
                    'message' => 'Sesi aktivasi sudah kedaluwarsa.',
                ], 410);
            }

            if (!$session->isApproved() || !$session->pending_token_encrypted) {
                return response()->json([
                    'status' => 'pending',
                    'expires_at' => $session->expires_at?->setTimezone('Asia/Jakarta')->toIso8601String(),
                ]);
            }

            $device = TvDevice::where('device_uuid', $uuid)->first();
            if (!$device || $device->is_revoked) {
                return response()->json([
                    'code' => 'tv_revoked',
                    'message' => 'Akses perangkat TV ini telah dicabut.',
                ], 403);
            }

            $plainToken = Crypt::decryptString($session->pending_token_encrypted);

            $now = now();
            $session->update([
                'consumed_at' => $now,
                'pending_token_encrypted' => null,
            ]);

            $device->update([
                'online_since' => $now,
                'last_seen_at' => $now,
            ]);

            return response()->json([
                'status' => 'approved',
                'device_id' => $device->id,
                'name' => $device->name,
                'branch_id' => $device->branch_id,
                'platform' => TvDevice::normalizePlatform($device->platform, true),
                'token' => $plainToken,
                'heartbeat_interval_seconds' => 30,
            ]);
        });
    }

    /**
     * POST /api/tv/heartbeat (authenticated via tv.auth)
     */
    public function heartbeat(Request $request): JsonResponse
    {
        /** @var TvDevice|null $device */
        $device = $request->attributes->get('tv_device');
        if (!$device) {
            Log::warning('TV heartbeat rejected: missing tv_device attribute', [
                'ip' => $request->ip(),
                'user_id' => $request->user()?->id,
            ]);
            return response()->json([
                'code' => 'tv_token_required',
                'message' => 'Heartbeat hanya menerima token perangkat TV.',
            ], 403);
        }

        $validated = $request->validate([
            'current_page' => 'nullable|string|max:64',
            'app_version' => 'nullable|string|max:32',
            'platform' => 'nullable|string|in:flutter,web',
        ]);

        $wasOnline = $device->isOnline();
        $now = now();

        $device->update([
            'online_since' => $wasOnline ? ($device->online_since ?? $now) : $now,
            'last_seen_at' => $now,
            'current_page' => $validated['current_page'] ?? $device->current_page,
            'app_version' => $validated['app_version'] ?? $device->app_version,
            'platform' => $validated['platform'] ?? TvDevice::normalizePlatform($device->platform, $device->paired_by !== null),
        ]);

        return response()->json([
            'ok' => true,
            'status' => 'online',
            'online_since' => $device->online_since?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'last_seen_at' => $now->setTimezone('Asia/Jakarta')->toIso8601String(),
            'server_time' => $now->setTimezone('Asia/Jakarta')->toIso8601String(),
        ]);
    }

    /**
     * POST /api/tv/broadcasting/auth (authenticated via tv.auth)
     * Dedicated private Reverb channel auth for TV devices ONLY.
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

    /**
     * POST /api/admin/tv-devices/{tvDevice}/unblock (super_admin only)
     * Unblocks a revoked TV so it can re-activate cleanly via QR.
     */
    public function unblock(TvDevice $tvDevice): JsonResponse
    {
        $tvDevice->update([
            'is_revoked' => false,
            'token_hash' => null,
            'pairing_code' => null,
            'pairing_expires_at' => null,
        ]);

        return response()->json(['message' => 'Blokir perangkat TV dibuka. Silakan aktivasi ulang lewat QR.']);
    }

    private function generatePairingCode(int $length = 8): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }
        } while (TvPairingSession::where('pairing_code', $code)->exists());

        return $code;
    }
}
