<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post images (ADR-0022): one row per request (template, words, prompt, provider, cost, outcome) and one per candidate
 * PNG. A candidate becomes the post's image only when a person chooses it, through the normal revision save.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_image_generations', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('content_item_id')->constrained('content_items');
            $table->foreignId('base_revision_id')->constrained('content_revisions');
            $table->foreignId('requested_by_user_id')->constrained('users');
            $table->string('template', 32);
            $table->json('text');
            $table->boolean('with_background');
            $table->text('prompt')->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->unsignedTinyInteger('candidates_requested');
            $table->string('status', 16)->index();
            $table->string('provider', 32);
            $table->string('model', 120)->nullable();
            $table->json('provider_request_ids')->nullable();
            $table->decimal('billed_coins', 10, 2)->default(0);
            $table->unsignedInteger('cost_rupiah')->default(0);
            $table->string('error_code', 32)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['content_item_id', 'status']);
        });

        Schema::create('content_image_candidates', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('content_image_generation_id')->constrained('content_image_generations');
            $table->unsignedTinyInteger('position');
            $table->string('disk', 32);
            $table->string('path');
            $table->string('checksum_sha256', 64);
            $table->unsignedInteger('size_bytes');
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->timestamp('chosen_at')->nullable();
            $table->foreignId('chosen_by_user_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['content_image_generation_id', 'position'], 'content_image_candidates_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_image_candidates');
        Schema::dropIfExists('content_image_generations');
    }
};
