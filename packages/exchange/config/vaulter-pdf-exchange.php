<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('VAULTER_PDF_EXCHANGE_ENABLED', false),
    'profile_id' => env('VAULTER_PDF_EXCHANGE_PROFILE_ID'),
    'manifest_path' => env('VAULTER_PDF_EXCHANGE_MANIFEST_PATH'),
    'engine_build_sha256' => (string) env('VAULTER_PDF_EXCHANGE_ENGINE_SHA256', ''),
    'template_sha256' => (string) env('VAULTER_PDF_EXCHANGE_TEMPLATE_SHA256', ''),
    'locale' => env('VAULTER_PDF_EXCHANGE_LOCALE'),
    'fonts' => [],
];
