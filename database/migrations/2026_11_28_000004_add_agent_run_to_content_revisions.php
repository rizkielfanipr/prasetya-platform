<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Hermes phase 3b (ADR-0019 §5): a revision Hermes wrote names its agent run; its author is the token's person. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_revisions', function (Blueprint $table): void {
            $table->unsignedBigInteger('content_agent_run_id')->nullable()->after('generation_run_id');
            $table->foreign('content_agent_run_id', 'crev_agent_run_fk')->references('id')->on('content_agent_runs');
        });
    }

    public function down(): void
    {
        Schema::table('content_revisions', function (Blueprint $table): void {
            $table->dropForeign('crev_agent_run_fk');
            $table->dropColumn('content_agent_run_id');
        });
    }
};
