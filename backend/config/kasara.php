<?php

return [
    'excluded_keywords' => explode(',', env('KASARA_EXCLUDED_KEYWORDS', 'trial,anu,testing,huft,test')),
    'tv_max_devices' => (int) env('TV_MAX_DEVICES', 70),
    'tv_frontend_url' => rtrim((string) env('FRONTEND_URL', 'https://stokps.com'), '/'),
    'tv_download_base_url' => rtrim((string) env('TV_DOWNLOAD_BASE_URL', env('APP_URL', 'https://api.stokps.com')), '/'),
    'tv_apk_path' => env('TV_APK_PATH', storage_path('app/tv-apk/kasara-tv.apk')),
    'tv_pairing_ttl_seconds' => (int) env('TV_PAIRING_TTL_SECONDS', 300),
    'tv_download_ttl_minutes' => (int) env('TV_DOWNLOAD_TTL_MINUTES', 30),
    'tv_excluded_branch_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('TV_EXCLUDED_BRANCH_IDS', '69'))),
        fn (int $id) => $id > 0
    )),
];
