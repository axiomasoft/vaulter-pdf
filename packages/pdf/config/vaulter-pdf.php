<?php

declare(strict_types=1);

return [
    'prefix' => 'api/vaulter-pdf/v1',
    'enabled' => (bool) env('VAULTER_PDF_ENABLED', true),
    'layer_writes_enabled' => (bool) env('VAULTER_PDF_LAYER_WRITES_ENABLED', true),
    'max_layer_payload_bytes' => (int) env('VAULTER_PDF_MAX_LAYER_PAYLOAD_BYTES', 512 * 1024),
    'max_merge_payload_bytes' => (int) env('VAULTER_PDF_MAX_MERGE_PAYLOAD_BYTES', 2 * 1024 * 1024),
    'max_range_bytes' => (int) env('VAULTER_PDF_MAX_RANGE_BYTES', 4 * 1024 * 1024),
    'max_export_bytes' => (int) env('VAULTER_PDF_MAX_EXPORT_BYTES', 50 * 1024 * 1024),
    'dedup_scope' => (string) env('VAULTER_PDF_DEDUP_SCOPE', 'tenant'),
];
