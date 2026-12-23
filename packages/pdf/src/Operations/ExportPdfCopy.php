<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Operations;

final class ExportPdfCopy
{
    /**
     * Build metadata for a derived PDF copy while keeping the original immutable.
     *
     * @param list<array<string, mixed>> $revisions
     * @param array{
     *   original_revision_id: string,
     *   original_sha256: string,
     *   can_export_copy: bool,
     *   include_comments?: bool,
     *   include_internal_threads?: bool,
     *   has_signature?: bool
     * } $options
     * @return array<string, mixed>
     */
    public function handle(array $revisions, array $options): array
    {
        if (($options['can_export_copy'] ?? false) !== true) {
            return ['status' => 'forbidden', 'reason' => 'missing_export_copy_permission'];
        }

        $includeComments = $options['include_comments'] ?? false;
        $includeInternal = $options['include_internal_threads'] ?? false;

        $exportedComments = [];
        if ($includeComments) {
            foreach ($revisions as $rev) {
                if (($rev['is_internal'] ?? false) === true && !$includeInternal) {
                    continue;
                }
                $exportedComments[] = $rev;
            }
        }

        $hasSignature = ($options['has_signature'] ?? false) === true;

        return [
            'status' => 'exported',
            'copy_id' => 'copy-' . $options['original_revision_id'],
            'original_revision_id' => $options['original_revision_id'],
            'original_sha256' => $options['original_sha256'],
            'signature_status' => $hasSignature ? 'present_preserved_in_original' : 'none',
            'included_comments' => $exportedComments,
        ];
    }
}
