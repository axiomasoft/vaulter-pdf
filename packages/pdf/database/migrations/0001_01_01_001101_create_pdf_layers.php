<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v_pdf_layer_heads', function (Blueprint $table): void {
            $table->string('workspace_id');
            $table->string('resource_id');
            $table->string('original_revision_id');
            $table->string('layer_id');
            $table->unsignedBigInteger('head_version')->default(0);
            $table->unsignedBigInteger('last_event_seq')->default(0);
            $table->string('original_sha256', 64);
            $table->timestamps();

            $table->primary(['workspace_id', 'resource_id', 'original_revision_id'], 'v_pdf_layer_heads_pk');
            $table->unique(['workspace_id', 'resource_id', 'original_revision_id', 'layer_id'], 'v_pdf_layer_heads_scope_layer_uq');
        });

        Schema::create('v_pdf_layer_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('workspace_id');
            $table->string('resource_id');
            $table->string('original_revision_id');
            $table->string('layer_id');
            $table->unsignedBigInteger('revision_version');
            $table->unsignedBigInteger('parent_version')->nullable();
            $table->unsignedBigInteger('event_seq');
            $table->string('event_id');
            $table->string('mark_id');
            $table->unsignedBigInteger('expected_mark_version')->default(0);
            $table->string('kind', 32);
            $table->unsignedInteger('page');
            $table->jsonb('rect_pt');
            $table->text('body')->default('');
            $table->string('parent_id')->nullable();
            $table->boolean('is_internal')->default(false);
            $table->string('author_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['workspace_id', 'resource_id', 'original_revision_id', 'revision_version'], 'v_pdf_layer_rev_scope_ver_uq');
            $table->unique(['workspace_id', 'event_id'], 'v_pdf_layer_rev_workspace_event_uq');

            $table->foreign(
                ['workspace_id', 'resource_id', 'original_revision_id', 'layer_id'],
                'v_pdf_layer_rev_head_fk',
            )
                ->references(['workspace_id', 'resource_id', 'original_revision_id', 'layer_id'])
                ->on('v_pdf_layer_heads')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v_pdf_layer_revisions');
        Schema::dropIfExists('v_pdf_layer_heads');
    }
};
