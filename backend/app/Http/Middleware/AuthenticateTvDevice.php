<?php

namespace App\Http\Middleware;

use App\Models\TvDevice;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates read-only TV endpoints via either:
 * 1. Paired TV device bearer token (read-only, revocable), or
 * 2. Authenticated Sanctum user token (for web dashboard previews / super_admin).
 */
class AuthenticateTvDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if (!$bearer) {
            return response()->json(['message' => 'Unauthenticated TV device.'], 401);
        }

        // 1. Check read-only paired TV device token first (including revoked check)
        $hash = hash('sha256', $bearer);
        $device = TvDevice::where('token_hash', $hash)->first();

        if ($device) {
            if ($device->is_revoked) {
                return response()->json([
                    'code' => 'tv_revoked',
                    'message' => 'Akses perangkat TV ini telah dicabut.',
                ], 403);
            }

            if ($device->paired_by === null) {
                return response()->json([
                    'code' => 'tv_reauth_required',
                    'message' => 'Aktivasi lama tidak lagi berlaku. Silakan scan ulang kode QR di layar TV.',
                ], 403);
            }

            $request->attributes->set('tv_device', $device);
            return $next($request);
        }

        // 2. Fallback: valid Sanctum user token ONLY for roles allowed to view all-branch revenue
        $accessToken = PersonalAccessToken::findToken($bearer);
        if ($accessToken && $accessToken->tokenable) {
            $user = $accessToken->tokenable;
            $allowedRoles = ['super_admin', 'analist'];

            if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole($allowedRoles)) {
                $request->setUserResolver(fn () => $user);
                return $next($request);
            }

            return response()->json([
                'code' => 'tv_forbidden',
                'message' => 'Forbidden. Role Anda tidak berhak mengakses omset semua cabang TV.',
            ], 403);
        }

        return response()->json([
            'code' => 'tv_unauthenticated',
            'message' => 'Invalid or missing TV token.',
        ], 401);
    }
}
