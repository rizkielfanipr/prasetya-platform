<?php

declare(strict_types=1);

namespace App\Http\Controllers\BackOffice\Content;

use App\Domain\Auth\Models\User;
use App\Domain\Content\Actions\AcceptPlanEntry;
use App\Domain\Content\Actions\RejectPlanEntry;
use App\Domain\Content\Exceptions\ContentActionRefused;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlan;
use App\Domain\Content\Hermes\Models\ContentWeeklyPlanEntry;
use App\Http\Presenters\ContentProposalPresenter;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Usulan Hermes (ADR-0019 §5): a person reviews a weekly plan proposal in the Kalender. Accepting an entry creates a
 * Draft item as that person; rejecting creates nothing. Hermes never reaches these routes.
 */
final class ContentProposalController
{
    public function show(ContentWeeklyPlan $plan): JsonResponse
    {
        return new JsonResponse(ContentProposalPresenter::detail($plan));
    }

    public function accept(Request $request, ContentWeeklyPlan $plan, ContentWeeklyPlanEntry $entry, AcceptPlanEntry $accept): RedirectResponse
    {
        return $this->attempt(fn (): RedirectResponse => back()->with('success', "Draft \"{$accept($entry, $this->actor($request))->title}\" dibuat dari usulan Hermes."));
    }

    public function reject(Request $request, ContentWeeklyPlan $plan, ContentWeeklyPlanEntry $entry, RejectPlanEntry $reject): RedirectResponse
    {
        return $this->attempt(function () use ($request, $plan, $entry, $reject): RedirectResponse {
            $reject($plan, $entry, $this->actor($request));

            return back()->with('success', 'Usulan ditolak.');
        });
    }

    public function rejectRemaining(Request $request, ContentWeeklyPlan $plan, RejectPlanEntry $reject): RedirectResponse
    {
        return $this->attempt(fn (): RedirectResponse => back()->with('success', "{$reject($plan, null, $this->actor($request))} usulan tersisa ditolak."));
    }

    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (ContentActionRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }
    }

    private function actor(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
