<?php

declare(strict_types=1);

namespace Vaulter\Pdf;

use Packman\Attributes\Api;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Vaulter\Contracts\Routing\RouteLabelSource;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Drive\Contracts\Handlers\FileHandler;
use Vaulter\Modules\Activation;
use Vaulter\Modules\ModuleId;
use Vaulter\Modules\PluginModuleSpec;
use Vaulter\Modules\WithModuleRuntime;
use Vaulter\Pdf\Http\PdfRouteLabelSource;
use Vaulter\Pdf\Schema\PdfSchema;
use Vaulter\Pdf\Schema\PdfSchemaSets;
use Vaulter\Pdf\Types\PdfDocumentType;

#[Api(since: '1.0')]
final class PdfModule implements ExtensionPlugin, WithModuleRuntime, WithSchema, WithSlots
{
    use ContributesToSlots;

    public const string KEY = 'vaulter/pdf';

    public const string FALLBACK_KEY = 'vaulter/pdf-preview';

    public function __construct(
        private readonly bool $enabled = true,
        private readonly bool $hostCompatible = true,
        private readonly bool $layerWritesEnabled = true,
    ) {}

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'vaulter.'.$this->id()->value,
            version: '1.0.0',
            requires: array_map(
                static fn (string $id): string => 'vaulter.'.$id,
                array_keys($this->requires()),
            ),
        );
    }

    public function register(PluginRegistrar $registrar): void {}

    public function moduleRuntime(): PluginModuleSpec
    {
        return new PluginModuleSpec(
            plugin: self::class,
            activation: $this->activation(),
            protocolVersion: $this->version(),
            requires: $this->requires(),
            routes: [dirname(__DIR__).'/routes/pdf.php'],
            bindings: [PdfBindings::class],
        );
    }

    public function id(): ModuleId
    {
        return new ModuleId('pdf');
    }

    public function version(): string
    {
        return '1.0';
    }

    public function activation(): Activation
    {
        return Activation::Auto;
    }

    /** @return array<string, string> */
    public function requires(): array
    {
        return ['core' => '^1.0', 'drive' => '^1.0', 'documents' => '^1.0', 'media' => '^1.0'];
    }

    public function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    public function tablePrefix(): string
    {
        return 'v_';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return app(PdfSchema::class)->entities();
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [PdfSchemaSets::class];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [PdfSchema::class];
    }

    /** @return list<array{slot: class-string, id: string, implementation: class-string, key?: string}> */
    public function slotContributions(): array
    {
        return [
            [
                'slot' => DocumentType::class,
                'id' => 'pdf.type.document',
                'implementation' => PdfDocumentType::class,
                'key' => PdfDocumentType::KEY,
            ],
            [
                'slot' => FileHandler::class,
                'id' => 'pdf.file-handler.pdf',
                'implementation' => PdfFileHandler::class,
                'key' => PdfFileHandler::KEY,
            ],
            [
                'slot' => RouteLabelSource::class,
                'id' => 'pdf.routes',
                'implementation' => PdfRouteLabelSource::class,
            ],
        ];
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->hostCompatible;
    }

    public function isLayerWriteEnabled(): bool
    {
        return $this->isEnabled() && $this->layerWritesEnabled;
    }

    public function isLayerMergeEnabled(): bool
    {
        return $this->isLayerWriteEnabled();
    }

    public function key(): string
    {
        return $this->isEnabled() ? self::KEY : self::FALLBACK_KEY;
    }

    /** @return list<string> */
    public function handlerKeys(): array
    {
        return $this->isEnabled() ? [self::KEY] : [];
    }
}
