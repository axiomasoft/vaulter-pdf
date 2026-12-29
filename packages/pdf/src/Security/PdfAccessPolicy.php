<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Security;

use Packman\Attributes\Api;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeEditAccess;
use Vaulter\Drive\Vaulter;
use Vaulter\Pdf\Data\PdfProblem;

/**
 * Server-side authorization policy for PDF viewing, layer annotation, AcroForm editing,
 * and derived copy export. Never trusts caller-supplied permission booleans.
 */
#[Api(since: '1.0')]
final readonly class PdfAccessPolicy
{
    public function __construct(
        private Vaulter $vaulter,
        private NodeEditAccess $editAccess,
    ) {}

    public function canView(DriveContext $context, string $nodeId): bool
    {
        return $this->hasAbility($context, $nodeId, Ability::View);
    }

    /**
     * Explicit post-read TOCTOU authorization re-check before emitting content.
     */
    public function recheckCanView(DriveContext $context, string $nodeId): bool
    {
        return $this->hasAbility($context, $nodeId, Ability::View);
    }

    public function canComment(DriveContext $context, string $nodeId): bool
    {
        if (!$this->canView($context, $nodeId)) {
            return false;
        }

        return $this->hasAbility($context, $nodeId, Ability::Comment)
            || $this->hasAbility($context, $nodeId, Ability::Edit);
    }

    public function canFillForm(DriveContext $context, string $nodeId): bool
    {
        if (!$this->canView($context, $nodeId)) {
            return false;
        }

        if ($context->actor->isSystem()) {
            return true;
        }

        return $this->editAccess->canEdit($context, $nodeId);
    }

    public function canExportCopy(DriveContext $context, string $nodeId): bool
    {
        if (!$this->canView($context, $nodeId)) {
            return false;
        }

        return $this->hasAbility($context, $nodeId, Ability::Download);
    }

    public function assertCanView(DriveContext $context, string $nodeId): void
    {
        if (!$this->canView($context, $nodeId)) {
            throw new PdfProblem('resource_unavailable', 404, 'PDF resource is unavailable.');
        }
    }

    public function assertCanComment(DriveContext $context, string $nodeId): void
    {
        $this->assertCanView($context, $nodeId);
        if (!$this->canComment($context, $nodeId)) {
            throw new PdfProblem('forbidden', 403, 'Actor lacks permission to annotate this PDF.');
        }
    }

    public function assertCanFillForm(DriveContext $context, string $nodeId): void
    {
        $this->assertCanView($context, $nodeId);
        if (!$this->canFillForm($context, $nodeId)) {
            throw new PdfProblem('forbidden', 403, 'Actor lacks permission to modify AcroForm fields on this PDF.');
        }
    }

    public function assertCanExportCopy(DriveContext $context, string $nodeId): void
    {
        $this->assertCanView($context, $nodeId);
        if (!$this->canExportCopy($context, $nodeId)) {
            throw new PdfProblem('forbidden', 403, 'Actor lacks download permission required to export a PDF copy.');
        }
    }

    /**
     * Resolve effective abilities map for the UI without trusting client claims.
     *
     * @return array{view: bool, download: bool, print: bool, search: bool, outline: bool, comment: bool, fill_form: bool}
     */
    public function abilitiesFor(DriveContext $context, string $nodeId): array
    {
        $view = $this->canView($context, $nodeId);
        if (!$view) {
            return [
                'view' => false,
                'download' => false,
                'print' => false,
                'search' => false,
                'outline' => false,
                'comment' => false,
                'fill_form' => false,
            ];
        }

        $download = $this->canExportCopy($context, $nodeId);

        return [
            'view' => true,
            'download' => $download,
            'print' => $download,
            'search' => true,
            'outline' => true,
            'comment' => $this->canComment($context, $nodeId),
            'fill_form' => $this->canFillForm($context, $nodeId),
        ];
    }

    public function driveHandle(DriveContext $context): DriveHandle
    {
        $handle = $this->vaulter->drive($context->drive);
        if ($context->actor->isSystem()) {
            return $handle->asSystem($context->actor->ref()->reason ?? 'vaulter.pdf');
        }

        $authorizable = $context->actor->authorizable();
        if ($authorizable === null) {
            throw new PdfProblem('resource_unavailable', 404, 'PDF resource is unavailable.');
        }

        return $handle->actingAs($authorizable);
    }

    /**
     * System-scoped read handle used ONLY after {@see assertCanView()} succeeds,
     * allowing Previewer/Reviewer roles (View without Download) to stream bytes for rendering
     * while preserving Vaulter Drive's DownloadGuard / scan-quarantine protections.
     */
    public function previewDriveHandle(DriveContext $context): DriveHandle
    {
        return $this->vaulter->drive($context->drive)->asSystem('vaulter.pdf.view');
    }

    private function hasAbility(DriveContext $context, string $nodeId, Ability $ability): bool
    {
        if ($context->actor->isSystem()) {
            try {
                $this->driveHandle($context)->nodes()->find($nodeId);

                return true;
            } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException|DriveArchivedException) {
                return false;
            }
        }

        try {
            $nodes = $this->driveHandle($context)->nodes();
            $nodes->find($nodeId);
            $flags = $nodes->abilities($nodeId)->flags;

            return ($flags[$ability->value] ?? false) === true;
        } catch (PdfProblem|NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException|DriveArchivedException) {
            return false;
        }
    }
}
