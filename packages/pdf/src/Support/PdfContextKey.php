<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Support;

use Vaulter\Configuration\IdsOptions;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Support\Identity;

final class PdfContextKey
{
    public static function tenantId(DriveContext $context): string
    {
        $tenantId = $context->operation->tenant->id;
        if (is_string($tenantId) && $tenantId !== '') {
            return $tenantId;
        }

        return self::defaultHostKey('default');
    }

    public static function workspaceId(DriveContext $context): string
    {
        return 'drive:'.$context->operation->scope->id;
    }

    public static function subjectId(DriveContext $context): string
    {
        $ref = $context->actor->ref();
        if ($ref->id !== null && $ref->id !== '') {
            return Identity::stringify($ref->id);
        }

        return self::defaultHostKey('system');
    }

    public static function etag(string $nodeId, int $generation, int $headVersion): string
    {
        return sprintf('"%s.%d.%d"', $nodeId, $generation, $headVersion);
    }

    /**
     * Parse a strong ETag header (`"{node}.{generation}.{head_version}"`) and validate it belongs to $expectedNodeId.
     *
     * @return array{generation: int, head_version: int}|null
     */
    public static function parseEtag(string $header, string $expectedNodeId): ?array
    {
        $trimmed = trim($header);
        if (str_starts_with($trimmed, 'W/') || str_starts_with($trimmed, 'w/')) {
            return null;
        }
        if (strlen($trimmed) < 2 || $trimmed[0] !== '"' || $trimmed[-1] !== '"') {
            return null;
        }

        $inner = substr($trimmed, 1, -1);
        $prefix = $expectedNodeId.'.';
        if (!str_starts_with($inner, $prefix)) {
            return null;
        }

        $rest = substr($inner, strlen($prefix));
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', $rest, $matches) !== 1) {
            return null;
        }

        return [
            'generation' => (int) $matches[1],
            'head_version' => (int) $matches[2],
        ];
    }

    private static function defaultHostKey(string $stringFallback): string
    {
        if (app()->bound(IdsOptions::class)) {
            return match (app(IdsOptions::class)->hostKeys) {
                'bigint' => '0',
                'uuid' => '00000000-0000-0000-0000-000000000000',
                'ulid' => '00000000000000000000000000',
                default => $stringFallback,
            };
        }

        return $stringFallback;
    }
}
