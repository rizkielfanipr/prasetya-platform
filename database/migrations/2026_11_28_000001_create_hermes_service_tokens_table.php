<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Service tokens for the Hermes internal tool API (ADR-0019). Only the SHA-256 of a token is stored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hermes_service_tokens', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id');
            $table->string('name', 120);
            $table->char('token_hash', 64);
            $table->json('abilities');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique('public_id', 'hst_public_unique');
            $table->unique('token_hash', 'hst_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hermes_service_tokens');
    }
};
