<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Vaulter\Contracts\Routing\RouteLabelSource;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\Handlers\FileHandler;
use Vaulter\Drive\Contracts\Handlers\FileHandlerRegistry;
use Vaulter\Drive\Enums\Handlers\Capability;
use Vaulter\Drive\ValueObjects\Handlers\FileDescriptor;
use Vaulter\Kernel;
use Vaulter\Pdf\Exchange\PdfExchangeServiceProvider;
use Vaulter\Pdf\Http\PdfRouteLabelSource;
use Vaulter\Pdf\PdfFileHandler;
use Vaulter\Pdf\PdfModule;
use Vaulter\Pdf\PdfServiceProvider;
use Vaulter\Pdf\Types\PdfDocumentType;
use Vaulter\Pdf\VaulterPdfServiceProvider;

it('registers valid Laravel service providers without crashing auto-discovery', function (): void {
    expect(is_subclass_of(VaulterPdfServiceProvider::class, ServiceProvider::class))->toBeTrue()
        ->and(is_subclass_of(PdfServiceProvider::class, ServiceProvider::class))->toBeTrue()
        ->and(is_subclass_of(PdfExchangeServiceProvider::class, ServiceProvider::class))->toBeTrue();
});

it('boots PdfModule with DocumentType, FileHandler, and RouteLabelSource slots', function (): void {
    $kernel = app(Kernel::class);
    $module = app(PdfModule::class);

    expect($module->id()->value)->toBe('pdf')
        ->and($module->tablePrefix())->toBe('v_')
        ->and($module->tableNouns())->toBe([
            'pdf_layer_heads',
            'pdf_layer_revisions',
            'pdf_layer_merge_operations',
            'pdf_export_jobs',
        ]);

    $docType = app(DocumentsManager::class)->types()->get(PdfDocumentType::KEY);
    expect($docType)->toBeInstanceOf(PdfDocumentType::class)
        ->and($docType->key())->toBe('vaulter/pdf')
        ->and($docType->viewer()->key)->toBe('vaulter/pdf');

    $labelSources = $kernel->extensions()->resolve(RouteLabelSource::class);
    expect(array_any($labelSources, static fn (object $s): bool => $s instanceof PdfRouteLabelSource))->toBeTrue();

    $tagged = iterator_to_array(app()->tagged('vaulter-drive.handlers'));
    expect(array_any($tagged, static fn (mixed $h): bool => $h instanceof PdfFileHandler))->toBeTrue();
});

it('routes canonical application/pdf to PdfFileHandler and blocks extension spoofing', function (): void {
    $registry = app(FileHandlerRegistry::class);

    $validPdf = FileDescriptor::make(
        nodeId: 'node-1',
        filename: 'report.pdf',
        claimedMime: 'application/pdf',
        detectedMime: 'application/pdf',
        objectHash: 'rev-1',
        size: 1024,
    );
    $resolved = $registry->resolve($validPdf, Capability::Preview);
    expect($resolved)->toBeInstanceOf(PdfFileHandler::class)
        ->and($resolved)->toBeInstanceOf(FileHandler::class)
        ->and($resolved->key())->toBe('vaulter/pdf')
        ->and($resolved->priority())->toBe(100);

    $viewer = $resolved->viewer($validPdf);
    expect($viewer->key)->toBe('vaulter/pdf')
        ->and($viewer->props['scripts'])->toBeFalse()
        ->and($viewer->props['embedded_files'])->toBeFalse()
        ->and($viewer->props['auto_actions'])->toBeFalse();

    $spoofedHtml = FileDescriptor::make(
        nodeId: 'node-2',
        filename: 'evil.pdf',
        claimedMime: 'application/pdf',
        detectedMime: 'text/html',
        objectHash: 'rev-2',
        size: 256,
    );
    $spoofResolved = $registry->resolve($spoofedHtml, Capability::Preview);
    expect($spoofResolved)->not->toBeInstanceOf(PdfFileHandler::class)
        ->and($resolved->capabilities($spoofedHtml)->previewable)->toBeFalse();
});
