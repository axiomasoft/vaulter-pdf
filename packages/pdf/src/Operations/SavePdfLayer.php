<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Api;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Pdf\Data\PdfProblem;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Support\CanonicalJson;
use Vaulter\Pdf\Support\DbRow;
use Vaulter\Pdf\Support\PdfContextKey;
use Vaulter\Schema\SchemaHelpers;

/**
 * Persists PDF annotation and AcroForm layer revisions into PostgreSQL/SQLite inside
 * VaulterDatabase::transaction(), enforcing server-side authorization, optimistic concurrency,
 * and SHA-256 payload-digest idempotency.
 */
#[Api(since: '1.0')]
final readonly class SavePdfLayer
{
    /** @var list<string> */
    public const array ALLOWED_KINDS = ['highlight', 'underline', 'note', 'reply', 'form'];

    public const int MAX_BODY_BYTES = 64 * 1024;

    public function __construct(
        private VaulterDatabase $database,
        private SchemaHelpers $schema,
        private PdfAccessPolicy $policy,
    ) {}

    /**
     * @param array{
     *   workspace_id?: string,
     *   resource_id: string,
     *   original_revision_id: string,
     *   original_sha256: string,
     *   layer_id?: string,
     *   expected_version: int,
     *   expected_generation?: int,
     *   event_id: string,
     *   mark_id: string,
     *   expected_mark_version?: int,
     *   kind: string,
     *   page: int,
     *   rect_pt: array{0: float|int, 1: float|int, 2: float|int, 3: float|int},
     *   body?: string,
     *   parent_id?: string|null,
     *   is_internal?: bool,
     *   field_name?: string|null,
     *   field_value?: string|bool|null
     * } $input
     * @return array<string, mixed>
     */
    public function handle(DriveContext $context, array $input): array
    {
        if (config('vaulter-pdf.layer_writes_enabled', true) !== true) {
            throw new PdfProblem('layer_writes_disabled', 403, 'PDF layer writes are disabled.');
        }

        $resourceId = trim($input['resource_id']);
        $originalRevisionId = trim($input['original_revision_id']);
        $originalSha256 = strtolower(trim($input['original_sha256']));
        $eventId = trim($input['event_id']);
        $markId = trim($input['mark_id']);
        $kind = $input['kind'];

        if ($resourceId === '' || $originalRevisionId === '' || $eventId === '' || $markId === '') {
            throw new PdfProblem('invalid_layer_input', 422, 'Required layer identifiers must be non-empty.');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $originalSha256) !== 1) {
            throw new PdfProblem('invalid_layer_input', 422, 'original_sha256 must be a 64-character lowercase hex digest.');
        }
        if (!in_array($kind, self::ALLOWED_KINDS, true)) {
            throw new PdfProblem('invalid_layer_input', 422, 'Unsupported PDF layer mark kind.');
        }

        // Server-side authorization ONLY — caller-supplied permission booleans are never trusted.
        if ($kind === 'form') {
            $this->policy->assertCanFillForm($context, $resourceId);
        } else {
            $this->policy->assertCanComment($context, $resourceId);
        }

        $page = $input['page'];
        if ($page < 1) {
            throw new PdfProblem('invalid_layer_input', 422, 'Page number must be >= 1.');
        }

        [$x0, $y0, $x1, $y1] = $input['rect_pt'];
        $rectPt = [(float) $x0, (float) $y0, (float) $x1, (float) $y1];
        if (!is_finite($rectPt[0]) || !is_finite($rectPt[1]) || !is_finite($rectPt[2]) || !is_finite($rectPt[3])
            || $rectPt[2] <= $rectPt[0] || $rectPt[3] <= $rectPt[1]) {
            throw new PdfProblem('invalid_layer_input', 422, 'rect_pt must be finite with x1 > x0 and y1 > y0.');
        }

        $body = $input['body'] ?? '';
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new PdfProblem('payload_too_large', 413, 'Layer body exceeds maximum byte budget.');
        }

        $expectedVersion = $input['expected_version'];
        $expectedGeneration = $input['expected_generation'] ?? null;
        $expectedMarkVersion = $input['expected_mark_version'] ?? 0;
        if ($expectedVersion < 0 || $expectedMarkVersion < 0 || ($expectedGeneration !== null && $expectedGeneration < 0)) {
            throw new PdfProblem('invalid_layer_input', 422, 'Expected version and generation must be non-negative.');
        }

        $parentId = $input['parent_id'] ?? null;
        $isInternal = ($input['is_internal'] ?? false) === true;
        $fieldName = $input['field_name'] ?? null;
        $fieldValue = $input['field_value'] ?? null;

        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = isset($input['workspace_id']) && trim($input['workspace_id']) !== ''
            ? trim($input['workspace_id'])
            : PdfContextKey::workspaceId($context);
        $authorId = PdfContextKey::subjectId($context);
        $layerId = isset($input['layer_id']) && trim($input['layer_id']) !== ''
            ? trim($input['layer_id'])
            : 'layer-'.$originalRevisionId;

        $fingerprint = CanonicalJson::sha256([
            'resource_id' => $resourceId,
            'original_revision_id' => $originalRevisionId,
            'original_sha256' => $originalSha256,
            'mark_id' => $markId,
            'expected_mark_version' => $expectedMarkVersion,
            'kind' => $kind,
            'page' => $page,
            'rect_pt' => $rectPt,
            'body' => $body,
            'parent_id' => $parentId,
            'is_internal' => $isInternal,
            'field_name' => $fieldName,
            'field_value' => $fieldValue,
        ]);

        return $this->database->transaction(function (Connection $db) use (
            $tenantId,
            $workspaceId,
            $resourceId,
            $originalRevisionId,
            $originalSha256,
            $layerId,
            $expectedVersion,
            $expectedGeneration,
            $eventId,
            $markId,
            $expectedMarkVersion,
            $kind,
            $page,
            $rectPt,
            $body,
            $parentId,
            $isInternal,
            $authorId,
            $fingerprint,
            $fieldName,
            $fieldValue,
        ): array {
            $headsTable = $this->schema->table('pdf_layer_heads');
            $revsTable = $this->schema->table('pdf_layer_revisions');

            $this->database->advisoryLock('vaulter:pdf_layer:'.$tenantId.':'.$workspaceId.':'.$resourceId.':'.$originalRevisionId);

            $existingEvent = $db->table($revsTable)
                ->where('tenant_id', $tenantId)
                ->where('workspace_id', $workspaceId)
                ->where('event_id', $eventId)
                ->first();

            if ($existingEvent instanceof stdClass) {
                if (!hash_equals(DbRow::str($existingEvent, 'fingerprint'), $fingerprint)) {
                    throw new PdfProblem(
                        'idempotency_payload_mismatch',
                        409,
                        'Event ID was previously committed with a different payload.',
                    );
                }

                $head = $this->findHead($db, $headsTable, $tenantId, $workspaceId, $resourceId, $originalRevisionId);
                $headVersion = $head !== null ? DbRow::int($head, 'head_version') : DbRow::int($existingEvent, 'revision_version');
                $generation = $head !== null ? DbRow::int($head, 'generation') : 0;

                return [
                    'status' => 'idempotent',
                    'revision' => $this->formatRevisionRow($existingEvent),
                    'head_version' => $headVersion,
                    'generation' => $generation,
                    'event_seq' => DbRow::int($existingEvent, 'event_seq'),
                    'etag' => PdfContextKey::etag($resourceId, $generation, $headVersion),
                ];
            }

            $head = $this->findHead($db, $headsTable, $tenantId, $workspaceId, $resourceId, $originalRevisionId);

            if ($head !== null && strtolower(DbRow::str($head, 'original_sha256')) !== $originalSha256) {
                throw new PdfProblem('pdf_changed', 409, 'Underlying PDF digest changed; layer cannot be saved onto a different revision.');
            }

            $currentVersion = $head !== null ? DbRow::int($head, 'head_version') : 0;
            $currentGeneration = $head !== null ? DbRow::int($head, 'generation') : 0;
            $currentSeq = $head !== null ? DbRow::int($head, 'last_event_seq') : 0;
            $effectiveLayerId = $head !== null ? DbRow::str($head, 'layer_id') : $layerId;

            if ($expectedVersion !== $currentVersion || ($expectedGeneration !== null && $expectedGeneration !== $currentGeneration)) {
                return [
                    'status' => 'conflict',
                    'expected_version' => $expectedVersion,
                    'current_version' => $currentVersion,
                    'current_generation' => $currentGeneration,
                    'etag' => PdfContextKey::etag($resourceId, $currentGeneration, $currentVersion),
                ];
            }

            $newVersion = $currentVersion + 1;
            $newSeq = $currentSeq + 1;

            $snapshot = $this->decodeSnapshot($head !== null ? DbRow::str($head, 'snapshot_json') : null);
            if ($kind === 'form' && is_string($fieldName) && $fieldName !== '') {
                $snapshot['fields'][$fieldName] = $fieldValue ?? $body;
            } else {
                $markEntry = [
                    'body' => $body,
                    'page' => $page,
                    'rectPt' => $rectPt,
                    'kind' => $kind,
                    'isInternal' => $isInternal,
                ];
                if ($parentId !== null) {
                    $markEntry['parentId'] = $parentId;
                }
                $snapshot['marks'][$markId] = $markEntry;
            }
            $snapshotJson = CanonicalJson::encode($snapshot);
            $now = now()->toDateTimeString();

            if ($head === null) {
                $db->table($headsTable)->insert([
                    'tenant_id' => $tenantId,
                    'workspace_id' => $workspaceId,
                    'resource_id' => $resourceId,
                    'original_revision_id' => $originalRevisionId,
                    'layer_id' => $effectiveLayerId,
                    'head_version' => $newVersion,
                    'generation' => $currentGeneration,
                    'last_event_seq' => $newSeq,
                    'original_sha256' => $originalSha256,
                    'snapshot_json' => $snapshotJson,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $db->table($headsTable)
                    ->where('tenant_id', $tenantId)
                    ->where('workspace_id', $workspaceId)
                    ->where('resource_id', $resourceId)
                    ->where('original_revision_id', $originalRevisionId)
                    ->update([
                        'head_version' => $newVersion,
                        'last_event_seq' => $newSeq,
                        'snapshot_json' => $snapshotJson,
                        'updated_at' => $now,
                    ]);
            }

            $revisionId = (string) Str::uuid7();
            $parentVersion = $currentVersion === 0 ? null : $currentVersion;
            $rectJson = CanonicalJson::encode($rectPt);

            $db->table($revsTable)->insert([
                'id' => $revisionId,
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'resource_id' => $resourceId,
                'original_revision_id' => $originalRevisionId,
                'layer_id' => $effectiveLayerId,
                'revision_version' => $newVersion,
                'parent_version' => $parentVersion,
                'event_seq' => $newSeq,
                'event_id' => $eventId,
                'fingerprint' => $fingerprint,
                'mark_id' => $markId,
                'expected_mark_version' => $expectedMarkVersion,
                'kind' => $kind,
                'page' => $page,
                'rect_pt' => $rectJson,
                'body' => $body,
                'parent_id' => $parentId,
                'is_internal' => $isInternal,
                'author_id' => $authorId,
                'created_at' => $now,
            ]);

            $revision = [
                'id' => $revisionId,
                'tenant_id' => $tenantId,
                'workspace_id' => $workspaceId,
                'resource_id' => $resourceId,
                'original_revision_id' => $originalRevisionId,
                'layer_id' => $effectiveLayerId,
                'revision_version' => $newVersion,
                'parent_version' => $parentVersion,
                'event_seq' => $newSeq,
                'event_id' => $eventId,
                'mark_id' => $markId,
                'expected_mark_version' => $expectedMarkVersion,
                'kind' => $kind,
                'page' => $page,
                'rect_pt' => $rectPt,
                'body' => $body,
                'parent_id' => $parentId,
                'is_internal' => $isInternal,
                'author_id' => $authorId,
            ];

            return [
                'status' => 'saved',
                'revision' => $revision,
                'head_version' => $newVersion,
                'generation' => $currentGeneration,
                'event_seq' => $newSeq,
                'etag' => PdfContextKey::etag($resourceId, $currentGeneration, $newVersion),
            ];
        });
    }

    /**
     * @return array{
     *   layer_id: string,
     *   head_version: int,
     *   generation: int,
     *   last_event_seq: int,
     *   original_sha256: string,
     *   snapshot: array{marks: array<string, mixed>, fields: array<string, mixed>}
     * }|null
     */
    public function headFor(string $tenantId, string $workspaceId, string $resourceId, string $originalRevisionId): ?array
    {
        $head = $this->findHead(
            $this->database->connection(),
            $this->schema->table('pdf_layer_heads'),
            $tenantId,
            $workspaceId,
            $resourceId,
            $originalRevisionId,
        );

        if ($head === null) {
            return null;
        }

        return [
            'layer_id' => DbRow::str($head, 'layer_id'),
            'head_version' => DbRow::int($head, 'head_version'),
            'generation' => DbRow::int($head, 'generation'),
            'last_event_seq' => DbRow::int($head, 'last_event_seq'),
            'original_sha256' => DbRow::str($head, 'original_sha256'),
            'snapshot' => $this->decodeSnapshot(DbRow::str($head, 'snapshot_json')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function revisionsFor(
        string $tenantId,
        string $workspaceId,
        string $resourceId,
        string $originalRevisionId,
        bool $includeInternal = true,
    ): array {
        $query = $this->database->connection()
            ->table($this->schema->table('pdf_layer_revisions'))
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('resource_id', $resourceId)
            ->where('original_revision_id', $originalRevisionId)
            ->orderBy('revision_version');

        if (!$includeInternal) {
            $query->where('is_internal', false);
        }

        $result = [];
        foreach ($query->get() as $row) {
            $result[] = $this->formatRevisionRow($row);
        }

        return $result;
    }

    private function findHead(
        Connection $db,
        string $headsTable,
        string $tenantId,
        string $workspaceId,
        string $resourceId,
        string $originalRevisionId,
    ): ?stdClass {
        $row = $db->table($headsTable)
            ->where('tenant_id', $tenantId)
            ->where('workspace_id', $workspaceId)
            ->where('resource_id', $resourceId)
            ->where('original_revision_id', $originalRevisionId)
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * @return array{marks: array<string, mixed>, fields: array<string, mixed>}
     */
    private function decodeSnapshot(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return ['marks' => [], 'fields' => []];
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['marks' => [], 'fields' => []];
        }

        if (!is_array($decoded)) {
            return ['marks' => [], 'fields' => []];
        }

        $marks = is_array($decoded['marks'] ?? null) ? $decoded['marks'] : [];
        $fields = is_array($decoded['fields'] ?? null) ? $decoded['fields'] : [];

        /** @var array<string, mixed> $marks */
        /** @var array<string, mixed> $fields */
        return ['marks' => $marks, 'fields' => $fields];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRevisionRow(stdClass $row): array
    {
        try {
            /** @var mixed $rectDecoded */
            $rectDecoded = json_decode(DbRow::str($row, 'rect_pt'), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $rectDecoded = [0.0, 0.0, 0.0, 0.0];
        }

        $rectPt = is_array($rectDecoded) && count($rectDecoded) === 4
            ? [
                (float) (is_numeric($rectDecoded[0] ?? null) ? $rectDecoded[0] : 0.0),
                (float) (is_numeric($rectDecoded[1] ?? null) ? $rectDecoded[1] : 0.0),
                (float) (is_numeric($rectDecoded[2] ?? null) ? $rectDecoded[2] : 0.0),
                (float) (is_numeric($rectDecoded[3] ?? null) ? $rectDecoded[3] : 0.0),
            ]
            : [0.0, 0.0, 0.0, 0.0];

        return [
            'id' => DbRow::str($row, 'id'),
            'tenant_id' => DbRow::str($row, 'tenant_id'),
            'workspace_id' => DbRow::str($row, 'workspace_id'),
            'resource_id' => DbRow::str($row, 'resource_id'),
            'original_revision_id' => DbRow::str($row, 'original_revision_id'),
            'layer_id' => DbRow::str($row, 'layer_id'),
            'revision_version' => DbRow::int($row, 'revision_version'),
            'parent_version' => DbRow::nullableInt($row, 'parent_version'),
            'event_seq' => DbRow::int($row, 'event_seq'),
            'event_id' => DbRow::str($row, 'event_id'),
            'mark_id' => DbRow::str($row, 'mark_id'),
            'expected_mark_version' => DbRow::int($row, 'expected_mark_version'),
            'kind' => DbRow::str($row, 'kind'),
            'page' => DbRow::int($row, 'page'),
            'rect_pt' => $rectPt,
            'body' => DbRow::str($row, 'body'),
            'parent_id' => DbRow::nullableStr($row, 'parent_id'),
            'is_internal' => DbRow::bool($row, 'is_internal'),
            'author_id' => DbRow::str($row, 'author_id'),
        ];
    }
}
