<?php

namespace App\Http\Controllers;

use App\Models\TvDownloadLog;
use App\Models\TvDownloadToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TvDownloadController extends Controller
{
    private const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private function apkPath(): string
    {
        return (string) config('kasara.tv_apk_path', storage_path('app/tv-apk/kasara-tv.apk'));
    }

    /**
     * GET /api/tv/download/info (auth:sanctum, all logged-in roles)
     */
    public function info(): JsonResponse
    {
        $path = $this->apkPath();
        $exists = is_file($path) && is_readable($path);

        return response()->json([
            'available' => $exists,
            'filename' => 'kasara-tv.apk',
            'size_bytes' => $exists ? filesize($path) : 0,
            'updated_at' => $exists ? date('c', filemtime($path)) : null,
            'short_link_ttl_minutes' => (int) config('kasara.tv_download_ttl_minutes', 30),
        ]);
    }

    /**
     * GET /api/tv/download (auth:sanctum, rate-limited)
     */
    public function download(Request $request): BinaryFileResponse|JsonResponse
    {
        $path = $this->apkPath();
        if (!is_file($path) || !is_readable($path)) {
            return response()->json([
                'message' => 'File APK Kasara TV belum tersedia di server.',
            ], 404);
        }

        $user = $request->user();
        TvDownloadLog::create([
            'user_id' => $user?->id,
            'created_by' => $user?->id,
            'short_code' => null,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'downloaded_at' => now(),
        ]);

        return response()->download($path, 'kasara-tv.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * POST /api/tv/download/short-link (auth:sanctum, rate-limited)
     * Generates a 30-minute short link suitable for typing into Android TV Downloader.
     */
    public function createShortLink(Request $request): JsonResponse
    {
        $path = $this->apkPath();
        if (!is_file($path) || !is_readable($path)) {
            return response()->json([
                'message' => 'File APK Kasara TV belum tersedia di server.',
            ], 404);
        }

        $ttlMinutes = max(1, (int) config('kasara.tv_download_ttl_minutes', 30));
        $code = $this->generateShortCode(6);
        $expiresAt = now()->addMinutes($ttlMinutes);

        TvDownloadToken::create([
            'code' => $code,
            'created_by' => $request->user()->id,
            'expires_at' => $expiresAt,
        ]);

        $baseUrl = rtrim((string) config('kasara.tv_download_base_url', 'https://api.stokps.com'), '/');
        if (str_ends_with($baseUrl, '/api')) {
            $baseUrl = substr($baseUrl, 0, -4);
        }
        $url = "{$baseUrl}/api/tv/dl/{$code}";

        return response()->json([
            'code' => $code,
            'url' => $url,
            'expires_at' => $expiresAt->setTimezone('Asia/Jakarta')->toIso8601String(),
            'ttl_minutes' => $ttlMinutes,
        ], 201);
    }

    /**
     * GET /api/tv/dl/{code} (public, rate-limited; for Android TV Downloader)
     */
    public function downloadByCode(Request $request, string $code): BinaryFileResponse|JsonResponse
    {
        $normalized = strtolower(trim($code));
        $token = TvDownloadToken::where('code', $normalized)->first();

        if (!$token) {
            return response()->json([
                'code' => 'download_link_not_found',
                'message' => 'Link unduhan tidak ditemukan.',
            ], 404);
        }

        if ($token->isExpired()) {
            return response()->json([
                'code' => 'download_link_expired',
                'message' => 'Link unduhan sudah kedaluwarsa. Buat link baru dari aplikasi web.',
            ], 410);
        }

        $path = $this->apkPath();
        if (!is_file($path) || !is_readable($path)) {
            return response()->json([
                'message' => 'File APK Kasara TV belum tersedia di server.',
            ], 404);
        }

        $now = now();
        $token->increment('download_count');
        $token->update(['last_downloaded_at' => $now]);

        TvDownloadLog::create([
            'user_id' => null,
            'created_by' => $token->created_by,
            'short_code' => $token->code,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'downloaded_at' => $now,
        ]);

        return response()->download($path, 'kasara-tv.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * GET /api/tv/app-version (public, rate-limited; for Flutter TV in-app updater)
     */
    public function appVersion(): JsonResponse
    {
        $path = $this->apkPath();
        $exists = is_file($path) && is_readable($path);
        $sizeBytes = $exists ? (int) filesize($path) : 0;
        $mtime = $exists ? (int) filemtime($path) : 0;

        $sha256 = null;
        if ($exists) {
            $cacheKey = "tv_apk_sha256:{$mtime}:{$sizeBytes}";
            $sha256 = Cache::remember($cacheKey, now()->addDays(7), fn () => hash_file('sha256', $path));
        }

        $baseUrl = rtrim((string) config('kasara.tv_download_base_url', 'https://api.stokps.com'), '/');
        if (str_ends_with($baseUrl, '/api')) {
            $baseUrl = substr($baseUrl, 0, -4);
        }

        return response()->json([
            'available' => $exists,
            'version_code' => (int) config('kasara.tv_app_version_code', 1),
            'version_name' => (string) config('kasara.tv_app_version_name', '1.0.0'),
            'force_update' => (bool) config('kasara.tv_app_force_update', false),
            'release_notes' => (string) config('kasara.tv_app_release_notes', ''),
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'download_url' => $exists ? "{$baseUrl}/api/tv/app-apk" : null,
            'updated_at' => $exists ? date('c', $mtime) : null,
        ]);
    }

    /**
     * GET /api/tv/app-apk (public, rate-limited; direct APK stream for Flutter TV in-app updater)
     */
    public function downloadLatestApk(Request $request): BinaryFileResponse|JsonResponse
    {
        $path = $this->apkPath();
        if (!is_file($path) || !is_readable($path)) {
            return response()->json([
                'message' => 'File APK Kasara TV belum tersedia di server.',
            ], 404);
        }

        TvDownloadLog::create([
            'user_id' => null,
            'created_by' => null,
            'short_code' => 'auto-update',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'downloaded_at' => now(),
        ]);

        return response()->download($path, 'kasara-tv.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function generateShortCode(int $length = 6): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;
        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }
        } while (TvDownloadToken::where('code', $code)->exists());

        return $code;
    }
}
