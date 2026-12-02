<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\VisitorProfile;
use App\Support\Sanitizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Module 1.3 Visitor Management.
 *
 * Visitors register and get verified through the mobile app (and the
 * Records Officer module's verification actions). The Warden can search the
 * list and open a visitor to view their profile, their relationship to each
 * PDL, their visit history and their flags.
 *
 * The Warden's only write action here is switching the visitor's ACCOUNT on
 * or off (accounts.status). That is separate from verification
 * (visitor_profiles.verification_status), which this never changes: a
 * verified visitor who is deactivated and later reactivated is still verified.
 */
class VisitorController extends Controller
{
    /**
     * GET admin/visitors — the visitor list.
     *
     * How it works: rows() loads the visitors matching the search and the
     * card filter (?filter=verified|pending); the summary cards are counted
     * separately over ALL visitors; then the list is paged and rendered.
     */
    public function index(Request $request): View
    {
        $search = Sanitizer::text($request->query('q'));

        // Clicking a summary card filters the list: ?filter=verified|pending.
        $filter = $request->query('filter');
        // ?filter=reports (from the sidebar badge): a Front Desk report waiting for review.
        $filter = in_array($filter, ['verified', 'pending', 'reports'], true) ? $filter : null;

        $visitors = self::rows($search, $filter);

        // The cards always count ALL visitors, whatever the search or filter.
        $verified = VisitorProfile::where('verification_status', 'verified')->count();
        $pending = VisitorProfile::where('verification_status', 'pending')->count();
        $total = VisitorProfile::count();

        $summary = [
            ['label' => 'Total Visitors', 'value' => (string) $total, 'icon' => 'visitor', 'accent' => 'info',
                'href' => route('admin.visitors.index'), 'active' => $filter === null && $search === null],
            ['label' => 'Verified', 'value' => (string) $verified, 'icon' => 'check-circle', 'accent' => 'success',
                'href' => route('admin.visitors.index', ['filter' => 'verified']), 'active' => $filter === 'verified'],
            ['label' => 'Pending Verification', 'value' => (string) $pending, 'icon' => 'clock', 'accent' => 'warning',
                'href' => route('admin.visitors.index', ['filter' => 'pending']), 'active' => $filter === 'pending'],
        ];

        $filterLabel = ['verified' => 'Verified visitors', 'pending' => 'Visitors pending verification',
            'reports' => 'Visitors with an incident report waiting for review'][$filter] ?? null;

        $visitors = Pages::of($visitors);

        return view('admin.visitors.index', [
            'visitors' => $visitors,
            'summary' => $summary,
            'search' => $search,
            'filter' => $filter,
            'filterLabel' => $filterLabel,
            'totalVisitors' => $total,
        ]);
    }

    /** View one visitor: profile, relationship to each PDL, visit history, flags. */
    public function show(VisitorProfile $visitor): View
    {
        // Laravel finds the visitor from {visitor} in the URL (404 if missing).
        // Then load everything the page shows in one go:
        //  - relationships: closest tier first, each with its PDL
        //  - flags: newest first, with who raised / resolved them
        //  - visitRequests: the latest 50 visits with PDL and schedule
        $visitor->load([
            'account',
            'relationships' => fn ($q) => $q->orderByDesc('priority_tier')->with('pdl'),
            // Pending reports first (they need a decision), then newest first.
            'flags' => fn ($q) => $q->orderByRaw("CASE WHEN status = 'pending_review' THEN 0 ELSE 1 END")
                ->orderByDesc('created_at')->with(['flaggedBy', 'resolvedBy', 'reviewedBy', 'relatedVisit.pdl', 'relatedVisit.schedule']),
            'restrictionActions' => fn ($q) => $q->orderByDesc('action_id')->with(['staff', 'flag']),
            'visitRequests' => fn ($q) => $q->with(['pdl', 'schedule', 'sessionSchedules'])->orderByDesc('visit_request_id')->limit(50),
        ]);

        return view('admin.visitors.show', [
            'visitor' => $visitor,
            // How many of the visitor's flags are still open.
            'activeFlags' => $visitor->flags->filter->isActive()->count(),
            'upcomingVisits' => $this->upcomingVisitCount($visitor),
        ]);
    }

    /**
     * POST admin/visitors/{visitor}/flags/{flag}/confirm — behind `reauth`.
     * The Warden confirms a pending Front Desk report.
     */
    public function confirmFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);

        return \App\Http\Controllers\VisitorController::confirmReport(
            $request, $flag, $request->user()?->staffProfile?->staff_id);
    }

    /**
     * POST admin/visitors/{visitor}/flags/{flag}/dismiss — behind `reauth`.
     * The Warden dismisses a pending report, or a CONFIRMED flag to correct
     * a mistake (only the Warden may; VisitorFlagService::dismiss).
     */
    public function dismissFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);

        return \App\Http\Controllers\VisitorController::dismissReport(
            $request, $flag, $request->user()?->staffProfile?->staff_id);
    }

    /**
     * Phase 3b Warden actions — all behind `reauth` (password) and all with
     * a required reason, recorded in the restriction history and the audit
     * log (VisitorFlagService). Correcting a mistake (Dismiss / Reinstate)
     * is kept apart from lifting a legitimate restriction (Resolve, Revise,
     * Lift bar).
     */
    public function holdFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);

        return \App\Http\Controllers\VisitorController::holdReport($request, $flag, $this->wardenStaffId($request));
    }

    public function releaseHoldFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);

        return \App\Http\Controllers\VisitorController::releaseHoldReport($request, $flag, $this->wardenStaffId($request));
    }

    public function resolveFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);
        $reason = \App\Http\Controllers\VisitorController::validatedReason($request);
        $staffId = $this->wardenStaffId($request);

        return \App\Http\Controllers\VisitorController::runFlagAction(
            fn ($flags) => $flags->resolve($flag, $staffId, $reason),
            'Flag resolved. It stays on the visitor\'s record.');
    }

    public function reviseFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);
        $validated = $request->validate([
            'until_resolved' => ['sometimes', 'boolean'],
            'end_date' => ['nullable', 'required_unless:until_resolved,1', 'date_format:Y-m-d'],
        ], [
            'end_date.required_unless' => 'Choose the new end date, or tick "Until resolved".',
            'end_date.date_format' => 'Choose a valid end date.',
        ]);
        $reason = \App\Http\Controllers\VisitorController::validatedReason($request);
        $staffId = $this->wardenStaffId($request);
        $endDate = $request->boolean('until_resolved') ? null : ($validated['end_date'] ?? null);

        return \App\Http\Controllers\VisitorController::runFlagAction(
            fn ($flags) => $flags->revise($flag, $staffId, $endDate, $reason),
            'Duration revised.');
    }

    public function reinstateFlag(Request $request, VisitorProfile $visitor, \App\Models\VisitorFlag $flag): RedirectResponse
    {
        abort_unless($flag->visitor_id === $visitor->visitor_id, 404);
        $reason = \App\Http\Controllers\VisitorController::validatedReason($request);
        $staffId = $this->wardenStaffId($request);

        return \App\Http\Controllers\VisitorController::runFlagAction(
            fn ($flags) => $flags->reinstate($flag, $staffId, $reason),
            'Flag reinstated as it was before the dismissal.');
    }

    public function liftBar(Request $request, VisitorProfile $visitor): RedirectResponse
    {
        $reason = \App\Http\Controllers\VisitorController::validatedReason($request);
        $staffId = $this->wardenStaffId($request);

        return \App\Http\Controllers\VisitorController::runFlagAction(
            fn ($flags) => $flags->liftBar($visitor, $staffId, $reason),
            'Permanent bar lifted. Every violation stays on record; only new ones count toward the limit.');
    }

    private function wardenStaffId(Request $request): ?int
    {
        $id = $request->user()?->staffProfile?->staff_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * PATCH admin/visitors/{visitor}/account-status  (action=deactivate|reactivate)
     *
     * Behind `reauth`: the Warden re-enters their own password. Deactivating
     * needs a reason, signs the visitor out of the app everywhere and is
     * refused at the gate (Front Desk). Visits are not cancelled.
     */
    public function setAccountStatus(Request $request, VisitorProfile $visitor): RedirectResponse
    {
        // 1. Validate: the action must be deactivate or reactivate, and a
        //    reason (max 200 chars) is required only when deactivating.
        $data = $request->validate([
            'action' => ['required', 'in:deactivate,reactivate'],
            'reason' => ['nullable', 'required_if:action,deactivate', 'string', 'max:200'],
        ], [
            'reason.required_if' => 'Give a reason for deactivating this account.',
        ]);

        // Every outcome returns to this visitor's profile page.
        $back = redirect()->route('admin.visitors.show', $visitor->visitor_id);

        // 2. Some visitor profiles have no login account (nothing to switch).
        if (! $visitor->account_id) {
            return $back->with('status', 'This visitor has no account to switch on or off.');
        }

        // 3. The status we want to end up with, and the cleaned reason.
        $target = $data['action'] === 'deactivate' ? 'inactive' : 'active';
        $reason = Sanitizer::text($data['reason'] ?? null);

        // 4. Save the new status. $changed is false when the account already
        //    had that status (nothing to do).
        // Row lock, like Admin → Users: two Wardens acting at once are applied
        // in turn, and the sign-out always matches the status that was saved.
        $changed = DB::transaction(function () use ($visitor, $target) {
            $locked = Account::whereKey($visitor->account_id)
                ->whereHas('role', fn ($q) => $q->where('role_name', 'Visitor'))
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === $target) {
                return false;
            }

            $locked->status = $target;
            $locked->save();

            if ($target !== 'active') {
                $locked->signOutEverywhere();
            }

            return true;
        });

        if (! $changed) {
            return $back->with('status', $target === 'active'
                ? "{$visitor->full_name}'s account is already active."
                : "{$visitor->full_name}'s account is already deactivated.");
        }

        // 5. Audit log (includes the reason when deactivating).
        AuditLog::record(
            'update',
            'accounts',
            (int) $visitor->account_id,
            Str::limit($target === 'active'
                ? "Reactivated visitor {$visitor->full_name}'s account (password re-confirmed)"
                : "Deactivated visitor {$visitor->full_name}'s account (password re-confirmed). Reason: {$reason}", 250),
            Module::CODE_VISITOR_MANAGEMENT
        );

        // 6. Tell the Warden what happened. When deactivating, also say how
        //    many upcoming visits are still booked (they are not cancelled).
        if ($target === 'active') {
            return $back->with('status', "{$visitor->full_name}'s account is active again. They can sign in to the app; their verification is unchanged.");
        }

        $upcoming = $this->upcomingVisitCount($visitor);
        $note = $upcoming > 0
            ? " {$upcoming} upcoming " . Str::plural('visit', $upcoming) . ' stay booked (not cancelled); the Front Desk will refuse check-in while the account is inactive.'
            : '';

        return $back->with('status', "{$visitor->full_name}'s account is deactivated and signed out of the app.{$note}");
    }

    /** Pending or confirmed visits from today on (shown before/after deactivating). */
    private function upcomingVisitCount(VisitorProfile $visitor): int
    {
        return $visitor->visitRequests()
            ->whereIn('status', ['pending', 'confirmed'])
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '>=', now()->toDateString()))
            ->count();
    }

    /**
     * Names of verified visitors — kept as a static helper since
     * Admin\CheckinController's view historically referenced it, though
     * check-in/out is now fully read-only and driven by real gate scans.
     */
    public static function verifiedNames(): array
    {
        return VisitorProfile::where('verification_status', 'verified')->pluck('full_name')->all();
    }

    /**
     * Visitors matching the search and filter, as arrays for the table.
     *
     * How it works: the search matches the visitor's name (either order),
     * contact number, sign-in email, or the name / number of any PDL they
     * are linked to. Each row shows the visitor's top-priority PDL, plus how
     * many other PDLs they are linked to ('more_pdls').
     */
    private static function rows(?string $search, ?string $filter = null): array
    {
        $like = $search !== null ? Sanitizer::like($search) : null;

        // Also match a contact number typed without the spaces / dashes it was saved with.
        $digits = $search !== null ? preg_replace('/\D+/', '', $search) : '';
        $likeDigits = $digits !== '' ? '%' . $digits . '%' : null;

        return VisitorProfile::query()
            ->with(['account:account_id,status', 'relationships' => fn ($q) => $q->orderByDesc('priority_tier')->with('pdl')])
            ->when($filter === 'reports', fn ($query) => $query->whereHas('flags', fn ($f) => $f->pendingReview()))
            ->when(in_array($filter, ['verified', 'pending'], true), fn ($query) => $query->where('verification_status', $filter))
            ->when($like, function ($query) use ($like, $likeDigits, $search) {
                $query->where(function ($q) use ($like, $likeDigits, $search) {
                    $q->where('full_name', 'like', $like)
                        // "Dela Cruz, Juan" (the list form) as well as "Juan Dela Cruz".
                        ->orWhere(fn ($n) => $n->whereNameMatches((string) $search))
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('contact_number', 'like', $like)
                        ->orWhereHas('account', function ($a) use ($like) {
                            $a->where('email', 'like', $like);
                        })
                        ->orWhereHas('relationships', function ($r) use ($like) {
                            $r->whereHas('pdl', function ($p) use ($like) {
                                $p->where(function ($w) use ($like) {
                                    $w->where('full_name', 'like', $like)->orWhere('pdl_number', 'like', $like);
                                });
                            });
                        });

                    // Compare digits only: the saved number has its spaces,
                    // dashes and + removed before matching.
                    if ($likeDigits !== null) {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(contact_number, ' ', ''), '-', ''), '+', '') like ?", [$likeDigits]);
                    }
                });
            })
            ->orderByName()
            ->get()
            ->map(function ($visitor) {
                // Relationships are sorted by priority, so first() is the main PDL.
                $relationship = $visitor->relationships->first();

                return [
                    'id' => $visitor->visitor_id,
                    'full_name' => $visitor->full_name,
                    'list_name' => $visitor->listName(),
                    'photo' => $visitor->photoUrl(),
                    'contact_number' => $visitor->contact_number,
                    'related_pdl_name' => $relationship?->pdl?->listName() ?? '—',
                    'related_pdl_number' => $relationship?->pdl?->pdl_number ?? '—',
                    'more_pdls' => max(0, $visitor->relationships->count() - 1),
                    'relationship_type' => $relationship?->relationship_type ?? 'unknown_or_other',
                    'verification_status' => $visitor->verification_status,
                    'account_status' => $visitor->account?->status,
                ];
            })
            ->all();
    }
}
