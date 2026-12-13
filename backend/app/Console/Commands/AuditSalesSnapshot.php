<?php

namespace App\Console\Commands;

use App\Http\Controllers\AuditController;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

class AuditSalesSnapshot extends Command
{
    protected $signature = 'audit:sales-snapshot
                            {start : Start date (Y-m-d)}
                            {end : End date (Y-m-d)}
                            {--user-id= : Optional existing user ID to run as}';

    protected $description = 'Read-only snapshot of AuditController::sales (lite=1) summary numbers and memory/duration baseline';

    public function handle(): int
    {
        $start = (string) $this->argument('start');
        $end = (string) $this->argument('end');
        $userId = $this->option('user-id');

        $user = $userId
            ? User::find($userId)
            : User::whereHas('roles', fn ($q) => $q->whereIn('name', ['super_admin', 'audit', 'owner']))->first();

        if (!$user) {
            $this->error('No existing super_admin/audit/owner user found. Pass --user-id=<id> (read-only command, will not create users).');
            return self::FAILURE;
        }

        $request = Request::create('/api/audit/sales', 'GET', [
            'start_date' => $start,
            'end_date' => $end,
            'page' => 1,
            'lite' => 1,
            '__profile' => 1,
            'fresh' => 1,
        ]);
        $request->setUserResolver(fn () => $user);

        $t0 = microtime(true);
        $response = app(AuditController::class)->sales($request);
        $durationMs = round((microtime(true) - $t0) * 1000, 2);

        if ($response->getStatusCode() !== 200) {
            fwrite(STDERR, 'Endpoint returned HTTP ' . $response->getStatusCode() . ': ' . $response->getContent() . PHP_EOL);
            return self::FAILURE;
        }

        $data = json_decode($response->getContent(), true);
        if (!is_array($data) || !isset($data['report_summary']) || !is_array($data['report_summary'])) {
            fwrite(STDERR, 'Invalid response payload: missing report_summary.' . PHP_EOL);
            return self::FAILURE;
        }

        $summary = $data['report_summary'];
        if (!empty($summary['debug']['error']) || !array_key_exists('omset_bersih', $summary) || !array_key_exists('audit_stats', $summary)) {
            $errMsg = $summary['debug']['error'] ?? 'report_summary incomplete (missing omset_bersih/audit_stats)';
            fwrite(STDERR, 'report_summary error: ' . $errMsg . PHP_EOL);
            return self::FAILURE;
        }
        $activities = $summary['activities'] ?? [];
        unset($activities['details']);

        $profile = $summary['debug']['profile'] ?? [];
        if (is_array($profile)) {
            uasort($profile, fn ($a, $b) => ($b['duration_ms'] ?? 0) <=> ($a['duration_ms'] ?? 0));
        }

        $output = [
            'start_date' => $start,
            'end_date' => $end,
            'user_id' => $user->id,
            'duration_ms' => $durationMs,
            'peak_memory_mb' => round(memory_get_peak_usage(false) / 1048576, 2),
            'peak_memory_real_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'profile' => $profile,
            'payment_total' => $summary['payment_total'] ?? null,
            'omset_bersih' => $summary['omset_bersih'] ?? null,
            'audit_stats' => $summary['audit_stats'] ?? null,
            'total_hp_items' => $summary['debug']['total_hp_items'] ?? null,
            'total_nhp_items' => $summary['debug']['total_nhp_items'] ?? null,
            'dist_map' => $summary['dist_map'] ?? null,
            'activities' => $activities,
        ];

        $this->line(json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
