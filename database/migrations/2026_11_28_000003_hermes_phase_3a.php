<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hermes phase 3a (ADR-0019 §5): a token writes for one person, research lands as a research run with a summary, and a
 * weekly plan lands as a proposal whose entries a person accepts or rejects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hermes_service_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('acting_user_id')->nullable()->after('abilities');
            $table->foreign('acting_user_id', 'hst_actor_fk')->references('id')->on('users');
        });

        Schema::table('content_research_runs', function (Blueprint $table): void {
            $table->text('summary')->nullable()->after('query');
            $table->unsignedBigInteger('content_agent_run_id')->nullable()->after('content_item_id');
            $table->foreign('content_agent_run_id', 'crr_agent_run_fk')->references('id')->on('content_agent_runs');
        });

        Schema::create('content_weekly_plans', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id');
            $table->unsignedBigInteger('content_brand_id');
            $table->unsignedBigInteger('content_agent_run_id');
            $table->date('week_start');
            $table->string('objective', 300);
            $table->text('strategy');
            $table->json('research_run_ids')->nullable();
            $table->string('status', 16);
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique('public_id', 'cwp_public_unique');
            $table->index(['content_brand_id', 'week_start', 'status'], 'cwp_brand_week_idx');
            $table->foreign('content_brand_id', 'cwp_brand_fk')->references('id')->on('content_brands');
            $table->foreign('content_agent_run_id', 'cwp_agent_run_fk')->references('id')->on('content_agent_runs');
            $table->foreign('created_by_user_id', 'cwp_user_fk')->references('id')->on('users');
        });

        Schema::create('content_weekly_plan_entries', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id');
            $table->unsignedBigInteger('content_weekly_plan_id');
            $table->unsignedTinyInteger('position');
            $table->timestamp('planned_at');
            $table->text('idea');
            $table->unsignedBigInteger('content_theme_id')->nullable();
            $table->unsignedBigInteger('content_campaign_id')->nullable();
            $table->string('topic', 200)->nullable();
            $table->string('rationale', 500)->nullable();
            $table->json('source_ids')->nullable();
            $table->json('warnings')->nullable();
            $table->string('decision', 16);
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('content_item_id')->nullable();
            $table->timestamps();

            $table->unique('public_id', 'cwpe_public_unique');
            $table->unique(['content_weekly_plan_id', 'position'], 'cwpe_position_unique');
            $table->foreign('content_weekly_plan_id', 'cwpe_plan_fk')->references('id')->on('content_weekly_plans');
            $table->foreign('content_theme_id', 'cwpe_theme_fk')->references('id')->on('content_themes');
            $table->foreign('content_campaign_id', 'cwpe_campaign_fk')->references('id')->on('content_campaigns');
            $table->foreign('decided_by_user_id', 'cwpe_user_fk')->references('id')->on('users');
            $table->foreign('content_item_id', 'cwpe_item_fk')->references('id')->on('content_items');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_weekly_plan_entries');
        Schema::dropIfExists('content_weekly_plans');
        Schema::table('content_research_runs', function (Blueprint $table): void {
            $table->dropForeign('crr_agent_run_fk');
            $table->dropColumn(['summary', 'content_agent_run_id']);
        });
        Schema::table('hermes_service_tokens', function (Blueprint $table): void {
            $table->dropForeign('hst_actor_fk');
            $table->dropColumn('acting_user_id');
        });
    }
};
