<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One Hermes session for one brand (ADR-0019 §3): an audit and limit envelope, never a permission grant. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_agent_runs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id');
            $table->unsignedBigInteger('hermes_service_token_id');
            $table->unsignedBigInteger('content_brand_id');
            $table->string('objective', 500);
            $table->string('status', 16);
            $table->unsignedInteger('tool_call_count')->default(0);
            $table->unsignedInteger('max_tool_calls');
            $table->timestamp('expires_at');
            $table->decimal('spent_usd', 10, 6)->nullable();
            $table->string('outcome', 1000)->nullable();
            $table->json('trace_summary')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique('public_id', 'car_public_unique');
            $table->index(['hermes_service_token_id', 'status'], 'car_token_status_idx');
            $table->foreign('hermes_service_token_id', 'car_token_fk')->references('id')->on('hermes_service_tokens');
            $table->foreign('content_brand_id', 'car_brand_fk')->references('id')->on('content_brands');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_agent_runs');
    }
};
