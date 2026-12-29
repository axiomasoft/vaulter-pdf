<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Pdf\Schema\PdfSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(PdfSchema::class)->create('pdf_layer_merge_operations');
    }

    public function down(): void
    {
        Container::getInstance()->make(PdfSchema::class)->drop('pdf_layer_merge_operations');
    }
};
