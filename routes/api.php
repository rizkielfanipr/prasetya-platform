<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\DuitkuWebhookController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PackageController;
use App\Http\Controllers\Internal\Content\AgentRunController;
use App\Http\Controllers\Internal\Content\HermesToolController;
use App\Http\Controllers\Internal\Content\HermesWriteController;
use App\Http\Middleware\AuthenticateHermes;
use App\Http\Middleware\EnforceApiOrigin;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('health', HealthController::class)->middleware('throttle:api')->name('api.health');

    Route::middleware('throttle:api')->group(function (): void {
        Route::get('packages', PackageController::class)->name('api.packages');
        Route::get('orders/{order:public_id}', [OrderController::class, 'show'])->name('api.orders.show');
        Route::get('orders/{order:public_id}/payment-status', [OrderController::class, 'paymentStatus'])->name('api.orders.payment-status');
    });

    Route::middleware([EnforceApiOrigin::class, 'throttle:api-mutations'])->group(function (): void {
        Route::post('orders', [OrderController::class, 'store'])->name('api.orders.store');
        Route::post('orders/{order:public_id}/checkout', CheckoutController::class)->name('api.orders.checkout');
    });

    Route::post('webhooks/duitku', DuitkuWebhookController::class)->middleware('throttle:webhooks')->name('api.webhooks.duitku');
});

// Hermes internal tools (ADR-0019). 404 unless CONTENT_HERMES_ENABLED; production blocks /api/internal/* at the web server.
Route::middleware('throttle:hermes')->prefix('internal/content')->name('internal.content.')->group(function (): void {
    Route::middleware(AuthenticateHermes::class.':content:read')->group(function (): void {
        Route::post('agent-runs', [AgentRunController::class, 'start'])->name('agent_runs.start');
        Route::post('tools/complete_agent_run', [AgentRunController::class, 'complete'])->name('complete_agent_run');

        foreach ([
            'get_brand_profile' => 'brandProfile',
            'get_content_rules' => 'contentRules',
            'get_active_campaigns' => 'activeCampaigns',
            'get_approved_product_facts' => 'productFacts',
            'get_recent_content' => 'recentContent',
            'get_content_performance' => 'contentPerformance',
            'find_similar_topics' => 'similarTopics',
            'get_weekly_planning_constraints' => 'weeklyPlanningConstraints',
            'get_item_draft' => 'itemDraft',
            'get_hermes_activity' => 'hermesActivity',
        ] as $tool => $method) {
            Route::post("tools/{$tool}", [HermesToolController::class, $method])->name($tool);
        }
    });

    // Writes (§5): each checks its own ability and that the token writes for an active person.
    Route::post('tools/submit_research', [HermesWriteController::class, 'research'])
        ->middleware(AuthenticateHermes::class.':content:research,write')->name('submit_research');
    Route::post('tools/submit_weekly_plan_draft', [HermesWriteController::class, 'weeklyPlan'])
        ->middleware(AuthenticateHermes::class.':content:plan,write')->name('submit_weekly_plan_draft');
    Route::post('tools/submit_revision_draft', [HermesWriteController::class, 'revisionDraft'])
        ->middleware(AuthenticateHermes::class.':content:draft,write')->name('submit_revision_draft');
});
