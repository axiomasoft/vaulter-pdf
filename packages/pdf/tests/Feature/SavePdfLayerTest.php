<?php

declare(strict_types=1);

use Vaulter\Pdf\Operations\ExportPdfCopy;
use Vaulter\Pdf\Operations\SavePdfLayer;

it('saves a layer revision, enforces idempotency, and detects concurrent conflict', function (): void {
    $op = new SavePdfLayer();

    $base = [
        'workspace_id' => 'ws-a',
        'resource_id' => 'res-1',
        'original_revision_id' => 'rev-1',
        'original_sha256' => str_repeat('a', 64),
        'expected_version' => 0,
        'event_id' => 'evt-1',
        'mark_id' => 'mark-1',
        'kind' => 'note',
        'page' => 1,
        'rect_pt' => [10, 20, 100, 80],
        'body' => 'First comment',
        'author_id' => 'user-1',
        'can_comment' => true,
    ];

    $saved = $op->handle($base);
    expect($saved['status'])->toBe('saved');
    expect($saved['head_version'])->toBe(1);

    $duplicate = $op->handle($base);
    expect($duplicate['status'])->toBe('idempotent');

    $conflict = $op->handle(array_merge($base, ['event_id' => 'evt-2']));
    expect($conflict['status'])->toBe('conflict');
    expect($conflict['expected_version'])->toBe(0);
    expect($conflict['current_version'])->toBe(1);

    // Same resource ID in another workspace is isolated
    $otherWs = $op->handle(array_merge($base, ['workspace_id' => 'ws-b', 'event_id' => 'evt-1']));
    expect($otherWs['status'])->toBe('saved');
    expect($otherWs['head_version'])->toBe(1);
});

it('enforces separate permissions and excludes internal threads on export by default', function (): void {
    $save = new SavePdfLayer();
    $export = new ExportPdfCopy();

    $denied = $save->handle([
        'workspace_id' => 'ws-a',
        'resource_id' => 'res-1',
        'original_revision_id' => 'rev-1',
        'original_sha256' => str_repeat('b', 64),
        'expected_version' => 0,
        'event_id' => 'evt-form',
        'mark_id' => 'm-form',
        'kind' => 'form',
        'page' => 1,
        'rect_pt' => [10, 10, 50, 25],
        'author_id' => 'user-1',
        'can_comment' => true,
        'can_fill_form' => false,
    ]);
    expect($denied['status'])->toBe('forbidden');

    $revs = [
        ['mark_id' => 'm-public', 'is_internal' => false, 'body' => 'Public'],
        ['mark_id' => 'm-internal', 'is_internal' => true, 'body' => 'Internal'],
    ];

    $copy = $export->handle($revs, [
        'original_revision_id' => 'rev-1',
        'original_sha256' => str_repeat('b', 64),
        'can_export_copy' => true,
        'include_comments' => true,
        'has_signature' => true,
    ]);

    expect($copy['status'])->toBe('exported');
    expect($copy['signature_status'])->toBe('present_preserved_in_original');
    expect($copy['included_comments'])->toHaveCount(1);
});
