<?php

return [
    'excluded_keywords' => explode(',', env('KASARA_EXCLUDED_KEYWORDS', 'trial,anu,testing,huft,test')),
    'tv_enroll_key' => env('TV_ENROLL_KEY', ''),
    'tv_max_devices' => (int) env('TV_MAX_DEVICES', 70),
];
