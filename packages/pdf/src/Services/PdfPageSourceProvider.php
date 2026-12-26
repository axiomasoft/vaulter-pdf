<?php

declare(strict_types=1);

namespace Vaulter\Pdf\Services;

use Closure;
use Packman\Attributes\Api;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Pdf\Operations\SavePdfLayer;
use Vaulter\Pdf\Security\PdfAccessPolicy;
use Vaulter\Pdf\Support\PdfBinaryInspector;
use Vaulter\Pdf\Support\PdfContextKey;

/**
 * Provides authorized PDF page selection reading and search citation matching
 * in the exact contract shape consumed by `vaulter-ai-pdf` (`PdfPageReader` & `PdfCitations`).
 *
 * Enforces pre- and post-read authorization, revision/subject/page scope binding,
 * and never invokes external OCR on empty text pages.
 */
#[Api(since: '1.0')]
final readonly class PdfPageSourceProvider
{
    public const int MAX_SELECTION_CHARS = 32_768;

    public const int MAX_MATCHES_PER_RESOURCE = 10;

    public const int MAX_SNIPPET_LENGTH = 1_024;

    public function __construct(
        private PdfDocumentService $documents,
        private PdfAccessPolicy $policy,
        private SavePdfLayer $layers,
    ) {}

    /**
     * Resolve a single authorized PDF page selection for AI read tools (`PdfPageReader`).
     *
     * @return array{
     *   text: string,
     *   revision_id: string,
     *   page: int,
     *   subject: string,
     *   resource_id: string,
     *   truncated: bool,
     *   loss_report_ref: ?string,
     *   generation: int,
     *   position: int,
     *   geometry_reliable: bool
     * }|null
     */
    public function resolveSelection(
        DriveContext $context,
        string $resourceId,
        string $subject,
        int $page,
        string $revisionId,
        string $selectionId,
    ): ?array {
        if ($page < 1 || trim($revisionId) === '' || trim($selectionId) === '') {
            return null;
        }
        if (!$this->policy->canView($context, $resourceId)) {
            return null;
        }

        $file = $this->documents->readValidatedPdf($context, $resourceId);
        if ($file['revision_id'] !== $revisionId) {
            return null;
        }

        $pages = PdfBinaryInspector::extractPageTexts($file['bytes']);
        if (!array_key_exists($page, $pages)) {
            return null;
        }

        $tenantId = PdfContextKey::tenantId($context);
        $workspaceId = PdfContextKey::workspaceId($context);
        $head = $this->layers->headFor($tenantId, $workspaceId, $resourceId, $revisionId);

        // Post-read ACL re-check before returning page text.
        if (!$this->policy->recheckCanView($context, $resourceId)) {
            return null;
        }

        $rawText = $pages[$page];
        $truncated = mb_strlen($rawText) > self::MAX_SELECTION_CHARS;
        $text = $truncated ? mb_substr($rawText, 0, self::MAX_SELECTION_CHARS) : $rawText;

        return [
            'resource_id' => $resourceId,
            'subject' => $subject,
            'revision_id' => $revisionId,
            'page' => $page,
            'text' => $text,
            'truncated' => $truncated,
            'loss_report_ref' => null,
            'generation' => max(1, $head !== null ? $head['generation'] + 1 : 1),
            'position' => max(1, $head !== null ? $head['head_version'] + 1 : 1),
            'geometry_reliable' => true,
        ];
    }

    /**
     * Search authorized PDF pages and return normalized `pdf_page` citations (`PdfCitations`).
     *
     * @return list<array{
     *   kind: 'pdf_page',
     *   page: int,
     *   snippet: string,
     *   revision_id: string,
     *   selection_id: string
     * }>
     */
    public function searchCitations(DriveContext $context, string $resourceId, string $query): array
    {
        $needle = trim($query);
        if ($needle === '' || !$this->policy->canView($context, $resourceId)) {
            return [];
        }

        $file = $this->documents->readValidatedPdf($context, $resourceId);
        $pages = PdfBinaryInspector::extractPageTexts($file['bytes']);

        // Post-read ACL re-check before returning search snippets.
        if (!$this->policy->recheckCanView($context, $resourceId)) {
            return [];
        }

        $matches = [];
        foreach ($pages as $pageNum => $pageText) {
            if ($pageText === '') {
                continue;
            }
            $pos = mb_stripos($pageText, $needle);
            if ($pos === false) {
                continue;
            }

            $start = max(0, $pos - 120);
            $snippet = trim(mb_substr($pageText, $start, self::MAX_SNIPPET_LENGTH));

            $matches[] = [
                'kind' => 'pdf_page',
                'page' => $pageNum,
                'snippet' => $snippet,
                'revision_id' => $file['revision_id'],
                'selection_id' => sprintf('pdf:%s:%s:p%d', $resourceId, $file['revision_id'], $pageNum),
            ];

            if (count($matches) >= self::MAX_MATCHES_PER_RESOURCE) {
                break;
            }
        }

        return $matches;
    }

    /**
     * Build a closure compatible with `Vaulter\Ai\Pdf\Read\PdfPageReader::__construct()`.
     *
     * @param  Closure(object, object): ?DriveContext                                                                                                                                                                                                       $contextFactory
     * @return Closure(object, object, int, string, string): ?array{text: string, revision_id: string, page: int, subject: string, resource_id: string, truncated: bool, loss_report_ref: ?string, generation: int, position: int, geometry_reliable: bool}
     */
    public function selectionResolverFor(Closure $contextFactory): Closure
    {
        return function (object $callContext, object $resourceEntry, int $page, string $revisionId, string $selectionId) use ($contextFactory): ?array {
            $driveContext = $contextFactory($callContext, $resourceEntry);
            if (!$driveContext instanceof DriveContext) {
                return null;
            }

            $resourceId = isset($resourceEntry->resourceId) && is_string($resourceEntry->resourceId)
                ? $resourceEntry->resourceId
                : '';
            $subject = isset($callContext->effectiveSubject) && is_string($callContext->effectiveSubject)
                ? $callContext->effectiveSubject
                : '';
            if ($resourceId === '' || $subject === '') {
                return null;
            }

            return $this->resolveSelection($driveContext, $resourceId, $subject, $page, $revisionId, $selectionId);
        };
    }

    /**
     * Build a closure compatible with `Vaulter\Ai\Pdf\Read\PdfCitations::__construct()`.
     *
     * @param  Closure(object, object): ?DriveContext                                                                                                $contextFactory
     * @return Closure(object, object, string): list<array{kind: 'pdf_page', page: int, snippet: string, revision_id: string, selection_id: string}>
     */
    public function citationResolverFor(Closure $contextFactory): Closure
    {
        return function (object $callContext, object $resourceEntry, string $query) use ($contextFactory): array {
            $driveContext = $contextFactory($callContext, $resourceEntry);
            if (!$driveContext instanceof DriveContext) {
                return [];
            }

            $resourceId = isset($resourceEntry->resourceId) && is_string($resourceEntry->resourceId)
                ? $resourceEntry->resourceId
                : '';
            if ($resourceId === '') {
                return [];
            }

            return $this->searchCitations($driveContext, $resourceId, $query);
        };
    }
}
