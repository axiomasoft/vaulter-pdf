<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Types;

use Packman\Attributes\Api;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;
use Vaulter\Pdf\Support\CanonicalJson;

#[Api(since: '1.0')]
final readonly class PdfDocumentCodec implements DocumentCodec
{
    public const int MAX_SIZE_BYTES = 2 * 1024 * 1024;

    public static function blank(): PdfDocumentContent
    {
        return new PdfDocumentContent([
            'schema_version' => 1,
            'kind' => 'vaulter/pdf',
            'original_revision_id' => '',
            'original_sha256' => '',
            'marks' => [],
            'fields' => [],
        ]);
    }

    /**
     * @param array<string, mixed> $raw
     */
    public function decode(array $raw, int $schemaVersion): DocumentContent
    {
        if ($schemaVersion < 1) {
            throw new InvalidDocumentContentException('PDF document schema version must be >= 1.');
        }

        $marks = $raw['marks'] ?? [];
        $fields = $raw['fields'] ?? [];
        if (!is_array($marks) || !is_array($fields)) {
            throw new InvalidDocumentContentException('PDF document marks and fields must be arrays.');
        }

        $revisionId = $raw['original_revision_id'] ?? '';
        $sha256 = $raw['original_sha256'] ?? '';
        if (!is_string($revisionId) || !is_string($sha256)) {
            throw new InvalidDocumentContentException('PDF document revision metadata must be strings.');
        }
        if ($sha256 !== '' && preg_match('/^[0-9a-f]{64}$/', strtolower($sha256)) !== 1) {
            throw new InvalidDocumentContentException('PDF document original_sha256 must be a 64-character hex digest.');
        }

        $payload = [
            'schema_version' => $schemaVersion,
            'kind' => PdfDocumentType::KEY,
            'original_revision_id' => $revisionId,
            'original_sha256' => strtolower($sha256),
            'marks' => $marks,
            'fields' => $fields,
        ];

        $encoded = CanonicalJson::encode($payload);
        if (strlen($encoded) > self::MAX_SIZE_BYTES) {
            throw new InvalidDocumentContentException('PDF document payload exceeds maximum size.');
        }

        return new PdfDocumentContent($payload);
    }

    public function maxSizeBytes(): int
    {
        return self::MAX_SIZE_BYTES;
    }
}
