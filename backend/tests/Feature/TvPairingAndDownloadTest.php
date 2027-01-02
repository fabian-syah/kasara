<?php

namespace Tests\Feature;

use App\Http\Controllers\TvDeviceController;
use App\Http\Controllers\TvDownloadController;
use App\Models\TvDevice;
use App\Models\TvDownloadLog;
use App\Models\TvDownloadToken;
use App\Models\TvPairingSession;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TvPairingAndDownloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('tv_download_logs');
        Schema::dropIfExists('tv_download_tokens');
        Schema::dropIfExists('tv_pairing_sessions');
        Schema::dropIfExists('tv_devices');
        Schema::dropIfExists('online_shops');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('users');

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('online_shops', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('full_name')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('online_shop_id')->nullable();
            $table->timestamps();
        });

        Schema::create('tv_devices', function (Blueprint $table) {
            $table->id();
            $table->string('device_uuid', 64)->nullable()->unique();
            $table->string('name');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('pairing_code', 12)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->boolean('is_revoked')->default(false);
            $table->string('app_version', 32)->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('current_page', 64)->nullable();
            $table->timestamp('online_since')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->unsignedBigInteger('paired_by')->nullable();
            $table->timestamps();
        });

        Schema::create('tv_pairing_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('device_uuid', 64)->index();
            $table->string('platform', 20)->default('flutter');
            $table->string('app_version', 32)->nullable();
            $table->string('pairing_code', 12)->unique();
            $table->string('pairing_secret_hash', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('assigned_branch_id')->nullable();
            $table->text('pending_token_encrypted')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tv_download_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('expires_at')->index();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tv_download_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('short_code', 16)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('downloaded_at');
            $table->timestamps();
        });
    }

    private function makeUserStub(int $id, array $roles, ?int $branchId = null, ?int $onlineShopId = null): object
    {
        return new class($id, $roles, $branchId, $onlineShopId) {
            public function __construct(
                public int $id,
                private array $roles,
                public ?int $branch_id,
                public ?int $online_shop_id,
            ) {
            }

            public function hasAnyRole($roles): bool
            {
                $list = is_array($roles) ? $roles : [$roles];
                foreach ($list as $r) {
                    if (in_array($r, $this->roles, true)) {
                        return true;
                    }
                }
                return false;
            }
        };
    }

    public function test_qr_pairing_happy_path_auto_name_and_one_time_consume(): void
    {
        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'PSTORE BATAM', 'is_active' => true],
        ]);
        $controller = new TvDeviceController();

        $createResp = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-tv-1',
            'platform' => 'web',
            'app_version' => 'web-2.0',
        ]));
        $this->assertSame(201, $createResp->getStatusCode());
        $session = $createResp->getData(true);

        // Approve by branch leader
        $approveReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $session['pairing_code'],
        ]);
        $approveReq->setUserResolver(fn () => $this->makeUserStub(10, ['leader'], 1));
        $approveResp = $controller->approvePairingSession($approveReq);
        $this->assertSame(200, $approveResp->getStatusCode());
        $approvedData = $approveResp->getData(true);
        $this->assertSame('TV PSTORE BATAM 1', $approvedData['device']['name']);
        $this->assertSame('web', $approvedData['device']['platform']);

        // Second approve MUST be rejected (used twice)
        $secondApprove = $controller->approvePairingSession($approveReq);
        $this->assertSame(409, $secondApprove->getStatusCode());
        $this->assertSame('pairing_already_used', $secondApprove->getData(true)['code']);

        // First poll receives token once
        $pollReq = Request::create('/api/tv/pairing/poll', 'POST', [
            'device_uuid' => 'uuid-tv-1',
            'pairing_code' => $session['pairing_code'],
            'pairing_secret' => $session['pairing_secret'],
        ]);
        $pollResp = $controller->pollPairingSession($pollReq);
        $this->assertSame(200, $pollResp->getStatusCode());
        $this->assertSame('approved', $pollResp->getData(true)['status']);
        $this->assertNotEmpty($pollResp->getData(true)['token']);

        // Second poll MUST fail (already consumed)
        $secondPoll = $controller->pollPairingSession($pollReq);
        $this->assertSame(409, $secondPoll->getStatusCode());
        $this->assertSame('pairing_already_used', $secondPoll->getData(true)['code']);

        // Re-pairing same device_uuid updates existing row (no duplicate)
        $create2 = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-tv-1',
            'platform' => 'web',
        ]))->getData(true);
        $approve2 = Request::create('/api/tv/pairing/approve', 'POST', ['pairing_code' => $create2['pairing_code']]);
        $approve2->setUserResolver(fn () => $this->makeUserStub(10, ['leader'], 1));
        $controller->approvePairingSession($approve2);
        $this->assertSame(1, TvDevice::count());
    }

    public function test_expired_qr_spoofed_branch_non_central_without_location_and_all_roles_allowed(): void
    {
        DB::table('branches')->insert([
            ['id' => 1, 'name' => 'BATAM', 'is_active' => true],
            ['id' => 2, 'name' => 'MEDAN', 'is_active' => true],
        ]);
        DB::table('online_shops')->insert([
            ['id' => 10, 'name' => 'SHOPEE OFFICIAL', 'is_active' => true],
        ]);
        $controller = new TvDeviceController();

        $session = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-tv-2',
            'platform' => 'flutter',
        ]))->getData(true);

        // Spoofed branch_id by branch leader/sales -> 403 branch_mismatch
        $spoofReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $session['pairing_code'],
            'branch_id' => 2,
        ]);
        $spoofReq->setUserResolver(fn () => $this->makeUserStub(11, ['sales'], 1));
        $spoofResp = $controller->approvePairingSession($spoofReq);
        $this->assertSame(403, $spoofResp->getStatusCode());
        $this->assertSame('branch_mismatch', $spoofResp->getData(true)['code']);

        // Non-central user without branch or online_shop -> 403 location_required
        $noLocReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $session['pairing_code'],
        ]);
        $noLocReq->setUserResolver(fn () => $this->makeUserStub(12, ['audit'], null, null));
        $noLocResp = $controller->approvePairingSession($noLocReq);
        $this->assertSame(403, $noLocResp->getStatusCode());
        $this->assertSame('location_required', $noLocResp->getData(true)['code']);

        // Sales role WITH branch_id is allowed and automatically assigned to its branch
        $salesReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $session['pairing_code'],
        ]);
        $salesReq->setUserResolver(fn () => $this->makeUserStub(13, ['sales'], 1));
        $salesResp = $controller->approvePairingSession($salesReq);
        $this->assertSame(200, $salesResp->getStatusCode());
        $this->assertSame(1, $salesResp->getData(true)['device']['branch']['id']);

        // toko_online role WITH online_shop_id is allowed and auto-named with shop name
        $shopSession = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-tv-shop',
            'platform' => 'web',
        ]))->getData(true);
        $shopReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $shopSession['pairing_code'],
        ]);
        $shopReq->setUserResolver(fn () => $this->makeUserStub(15, ['toko_online'], null, 10));
        $shopResp = $controller->approvePairingSession($shopReq);
        $this->assertSame(200, $shopResp->getStatusCode());
        $this->assertStringStartsWith('TV SHOPEE OFFICIAL ', $shopResp->getData(true)['device']['name']);

        // Expired QR -> 410 pairing_expired
        $expSession = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-tv-exp',
            'platform' => 'flutter',
        ]))->getData(true);
        TvPairingSession::where('pairing_code', $expSession['pairing_code'])
            ->update(['expires_at' => now()->subMinute()]);
        $expiredReq = Request::create('/api/tv/pairing/approve', 'POST', [
            'pairing_code' => $expSession['pairing_code'],
        ]);
        $expiredReq->setUserResolver(fn () => $this->makeUserStub(14, ['super_admin'], null));
        $expiredResp = $controller->approvePairingSession($expiredReq);
        $this->assertSame(410, $expiredResp->getStatusCode());
        $this->assertSame('pairing_expired', $expiredResp->getData(true)['code']);
    }

    public function test_revoked_tv_blocked_can_be_unblocked_and_max_device_limit_enforced(): void
    {
        config()->set('kasara.tv_max_devices', 1);
        DB::table('branches')->insert([['id' => 1, 'name' => 'BATAM', 'is_active' => true]]);
        $controller = new TvDeviceController();

        $revoked = TvDevice::create([
            'device_uuid' => 'uuid-revoked',
            'name' => 'TV BATAM 1',
            'branch_id' => 1,
            'is_revoked' => true,
            'platform' => 'flutter',
        ]);

        // Revoked TV rejected on createPairingSession
        $blocked = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-revoked',
            'platform' => 'flutter',
        ]));
        $this->assertSame(403, $blocked->getStatusCode());
        $this->assertSame('tv_revoked', $blocked->getData(true)['code']);

        // Unblock by super_admin allows new pairing session
        $controller->unblock($revoked);
        $this->assertFalse($revoked->fresh()->is_revoked);

        $s1 = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-revoked',
            'platform' => 'flutter',
        ]))->getData(true);
        $a1 = Request::create('/api/tv/pairing/approve', 'POST', ['pairing_code' => $s1['pairing_code'], 'branch_id' => 1]);
        $a1->setUserResolver(fn () => $this->makeUserStub(1, ['super_admin'], null));
        $this->assertSame(200, $controller->approvePairingSession($a1)->getStatusCode());

        // Second distinct TV exceeds TV_MAX_DEVICES=1 -> 429
        $s2 = $controller->createPairingSession(Request::create('/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-second',
            'platform' => 'web',
        ]))->getData(true);
        $a2 = Request::create('/api/tv/pairing/approve', 'POST', ['pairing_code' => $s2['pairing_code'], 'branch_id' => 1]);
        $a2->setUserResolver(fn () => $this->makeUserStub(1, ['super_admin'], null));
        $r2 = $controller->approvePairingSession($a2);
        $this->assertSame(429, $r2->getStatusCode());
        $this->assertSame('tv_limit_reached', $r2->getData(true)['code']);
    }

    public function test_heartbeat_rejects_non_tv_token_and_short_download_link_expiry(): void
    {
        $controller = new TvDeviceController();

        // Missing tv_device attribute -> 403 tv_token_required (never silent 200)
        $badHb = Request::create('/api/tv/heartbeat', 'POST');
        $badResp = $controller->heartbeat($badHb);
        $this->assertSame(403, $badResp->getStatusCode());
        $this->assertSame('tv_token_required', $badResp->getData(true)['code']);

        // Valid TV device heartbeat marks online
        $device = TvDevice::create([
            'device_uuid' => 'uuid-hb',
            'name' => 'TV HB 1',
            'is_revoked' => false,
            'platform' => 'flutter',
        ]);
        $goodHb = Request::create('/api/tv/heartbeat', 'POST', ['current_page' => 'dashboard', 'platform' => 'flutter']);
        $goodHb->attributes->set('tv_device', $device);
        $goodResp = $controller->heartbeat($goodHb);
        $this->assertSame(200, $goodResp->getStatusCode());
        $this->assertSame('online', $goodResp->getData(true)['status']);
        $this->assertTrue($device->fresh()->isOnline());

        // Expired short download link -> 410
        $dl = new TvDownloadController();
        TvDownloadToken::create([
            'code' => 'exp123',
            'created_by' => 1,
            'expires_at' => now()->subMinute(),
        ]);
        $expResp = $dl->downloadByCode(Request::create('/api/tv/dl/exp123', 'GET'), 'exp123');
        $this->assertSame(410, $expResp->getStatusCode());
        $this->assertSame(0, TvDownloadLog::count());
    }

    public function test_legacy_token_without_paired_by_requires_qr_reauth_and_activation_url_uses_env(): void
    {
        config()->set('kasara.tv_frontend_url', 'https://stokps.com');
        $controller = new TvDeviceController();

        // Activation URL strictly uses FRONTEND_URL config, NOT the request host
        $sessionResp = $controller->createPairingSession(Request::create('https://evil.example.com/api/tv/pairing/session', 'POST', [
            'device_uuid' => 'uuid-url-test',
            'platform' => 'flutter',
        ]));
        $this->assertSame(201, $sessionResp->getStatusCode());
        $activationUrl = $sessionResp->getData(true)['activation_url'];
        $this->assertStringStartsWith('https://stokps.com/tv/activate?code=', $activationUrl);
        $this->assertStringNotContainsString('evil.example.com', $activationUrl);

        // Legacy TV device with paired_by = null must be rejected with 403 tv_reauth_required
        $legacyToken = 'tv_legacy_enroll_key_token';
        TvDevice::create([
            'device_uuid' => 'uuid-legacy',
            'name' => 'TV Legacy',
            'token_hash' => hash('sha256', $legacyToken),
            'is_revoked' => false,
            'paired_by' => null,
            'platform' => 'flutter',
        ]);

        $middleware = new \App\Http\Middleware\AuthenticateTvDevice();
        $req = Request::create('/api/tv/dashboard', 'GET');
        $req->headers->set('Authorization', "Bearer {$legacyToken}");

        $resp = $middleware->handle($req, fn () => response()->json(['ok' => true]));
        $this->assertSame(403, $resp->getStatusCode());
        $this->assertSame('tv_reauth_required', $resp->getData(true)['code']);
    }
}
