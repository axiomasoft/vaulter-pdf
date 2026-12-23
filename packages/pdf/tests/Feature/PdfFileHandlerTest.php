<?php

declare(strict_types=1);

use Vaulter\Pdf\PdfFileHandler;
use Vaulter\Pdf\PdfModule;
use Vaulter\Pdf\PdfServiceProvider;

it('registers vaulter/pdf only on a compatible enabled host', function (): void {
    $enabled = new PdfModule(enabled: true, hostCompatible: true);
    $disabled = new PdfModule(enabled: false, hostCompatible: true);
    $incompatible = new PdfModule(enabled: true, hostCompatible: false);

    expect($enabled->key())->toBe('vaulter/pdf')
        ->and($enabled->handlerKeys())->toBe(['vaulter/pdf'])
        ->and($disabled->key())->toBe('vaulter/pdf-preview')
        ->and($disabled->handlerKeys())->toBe([])
        ->and($incompatible->key())->toBe('vaulter/pdf-preview')
        ->and((new PdfServiceProvider($incompatible))->handlers())->toBe([]);
});

it('matches only canonical application/pdf and disables active content', function (): void {
    $handler = new PdfFileHandler;
    $props = $handler->viewerProps('rev-1');

    expect($handler->key())->toBe('vaulter/pdf')
        ->and($handler->mimeTypes())->toBe(['application/pdf'])
        ->and($handler->extensions())->toBe([])
        ->and($handler->supportsMime('application/pdf'))->toBeTrue()
        ->and($handler->supportsMime('text/html'))->toBeFalse()
        ->and($handler->supportsMime(null))->toBeFalse()
        ->and($props['scripts'])->toBeFalse()
        ->and($props['embedded_files'])->toBeFalse()
        ->and($props['auto_actions'])->toBeFalse();
});
