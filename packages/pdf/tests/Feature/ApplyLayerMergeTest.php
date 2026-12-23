<?php

declare(strict_types=1);

use Vaulter\Pdf\Operations\ApplyLayerMerge;

it('commits one layer under concurrent race, replays ACK idempotently, and preserves late local replies', function (): void {
    $op = new ApplyLayerMerge();
    $sha = str_repeat('a', 64);

    $first = $op->handle([
        'workspace_id' => 'ws-1',
        'resource_id' => 'doc-1',
        'original_revision_id' => 'orig-1',
        'original_sha256' => $sha,
        'operation_id' => 'op-1',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['a' => ['body' => 'OK']], 'fields' => []],
        'acked_seq' => 2,
        'local_pending_events' => [
            ['seq' => 2, 'body' => 'Included in op-1'],
            ['seq' => 3, 'body' => 'Late local reply'],
        ],
    ]);

    expect($first['status'])->toBe('committed');
    expect($first['receipt']['layer_revision'])->toBe(1);
    expect($first['receipt']['generation'])->toBe(1);
    expect($first['preserved_events'])->toHaveCount(1);
    expect($first['preserved_events'][0]['seq'])->toBe(3);

    // Competing commit on stale generation
    $competing = $op->handle([
        'workspace_id' => 'ws-1',
        'resource_id' => 'doc-1',
        'original_revision_id' => 'orig-1',
        'original_sha256' => $sha,
        'operation_id' => 'op-2',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['b' => ['body' => 'Competing']], 'fields' => []],
    ]);

    expect($competing['status'])->toBe('stale_remote');
    expect($op->snapshotsFor('ws-1', 'doc-1', 'orig-1'))->toHaveCount(1);

    // Lost ACK replay returns existing receipt without creating a second snapshot
    $replay = $op->handle([
        'workspace_id' => 'ws-1',
        'resource_id' => 'doc-1',
        'original_revision_id' => 'orig-1',
        'original_sha256' => $sha,
        'operation_id' => 'op-1',
        'expected_layer_revision' => 0,
        'expected_generation' => 0,
        'candidate' => ['marks' => ['a' => ['body' => 'OK']], 'fields' => []],
        'acked_seq' => 2,
        'local_pending_events' => [
            ['seq' => 2, 'body' => 'Included in op-1'],
            ['seq' => 3, 'body' => 'Late local reply'],
        ],
    ]);

    expect($replay['status'])->toBe('idempotent');
    expect($replay['receipt']['layer_revision'])->toBe(1);
    expect($replay['preserved_events'])->toHaveCount(1);
    expect($op->snapshotsFor('ws-1', 'doc-1', 'orig-1'))->toHaveCount(1);

    // Changed original PDF returns copy/pdf_changed
    $changedPdf = $op->handle([
        'workspace_id' => 'ws-1',
        'resource_id' => 'doc-1',
        'original_revision_id' => 'orig-1',
        'original_sha256' => str_repeat('b', 64),
        'operation_id' => 'op-3',
        'expected_layer_revision' => 1,
        'expected_generation' => 1,
        'candidate' => ['marks' => [], 'fields' => []],
    ]);
    expect($changedPdf['status'])->toBe('copy');
    expect($changedPdf['reason'])->toBe('pdf_changed');
});
