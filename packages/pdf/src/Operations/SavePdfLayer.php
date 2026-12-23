<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

final class SavePdfLayer
{
    /** @var array<string, array{layer_id: string, head_version: int, last_event_seq: int, original_sha256: string}> */
    private array $heads = [];

    /** @var array<string, array<string, mixed>> */
    private array $eventsByWorkspaceKey = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $revisionsByScope = [];

    /**
     * @param array{
     *   workspace_id: string,
     *   resource_id: string,
     *   original_revision_id: string,
     *   original_sha256: string,
     *   layer_id?: string,
     *   expected_version: int,
     *   event_id: string,
     *   mark_id: string,
     *   expected_mark_version?: int,
     *   kind: string,
     *   page: int,
     *   rect_pt: array{0: float|int, 1: float|int, 2: float|int, 3: float|int},
     *   body?: string,
     *   parent_id?: string|null,
     *   is_internal?: bool,
     *   author_id: string,
     *   can_comment?: bool,
     *   can_fill_form?: bool
     * } $input
     * @return array<string, mixed>
     */
    public function handle(array $input): array
    {
        $kind = $input['kind'];
        if ($kind === 'form') {
            if (($input['can_fill_form'] ?? false) !== true) {
                return ['status' => 'forbidden', 'reason' => 'missing_fill_form_permission'];
            }
        } else {
            if (($input['can_comment'] ?? false) !== true) {
                return ['status' => 'forbidden', 'reason' => 'missing_comment_permission'];
            }
        }

        if ($input['page'] < 1) {
            return ['status' => 'invalid', 'reason' => 'invalid_page'];
        }

        [$x0, $y0, $x1, $y1] = $input['rect_pt'];
        if (!is_finite((float) $x0) || !is_finite((float) $y0) || !is_finite((float) $x1) || !is_finite((float) $y1) || $x1 <= $x0 || $y1 <= $y0) {
            return ['status' => 'invalid', 'reason' => 'invalid_rect'];
        }

        $workspaceKey = $input['workspace_id'] . ':' . $input['event_id'];
        if (isset($this->eventsByWorkspaceKey[$workspaceKey])) {
            return [
                'status' => 'idempotent',
                'revision' => $this->eventsByWorkspaceKey[$workspaceKey],
            ];
        }

        $scopeKey = $input['workspace_id'] . ':' . $input['resource_id'] . ':' . $input['original_revision_id'];
        $head = $this->heads[$scopeKey] ?? [
            'layer_id' => $input['layer_id'] ?? ('layer-' . $input['original_revision_id']),
            'head_version' => 0,
            'last_event_seq' => 0,
            'original_sha256' => $input['original_sha256'],
        ];

        if ($input['expected_version'] !== $head['head_version']) {
            return [
                'status' => 'conflict',
                'expected_version' => $input['expected_version'],
                'current_version' => $head['head_version'],
            ];
        }

        $newVersion = $head['head_version'] + 1;
        $newSeq = $head['last_event_seq'] + 1;

        $revision = [
            'workspace_id' => $input['workspace_id'],
            'resource_id' => $input['resource_id'],
            'original_revision_id' => $input['original_revision_id'],
            'layer_id' => $head['layer_id'],
            'revision_version' => $newVersion,
            'parent_version' => $head['head_version'] === 0 ? null : $head['head_version'],
            'event_seq' => $newSeq,
            'event_id' => $input['event_id'],
            'mark_id' => $input['mark_id'],
            'expected_mark_version' => $input['expected_mark_version'] ?? 0,
            'kind' => $kind,
            'page' => $input['page'],
            'rect_pt' => [(float) $x0, (float) $y0, (float) $x1, (float) $y1],
            'body' => $input['body'] ?? '',
            'parent_id' => $input['parent_id'] ?? null,
            'is_internal' => $input['is_internal'] ?? false,
            'author_id' => $input['author_id'],
        ];

        $this->heads[$scopeKey] = [
            'layer_id' => $head['layer_id'],
            'head_version' => $newVersion,
            'last_event_seq' => $newSeq,
            'original_sha256' => $head['original_sha256'],
        ];
        $this->eventsByWorkspaceKey[$workspaceKey] = $revision;
        $this->revisionsByScope[$scopeKey][] = $revision;

        return [
            'status' => 'saved',
            'revision' => $revision,
            'head_version' => $newVersion,
            'event_seq' => $newSeq,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function revisionsFor(string $workspaceId, string $resourceId, string $originalRevisionId): array
    {
        $scopeKey = $workspaceId . ':' . $resourceId . ':' . $originalRevisionId;
        return $this->revisionsByScope[$scopeKey] ?? [];
    }
}
