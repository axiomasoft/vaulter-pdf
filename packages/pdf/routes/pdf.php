<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vaulter\Configuration\RoutesOptions;
use Vaulter\Pdf\Http\PdfDocumentController;

$prefix = config('vaulter-pdf.prefix', 'api/vaulter-pdf/v1');

Route::prefix(is_string($prefix) ? $prefix : 'api/vaulter-pdf/v1')
    ->name('vaulter.pdf.v1.')
    ->middleware(app(RoutesOptions::class)->authenticatedMiddleware())
    ->where([
        'node' => '[A-Za-z0-9_-]+',
        'job' => '[0-9a-fA-F-]+',
    ])
    ->group(static function (): void {
        Route::get('documents/{node}', [PdfDocumentController::class, 'show'])->name('documents.show');
        Route::get('documents/{node}/stream', [PdfDocumentController::class, 'stream'])->name('documents.stream');
        Route::get('documents/{node}/layers', [PdfDocumentController::class, 'showLayers'])->name('layers.show');
        Route::post('documents/{node}/layers', [PdfDocumentController::class, 'saveLayer'])->name('layers.store');
        Route::post('documents/{node}/layers/merge', [PdfDocumentController::class, 'mergeLayer'])->name('layers.merge');
        Route::post('documents/{node}/exports', [PdfDocumentController::class, 'createExport'])->name('exports.store');
        Route::get('documents/{node}/exports/{job}', [PdfDocumentController::class, 'showExport'])->name('exports.show');
    });
