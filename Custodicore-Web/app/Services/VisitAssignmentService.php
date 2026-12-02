<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\EligibilityAssessment;
use App\Models\FacilityVisitationRule;
use App\Models\Module;
use App\Models\Notification;
use App\Models\Pdl;
use App\Models\SystemSetting;
use App\Models\VisitorPdlRelationship;
use App\Models\VisitCheckin;
use App\Models\VisitorProfile;
use App\Models\VisitRequest;
use App\Models\VisitSchedule;
use App\Models\VisitSession;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Visit requests have two distinct entry paths:
 *
 *   Staff assigns:    assign()               -> pending_confirmation -> visitor confirms (confirmed)
 *                                                                       or declines (declined)
 *                     (a walk-in without the app: confirmed at once, see usesNoApp())
 *   Visitor books:    submitVisitorRequest() -> confirmed at once (no approval step); a visitor
 *                     who does not meet every rule is refused instead
 *
 * `assigned` is staff review only — the visitor API never confirms or
 * declines it. Both paths reserve schedule capacity on creation.
 *
 * The visitor may cancel their own `assigned` or `confirmed` visit until its
 * first session starts (cancelByVisitor()): -> declined, seats released, QR void.
 *
 * A visit is one day with one PDL and covers one or more sessions
 * (visit_sessions): a visitor request may take the morning, the afternoon or
 * both (whole day); a staff assignment takes one schedule. A visitor holds
 * at most one visit per calendar day, so visits only ONE PDL that day, even
 * with several verified relationships (assertVisitorMayBook). The visit carries
 * the status lifecycle and counts once toward visit.max_per_week; each
 * session holds one seat on its schedule, reserved and released together.
 *
 * Time-based transitions (`php artisan visits:expire`):
 *   pending_confirmation -> cancelled  once confirmation_deadline passes (seats released)
 *   assigned             -> cancelled  once the visit date is before today, still unreviewed
 *                                       (seats released)
 *   confirmed            -> no_show    once the visit date is before today, never checked in
 *   confirmed            -> completed  once the visit date is before today, entered and exited
 *                                       but never finally checked out (left at the midday break)
 */
class VisitAssignmentService
{
    public function __construct(
        private ScheduleAvailabilityService $availability
    ) {
    }

    /** Statuses that still occupy a schedule slot. */
    public const CAPACITY_STATUSES = [
        'assigned',
        'pending_confirmation',
        'confirmed',
        'completed',
        'no_show',
    ];

    /**
     * The week is the Monday–Sunday week of the chosen visit date, not the
     * week the request is made in. The visitor API also sends
     * WEEKLY_LIMIT_CODE with it, which the app matches instead of this text.
     */
    public const WEEKLY_LIMIT_MESSAGE = 'You have reached the maximum of 2 visits allowed for the Monday–Sunday week of the selected date.';

    public static function weeklyLimitMessage(int $limit): string
    {
        $number = $limit === 1 ? '1 visit' : "{$limit} visits";

        return "You have reached the maximum of {$number} allowed for the Monday–Sunday week of the selected date.";
    }

    /** Machine-readable `code` of a weekly-limit rejection (visitor API). */
    public const WEEKLY_LIMIT_CODE = 'weekly_limit';

    /** One PDL per visitor per day: the visitor already has a visit with a different PDL that date. */
    public const ONE_PDL_PER_DAY_MESSAGE = 'You already have a visit with another PDL on this date. Visitors may visit only one PDL per day.';

    public const STAFF_ONE_PDL_PER_DAY_MESSAGE = 'This visitor already has a visit with another PDL on this date. Visitors may visit only one PDL per day.';

    /**
     * cancellation_reason of a visitor request that expired unreviewed (shown to the visitor).
     * Expiry and staff rejection share the 'cancelled' status; this exact text is what
     * tells them apart (API "request_expired" state, rejection-form validation, tests).
     * Do not change it without updating that logic and its tests.
     */
    public const REVIEW_EXPIRED_REASON = 'The visit date passed before the request was reviewed.';

    /**
     * cancellation_reason of a visit cancelled because its PDL left custody or
     * has a restriction on the visit date (shown to the visitor). Generic on
     * purpose: the actual reason is staff-only and kept in the audit log.
     */
    public const PDL_UNAVAILABLE_REASON = 'The PDL is not available for visitation on this date. Please contact the facility.';

    /** Why a flagged visitor cannot book (and why their covered visits were cancelled). */
    public const FLAGGED_VISITOR_MESSAGE = 'Your account has an active flag, so visits cannot be booked for this date. Please contact the facility.';

    /** Why a visitor who reached VisitorFlag::BAR_AFTER_VIOLATIONS cannot book. */
    public const BARRED_VISITOR_MESSAGE = 'Your account has reached the limit of violations, so you can no longer book visits. Please contact the facility.';
    /**
     * Why a visitor whose account is on hold (an officer held a pending report) cannot book. Generic
     * on purpose: visitors are never told about a report still under review.
     */
    public const HOLD_VISITOR_MESSAGE = 'Your account is on hold pending review by the facility, so visits cannot be booked right now. Please contact the facility.';
    /** cancellation_reason of a visit whose visitor was denied entry at the gate. */
    public const DENIED_AT_GATE_REASON = 'Entry was denied at the gate. Please contact the facility.';

    /** Statuses the visitor may cancel themselves (cancelByVisitor); `pending_confirmation` is declined instead. */
    public const VISITOR_CANCELLABLE = ['assigned', 'confirmed'];

    /** Statuses cancelled when the PDL becomes unavailable (`assigned` goes through review). */
    private const CANCELLABLE_WHEN_PDL_UNAVAILABLE = ['confirmed', 'pending_confirmation'];

    /**
     * @param  array{visitor_id:int,pdl_id:int,relationship_id:int,schedule_id:int,confirmation_deadline?:string|null}  $input
     */
    public function assign(array $input): VisitRequest
    {
        $visitor = VisitorProfile::with('account')->find($input['visitor_id']);
        $pdl = Pdl::with('activeRestrictions')->find($input['pdl_id']);
        $relationship = VisitorPdlRelationship::find($input['relationship_id']);
        $schedule = VisitSchedule::with('rule')->find($input['schedule_id']);

        $this->assertVisitorAssignable($visitor);
        $this->assertNoReplacementPending($visitor);
        $this->assertPdlAssignable($pdl, $schedule?->schedule_date);
        $this->assertRelationshipAssignable($relationship, $visitor, $pdl);
        $this->assertScheduleAssignable($schedule, $pdl);
        $this->assertSessionNotEnded($schedule);
        $this->assertClearedToBook($visitor, $relationship, $schedule->schedule_date);

        // A walk-in without the app cannot confirm it there: confirmed at once.
        $confirmNow = $visitor->usesNoApp();
        $deadline = $confirmNow ? null : $this->resolveDeadline($input['confirmation_deadline'] ?? null);

        return DB::transaction(function () use ($visitor, $pdl, $relationship, $schedule, $deadline, $confirmNow) {
            // Lock order: visitor, then schedule (see lockVisitor()).
            $this->lockVisitor($visitor);
            $schedule = VisitSchedule::whereKey($schedule->schedule_id)->lockForUpdate()->first();

            if (! $schedule->hasOpenSlots() || $this->occupiedSlots($schedule) >= $schedule->max_capacity) {
                throw ValidationException::withMessages([
                    'schedule_id' => 'This schedule is full. Choose another available slot.',
                ]);
            }

            $this->assertVisitorMayBook($visitor, $pdl, $schedule);

            $visitRequest = VisitRequest::create([
                'visitor_id' => $visitor->visitor_id,
                'pdl_id' => $pdl->pdl_id,
                'relationship_id' => $relationship->relationship_id,
                'schedule_id' => $schedule->schedule_id,
                'status' => $confirmNow ? 'confirmed' : 'pending_confirmation',
                'confirmed_at' => $confirmNow ? now() : null,
                'confirmation_deadline' => $deadline,
            ]);

            $schedule->reserveSlot();

            EligibilityAssessment::assessFor($visitRequest->fresh([
                'visitor.idDocuments',
                'visitor.flags',
                'pdl.restrictions',
                'relationship',
            ]));

            $this->recordStaffAssignment($visitRequest, $visitor, $pdl, $this->scheduleLabel($schedule));

            return $visitRequest->fresh(['visitor', 'pdl', 'relationship', 'schedule', 'eligibilityAssessment']);
        });
    }

    /**
     * A visitor's own booking of one visit: one day with one or more of its
     * sessions ($startTimes, e.g. ['09:00', '13:00'] for the whole day). The
     * sessions form ONE visit — one weekly-limit count, one QR — and each
     * reserves a seat on its own schedule. Every session must be available
     * exactly as GET /api/schedules/availability reports it — a session the
     * Record Officer created and left open with seats.
     *
     * There is no approval step: the visit is `confirmed` at once. A visitor
     * who does not meet every rule (account approved, relationship verified
     * with its requirements complete, no flag covering the visit date, PDL
     * visitable) is refused here instead (assertClearedToBook()).
     *
     * @param  string|array<int, string>  $startTimes
     */
    public function submitVisitorRequest(
        VisitorProfile $visitor,
        VisitorPdlRelationship $relationship,
        CarbonImmutable $date,
        string|array $startTimes
    ): VisitRequest {
        return $this->bookSessions(
            $visitor, $relationship, $date, $startTimes, 'confirmed', null,
            'You already have a visit with this PDL on this date.',
            self::ONE_PDL_PER_DAY_MESSAGE,
            function (VisitRequest $visitRequest, Pdl $pdl) use ($visitor) {
                $scheduleLabel = $this->visitLabel($visitRequest);

                Notification::notify(
                    $visitor->account_id,
                    'visit_confirmed',
                    'Visit Confirmed',
                    "Your visit with {$pdl->full_name} on {$scheduleLabel} is confirmed. Arrive 15 minutes early with valid ID.",
                    'visit_requests',
                    $visitRequest->visit_request_id
                );

                AuditLog::record(
                    'create',
                    'visit_requests',
                    $visitRequest->visit_request_id,
                    "Visitor booked visit for {$visitor->full_name} → {$pdl->full_name} ({$scheduleLabel})",
                    Module::CODE_VISIT_SCHEDULING
                );
            }
        );
    }

    /**
     * Record Officer assigns one visit on one day with one or more sessions
     * (both = whole day), the staff twin of submitVisitorRequest. Sessions must
     * already be created and open in Manage Visitor Slots. The visit is
     * `pending_confirmation` until the visitor confirms it in the app; for a
     * walk-in without the app (VisitorProfile::usesNoApp) it is `confirmed`
     * at once, since they agreed the date with the officer directly.
     *
     * @param  array<int, string>  $startTimes
     */
    public function assignSessions(
        VisitorProfile $visitor,
        VisitorPdlRelationship $relationship,
        CarbonImmutable $date,
        array $startTimes,
        mixed $confirmationDeadline = null
    ): VisitRequest {
        $confirmNow = $visitor->loadMissing('account')->usesNoApp();

        return $this->bookSessions(
            $visitor, $relationship, $date, $startTimes,
            $confirmNow ? 'confirmed' : 'pending_confirmation',
            $confirmNow ? null : $this->resolveDeadline($confirmationDeadline),
            'This visitor already has a visit with this PDL on this date.',
            self::STAFF_ONE_PDL_PER_DAY_MESSAGE,
            fn (VisitRequest $visitRequest, Pdl $pdl) => $this->recordStaffAssignment(
                $visitRequest, $visitor, $pdl, $this->visitLabel($visitRequest)
            )
        );
    }

    /**
     * Notification and audit entry of a staff-assigned visit: a request for
     * the visitor to confirm in the app, or, when it was confirmed at once
     * (walk-in without the app), the confirmed visit.
     */
    private function recordStaffAssignment(VisitRequest $visitRequest, VisitorProfile $visitor, Pdl $pdl, string $scheduleLabel): void
    {
        $confirmed = $visitRequest->status === 'confirmed';

        Notification::notify(
            $visitor->account_id,
            $confirmed ? 'visit_confirmed' : 'visits',
            $confirmed ? 'Visit Scheduled' : 'Visit Assigned — Confirmation Required',
            $confirmed
                ? "A visit with {$pdl->full_name} is scheduled for {$scheduleLabel}. Arrive 15 minutes early with valid ID."
                : "A visit with {$pdl->full_name} has been assigned for {$scheduleLabel}. Please confirm or decline in the app.",
            'visit_requests',
            $visitRequest->visit_request_id
        );

        AuditLog::record(
            'create',
            'visit_requests',
            $visitRequest->visit_request_id,
            "Record Officer assigned visit for {$visitor->full_name} → {$pdl->full_name} ({$scheduleLabel})"
                .($confirmed ? ', confirmed at once (walk-in without the app)' : ''),
            Module::CODE_VISIT_SCHEDULING
        );
    }

    /**
     * Shared core of a visit on one day with one or more sessions: every
     * session must be available as the availability service reports it,
     * each reserves a seat on its own (staff-created) schedule, and the
     * sessions form ONE visit request with $status.
     *
     * @param  string|array<int, string>  $startTimes
     * @param  callable(VisitRequest, Pdl): void  $afterCreate  notifications and audit
     */
    private function bookSessions(
        VisitorProfile $visitor,
        VisitorPdlRelationship $relationship,
        CarbonImmutable $date,
        string|array $startTimes,
        string $status,
        mixed $deadline,
        string $duplicateMessage,
        string $otherPdlMessage,
        callable $afterCreate
    ): VisitRequest {
        if ((int) $relationship->visitor_id !== (int) $visitor->visitor_id) {
            throw ValidationException::withMessages(['relationshipId' => 'Relationship not found.']);
        }

        if (! $relationship->isVerified()) {
            throw ValidationException::withMessages([
                'relationshipId' => 'This relationship has not been verified yet. Visits can only be requested for verified PDL relationships.',
            ]);
        }

        // Released, transferred or deceased: say so plainly, before the
        // slot check reports it only as "not available".
        $custodyMessage = Pdl::whereKey($relationship->pdl_id)->first()?->custodyMessage();
        if ($custodyMessage !== null) {
            throw ValidationException::withMessages(['relationshipId' => $custodyMessage]);
        }

        $startTimes = collect((array) $startTimes)->map(fn ($t) => substr((string) $t, 0, 5))->unique()->sort()->values();

        $slots = [];
        foreach ($startTimes as $startTime) {
            $slot = $this->availability->slotFor($visitor, $relationship, $date, $startTime);
            if (! $slot) {
                throw ValidationException::withMessages([
                    'startTime' => 'There is no visiting slot at this time on the selected date.',
                ]);
            }
            if (! $slot['available']) {
                [$field, $message] = $this->unavailableSlotError($slot['reason']);
                throw ValidationException::withMessages([$field => $message]);
            }
            $slots[] = $slot;
        }

        $visitor->loadMissing('account');
        $pdl = Pdl::with('activeRestrictions')->find($relationship->pdl_id);
        $this->assertVisitorAssignable($visitor);
        $this->assertNoReplacementPending($visitor);
        $this->assertPdlAssignable($pdl, $date);
        $this->assertRelationshipAssignable($relationship, $visitor, $pdl);
        $this->assertClearedToBook($visitor, $relationship, $date);

        return DB::transaction(function () use ($visitor, $pdl, $relationship, $date, $slots, $status, $deadline, $duplicateMessage, $otherPdlMessage, $afterCreate) {
            // Lock order: visitor, then schedules (see lockVisitor()). The
            // schedules are locked in start-time order, so two requests for
            // the same day always take the schedule locks in the same order.
            $this->lockVisitor($visitor);

            $schedules = [];
            foreach ($slots as $slot) {
                // Only a session the Record Officer created can be booked;
                // a request never creates one (availability already reports
                // such a slot as not_published — this is the backstop).
                $schedule = $slot['scheduleId']
                    ? VisitSchedule::with('rule')->whereKey($slot['scheduleId'])->lockForUpdate()->first()
                    : null;
                if (! $schedule) {
                    [$field, $message] = $this->unavailableSlotError(ScheduleAvailabilityService::REASON_NOT_PUBLISHED);
                    throw ValidationException::withMessages([$field => $message]);
                }

                // Re-checked under the lock: the slot may have filled or
                // closed since availability was read.
                $this->assertScheduleAssignable($schedule, $pdl);
                if ($this->occupiedSlots($schedule) >= $schedule->max_capacity) {
                    throw ValidationException::withMessages([
                        'schedule_id' => 'This schedule is full. Choose another available slot.',
                    ]);
                }
                $schedules[] = $schedule;
            }

            $first = $schedules[0];
            $this->assertVisitorMayBook($visitor, $pdl, $first, $duplicateMessage, $otherPdlMessage);

            $visitRequest = VisitRequest::create([
                'visitor_id' => $visitor->visitor_id,
                'pdl_id' => $pdl->pdl_id,
                'relationship_id' => $relationship->relationship_id,
                'schedule_id' => $first->schedule_id,
                'status' => $status,
                // One clock for both, so a booking confirmed at once reads as
                // such (the visitor timeline compares them).
                'assigned_at' => $bookedAt = now(),
                'confirmed_at' => $status === 'confirmed' ? $bookedAt : null,
                'confirmation_deadline' => $deadline,
            ]);

            foreach ($schedules as $schedule) {
                VisitSession::firstOrCreate([
                    'visit_request_id' => $visitRequest->visit_request_id,
                    'schedule_id' => $schedule->schedule_id,
                ]);
                $schedule->reserveSlot();
            }

            EligibilityAssessment::assessFor($visitRequest->fresh([
                'visitor.idDocuments',
                'visitor.flags',
                'pdl.restrictions',
                'relationship',
            ]));

            $afterCreate($visitRequest, $pdl);

            return $visitRequest->fresh(['visitor', 'pdl', 'relationship', 'schedule', 'eligibilityAssessment']);
        });
    }

    /**
     * Visitor confirms a staff-assigned visit: pending_confirmation -> confirmed.
     * Refused once the confirmation deadline or the visit date has passed, or
     * when the visitor, PDL or relationship no longer meets the rules the
     * visit was assigned under.
     */
    public function confirmAssignedVisit(VisitRequest $visitRequest): VisitRequest
    {
        return DB::transaction(function () use ($visitRequest) {
            $visitRequest = $this->lockPendingConfirmation($visitRequest, 'confirm');
            $visitRequest->load(['visitor.account', 'pdl.activeRestrictions', 'relationship', 'schedule']);

            if ($visitRequest->confirmation_deadline?->isPast()) {
                throw ValidationException::withMessages([
                    'confirmation_deadline' => 'The deadline to confirm this visit has passed. Please contact the facility.',
                ]);
            }

            if ($visitRequest->schedule->schedule_date->lt(now()->startOfDay())) {
                throw ValidationException::withMessages([
                    'schedule_id' => 'This visit date has already passed and can no longer be confirmed.',
                ]);
            }

            $this->assertVisitorAssignable($visitRequest->visitor);
            $this->assertPdlAssignable($visitRequest->pdl, $visitRequest->schedule?->schedule_date);
            $this->assertRelationshipAssignable($visitRequest->relationship, $visitRequest->visitor, $visitRequest->pdl);

            $visitRequest->update(['status' => 'confirmed', 'confirmed_at' => now()]);

            // Says the visit is confirmed, not that the visitor attended (that is check-in).
            $scheduleLabel = $this->visitLabel($visitRequest);
            Notification::notify(
                $visitRequest->visitor->account_id,
                'visit_confirmed',
                'Visit Confirmed',
                "You confirmed your visit with {$visitRequest->pdl->full_name} on {$scheduleLabel}. Arrive 15 minutes early with valid ID.",
                'visit_requests',
                $visitRequest->visit_request_id
            );

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                'Visitor confirmed attendance via mobile app', Module::CODE_VISIT_SCHEDULING);

            return $visitRequest->fresh(['pdl', 'schedule']);
        });
    }

    /**
     * Visitor declines a staff-assigned visit: pending_confirmation -> declined,
     * releasing its seats. The row lock and status re-check mean a repeated or
     * racing decline/confirm fails instead of releasing the seats twice.
     */
    public function declineAssignedVisit(VisitRequest $visitRequest, string $reason): VisitRequest
    {
        return DB::transaction(function () use ($visitRequest, $reason) {
            $visitRequest = $this->lockPendingConfirmation($visitRequest, 'decline');

            $visitRequest->update([
                'status' => 'declined',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $this->releaseSessionSlots($visitRequest);

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                'Visitor declined assigned visit via mobile app', Module::CODE_VISIT_SCHEDULING);

            return $visitRequest->fresh(['pdl', 'schedule']);
        });
    }

    /**
     * Visitor cancels their own visit: `assigned` (booked before the review step was removed) or
     * `confirmed` -> `declined`, until the visit's first session starts and
     * never after a check-in. Releases the seat of every session and voids
     * the QR pass. `declined` means "the visitor backed out", the same status
     * as declining a staff assignment (pending_confirmation, which keeps
     * using declineAssignedVisit()). The row lock and status re-check mean a
     * repeated or racing cancel fails instead of releasing the seats twice.
     */
    public function cancelByVisitor(VisitRequest $visitRequest, string $reason): VisitRequest
    {
        return DB::transaction(function () use ($visitRequest, $reason) {
            $locked = VisitRequest::whereKey($visitRequest->visit_request_id)->lockForUpdate()->first();

            if ($locked?->status === 'pending_confirmation') {
                throw ValidationException::withMessages([
                    'status' => 'This visit is waiting for your answer. Use Unable to Attend to decline it.',
                ]);
            }

            if (! $locked || ! in_array($locked->status, self::VISITOR_CANCELLABLE, true)) {
                throw ValidationException::withMessages([
                    'status' => 'This visit can no longer be cancelled.',
                ]);
            }

            if ($locked->checkins()->whereNotNull('check_in_time')->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'You have already checked in for this visit, so it can no longer be cancelled.',
                ]);
            }

            $firstStart = $this->firstSessionStart($locked);
            if (! $firstStart || now()->gte($firstStart)) {
                throw ValidationException::withMessages([
                    'status' => 'This visit has already started and can no longer be cancelled.',
                ]);
            }

            $locked->update([
                'status' => 'declined',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $this->releaseSessionSlots($locked);
            $locked->qrCode()->where('status', 'active')->update(['status' => 'void']);

            $locked->load(['visitor', 'pdl']);
            $scheduleLabel = $this->visitLabel($locked);

            Notification::notify(
                $locked->visitor->account_id,
                'visits',
                'Visit Cancelled',
                "You cancelled your visit with {$locked->pdl->full_name} on {$scheduleLabel}.",
                'visit_requests',
                $locked->visit_request_id
            );

            AuditLog::record('update', 'visit_requests', $locked->visit_request_id,
                "Visitor cancelled visit via mobile app ({$scheduleLabel}). Reason: {$reason}",
                Module::CODE_VISIT_SCHEDULING);

            return $locked->fresh(['pdl', 'schedule']);
        });
    }

    /** Start of the visit's earliest session (app timezone), or null when it has none. */
    private function firstSessionStart(VisitRequest $visitRequest): ?Carbon
    {
        $first = $visitRequest->sessionSchedules()
            ->orderBy('schedule_date')
            ->orderBy('time_slot_start')
            ->first() ?? $visitRequest->schedule;

        return $first
            ? Carbon::parse($first->schedule_date->toDateString().' '.$first->time_slot_start)
            : null;
    }

    /** IDs of staff-assigned visits whose confirmation deadline has passed unanswered. */
    public function overduePendingConfirmationIds(): Collection
    {
        return VisitRequest::where('status', 'pending_confirmation')
            ->whereNotNull('confirmation_deadline')
            ->where('confirmation_deadline', '<', now())
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * pending_confirmation -> cancelled once the confirmation deadline has
     * passed, releasing its seat. Not `declined`: the visitor never answered.
     * The confirmation_deadline is kept so the visit still reads as
     * staff-assigned. Returns false (no change) when the visit was already
     * answered, expired by another run, or is not yet overdue.
     */
    public function expirePendingConfirmation(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (
                ! $visitRequest
                || $visitRequest->status !== 'pending_confirmation'
                || ! $visitRequest->confirmation_deadline?->isPast()
            ) {
                return false;
            }

            $visitRequest->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => 'The confirmation deadline passed without a response.',
            ]);

            $this->releaseSessionSlots($visitRequest);

            $visitRequest->load(['visitor', 'pdl']);
            $scheduleLabel = $this->visitLabel($visitRequest);
            Notification::notify(
                $visitRequest->visitor->account_id,
                'visits',
                'Visit Cancelled — Not Confirmed',
                "Your assigned visit with {$visitRequest->pdl->full_name} on {$scheduleLabel} was cancelled because it was not confirmed before the deadline. Please contact the facility to reschedule.",
                'visit_requests',
                $visitRequest->visit_request_id
            );

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System cancelled assigned visit for {$visitRequest->visitor->full_name} → {$visitRequest->pdl->full_name} ({$scheduleLabel}): confirmation deadline passed",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    /**
     * IDs of confirmed visits whose schedule date is before today and that
     * were never checked in for any session. A visit that was checked in but
     * not checked out was attended, so it is left for the front desk to close.
     */
    public function missedConfirmedVisitIds(): Collection
    {
        return VisitRequest::where('status', 'confirmed')
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '<', today()->toDateString()))
            ->whereDoesntHave('checkins', fn ($q) => $q->whereNotNull('check_in_time'))
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * confirmed -> no_show once the visit date has passed without a check-in.
     * The seats stay counted (no_show is a capacity status). Returns false
     * (no change) when the visit is no longer confirmed, is today or later,
     * or was checked in for any session.
     */
    public function markNoShow(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (! $visitRequest || $visitRequest->status !== 'confirmed') {
                return false;
            }

            $visitRequest->load(['schedule', 'checkins', 'visitor', 'pdl']);

            if (
                ! $visitRequest->schedule?->schedule_date?->lt(today())
                || $visitRequest->checkins->contains(fn ($c) => $c->check_in_time !== null)
            ) {
                return false;
            }

            $visitRequest->update(['status' => 'no_show']);

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System marked visit as no-show for {$visitRequest->visitor->full_name} → {$visitRequest->pdl->full_name} ({$this->visitLabel($visitRequest)}): not checked in on the visit date",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    /**
     * IDs of confirmed visits dated before today that were entered and then
     * left for good: at least one check-in, nobody still inside. This is a
     * whole-day visitor who exited at the midday break and never came back
     * for the afternoon session (the final check-out completes it otherwise).
     */
    public function attendedUnclosedVisitIds(): Collection
    {
        return VisitRequest::where('status', 'confirmed')
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '<', today()->toDateString()))
            ->whereHas('checkins', fn ($q) => $q->whereNotNull('check_in_time'))
            ->whereDoesntHave('checkins', fn ($q) => $q->where('status', 'checked_in'))
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * confirmed -> completed for a past visit that was attended and exited
     * but never reached its final check-out (see attendedUnclosedVisitIds).
     * The unused session's seat stays counted, like a no-show. The gate QR is
     * retired. Returns false (no change) when the visit no longer qualifies.
     */
    public function completeAttendedVisit(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (! $visitRequest || $visitRequest->status !== 'confirmed') {
                return false;
            }

            $visitRequest->load(['schedule', 'checkins', 'qrCode', 'visitor', 'pdl']);

            if (
                ! $visitRequest->schedule?->schedule_date?->lt(today())
                || ! $visitRequest->checkins->contains(fn ($c) => $c->check_in_time !== null)
                || $visitRequest->checkins->contains(fn ($c) => $c->status === 'checked_in')
            ) {
                return false;
            }

            $visitRequest->update(['status' => 'completed']);
            if ($visitRequest->qrCode && $visitRequest->qrCode->status === 'active') {
                $visitRequest->qrCode->update(['status' => 'used']);
            }

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System completed visit for {$visitRequest->visitor->full_name} → {$visitRequest->pdl->full_name} ({$this->visitLabel($visitRequest)}): visitor left and did not return for a later session",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    /**
     * Cancels the PDL's confirmed and pending-confirmation visits dated today
     * or later that the PDL can no longer receive (left custody, or a
     * restriction covers the visit date), releasing their seats and
     * notifying the visitor with a generic message. $staffDetail (e.g.
     * "quarantine restriction from …") goes only to the audit log.
     *
     * Visits already entered at the gate are left alone: a visitor inside can
     * still check out, and the gate refuses any further entry. `assigned`
     * requests are left to the review process. Returns how many changed.
     */
    public function cancelVisitsForUnavailablePdl(Pdl $pdl, string $staffDetail): int
    {
        $ids = VisitRequest::where('pdl_id', $pdl->pdl_id)
            ->whereIn('status', self::CANCELLABLE_WHEN_PDL_UNAVAILABLE)
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '>=', today()->toDateString()))
            ->whereDoesntHave('checkins')
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');

        $cancelled = 0;
        foreach ($ids as $id) {
            if ($this->cancelForUnavailablePdl((int) $id, $staffDetail)) {
                $cancelled++;
            }
        }

        return $cancelled;
    }

    private function cancelForUnavailablePdl(int $visitRequestId, string $staffDetail): bool
    {
        return DB::transaction(function () use ($visitRequestId, $staffDetail) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (! $visitRequest || ! in_array($visitRequest->status, self::CANCELLABLE_WHEN_PDL_UNAVAILABLE, true)) {
                return false;
            }

            $visitRequest->load(['schedule', 'visitor', 'pdl']);
            $date = $visitRequest->schedule?->schedule_date;

            if (
                ! $date || $date->lt(today())
                || $visitRequest->checkins()->exists()
                || ($visitRequest->pdl && $visitRequest->pdl->isVisitableOn($date))
            ) {
                return false;
            }

            // Left custody: say so (released / transferred / deceased).
            // A restriction keeps the general wording.
            $custodyMessage = $visitRequest->pdl?->custodyMessage();

            $visitRequest->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $custodyMessage ?? self::PDL_UNAVAILABLE_REASON,
            ]);

            $this->releaseSessionSlots($visitRequest);

            $scheduleLabel = $this->visitLabel($visitRequest);

            if ($visitRequest->visitor?->account_id) {
                Notification::notify(
                    $visitRequest->visitor->account_id,
                    'visits',
                    'Visit Cancelled',
                    $custodyMessage !== null
                        ? "Your visit with {$visitRequest->pdl->full_name} on {$scheduleLabel} was cancelled. {$custodyMessage}"
                        : "Your visit on {$scheduleLabel} was cancelled because the PDL is not available for visitation on that date. Please contact the facility.",
                    'visit_requests',
                    $visitRequest->visit_request_id
                );
            }

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System cancelled visit for {$visitRequest->visitor?->full_name} → {$visitRequest->pdl?->full_name} ({$scheduleLabel}): PDL unavailable — {$staffDetail}",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    /**
     * IDs of requests still `assigned` (booked before the review step was
     * removed) whose visit date is today or later.
     */
    public function upcomingAssignedRequestIds(): Collection
    {
        return VisitRequest::where('status', 'assigned')
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '>=', today()->toDateString()))
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * Settles a request booked before the review step was removed: confirmed
     * when it meets today's booking rules, otherwise cancelled with the
     * reason and its seats released. Returns false (no change) when it is no
     * longer `assigned` or its date has passed (expirePastDueAssignedRequest).
     */
    public function settleAssignedRequest(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();
            if (! $visitRequest || $visitRequest->status !== 'assigned') {
                return false;
            }

            $visitRequest->load(['visitor.account', 'pdl.activeRestrictions', 'relationship', 'schedule']);
            $date = $visitRequest->schedule?->schedule_date;
            if (! $date || $date->lt(today())) {
                return false;
            }

            $reason = null;
            try {
                $this->assertVisitorAssignable($visitRequest->visitor);
                $this->assertPdlAssignable($visitRequest->pdl, $date);
                $this->assertRelationshipAssignable($visitRequest->relationship, $visitRequest->visitor, $visitRequest->pdl);
                if (! $visitRequest->relationship->isVerified()) {
                    throw ValidationException::withMessages(['relationship_id' => 'Your relationship to this PDL is not verified.']);
                }
                $this->assertClearedToBook($visitRequest->visitor, $visitRequest->relationship, $date);
            } catch (ValidationException $e) {
                $reason = collect($e->errors())->flatten()->first();
            }

            $scheduleLabel = $this->visitLabel($visitRequest);
            $pdlName = $visitRequest->pdl?->full_name;

            if ($reason === null) {
                $visitRequest->update(['status' => 'confirmed', 'confirmed_at' => now()]);
                $title = 'Visit Confirmed';
                $message = "Your visit with {$pdlName} on {$scheduleLabel} is confirmed. Arrive 15 minutes early with valid ID.";
                $audit = 'confirmed (visit requests no longer need approval)';
            } else {
                $visitRequest->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancellation_reason' => $reason,
                ]);
                $this->releaseSessionSlots($visitRequest);
                $title = 'Visit Request Cancelled';
                $message = "Your request to visit {$pdlName} on {$scheduleLabel} was cancelled: {$reason}";
                $audit = "cancelled: {$reason}";
            }

            if ($visitRequest->visitor?->account_id) {
                Notification::notify(
                    $visitRequest->visitor->account_id,
                    $reason === null ? 'visit_confirmed' : 'visits',
                    $title,
                    $message,
                    'visit_requests',
                    $visitRequest->visit_request_id
                );
            }

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System settled visit request for {$visitRequest->visitor?->full_name} → {$pdlName} ({$scheduleLabel}): {$audit}",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    /** IDs of visitor requests still awaiting review whose visit date is before today. */
    public function pastDueAssignedRequestIds(): Collection
    {
        return VisitRequest::where('status', 'assigned')
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '<', today()->toDateString()))
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * assigned -> cancelled once the visit date has passed without a staff
     * decision, releasing the seat of every session. Only requests booked
     * before the review step was removed can still be `assigned`. Returns false (no change) when the request was already
     * reviewed, expired by another run, or its date is today or later.
     */
    public function expirePastDueAssignedRequest(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (! $visitRequest || $visitRequest->status !== 'assigned') {
                return false;
            }

            $visitRequest->load(['schedule', 'visitor', 'pdl']);

            if (! $visitRequest->schedule?->schedule_date?->lt(today())) {
                return false;
            }

            $visitRequest->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => self::REVIEW_EXPIRED_REASON,
            ]);

            $this->releaseSessionSlots($visitRequest);

            $scheduleLabel = $this->visitLabel($visitRequest);
            Notification::notify(
                $visitRequest->visitor->account_id,
                'visits',
                'Visit Request Expired',
                "Your request to visit {$visitRequest->pdl->full_name} on {$scheduleLabel} expired because the visit date passed before the facility reviewed it. Please submit a new request for an upcoming date.",
                'visit_requests',
                $visitRequest->visit_request_id
            );

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System cancelled visit request for {$visitRequest->visitor->full_name} → {$visitRequest->pdl->full_name} ({$scheduleLabel}): visit date passed before review",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    // ------------------------------------------------------------------
    // Reminders (`php artisan visits:remind`). Same pattern as visits:expire:
    // a query for candidate ids, then one locked transaction per visit that
    // re-checks everything. A reminder is sent at most once per visit: the
    // notifications table already holds it (type + related visit), so no
    // extra column is needed. Reminders change no visit state.
    // ------------------------------------------------------------------

    public const REMINDER_CONFIRM_TYPE = 'visit_reminder_confirm';

    public const REMINDER_TODAY_TYPE = 'visit_reminder_today';

    /** The confirmation reminder goes out this many hours before the deadline. */
    public const CONFIRM_REMINDER_HOURS = 24;

    /**
     * Staff-assigned visits still waiting for the visitor's answer whose
     * deadline is in the next 24 hours and that were not reminded yet.
     */
    public function confirmationReminderDueIds(): Collection
    {
        return VisitRequest::where('status', 'pending_confirmation')
            ->whereNotNull('confirmation_deadline')
            ->where('confirmation_deadline', '>', now())
            ->where('confirmation_deadline', '<=', now()->addHours(self::CONFIRM_REMINDER_HOURS))
            ->whereNotExists(fn ($q) => $this->reminderSentQuery($q, self::REMINDER_CONFIRM_TYPE))
            ->orderBy('visit_request_id')
            ->get(['visit_request_id', 'status', 'confirmation_deadline', 'created_at'])
            ->filter(fn (VisitRequest $visit) => $this->confirmationReminderDue($visit))
            ->pluck('visit_request_id')
            ->values();
    }

    /**
     * "Please confirm" reminder, once, 24 hours before the deadline. Returns
     * false (nothing sent) when the visit was answered, cancelled or expired
     * meanwhile, was already reminded, or belongs to a walk-in without the app.
     */
    public function sendConfirmationReminder(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (
                ! $visitRequest
                || ! $this->confirmationReminderDue($visitRequest)
                || $this->reminderAlreadySent($visitRequest, self::REMINDER_CONFIRM_TYPE)
            ) {
                return false;
            }

            $visitRequest->load(['visitor.account', 'pdl']);
            if (! $this->remindable($visitRequest)) {
                return false;
            }

            $deadline = $visitRequest->confirmation_deadline->copy()
                ->timezone(config('app.timezone'))->format('M j, Y g:i A');
            Notification::notify(
                $visitRequest->visitor->account_id,
                self::REMINDER_CONFIRM_TYPE,
                'Reminder: Confirm Your Visit',
                "Please confirm or decline your visit with {$visitRequest->pdl->full_name} on {$this->visitLabel($visitRequest)} in the CustodiCore app before {$deadline}. If you do not answer by then, the visit will be cancelled.",
                'visit_requests',
                $visitRequest->visit_request_id
            );

            return true;
        });
    }

    /** Confirmed visits taking place today that were not reminded yet. */
    public function visitDayReminderIds(): Collection
    {
        return VisitRequest::where('status', 'confirmed')
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', today()->toDateString()))
            ->whereNotExists(fn ($q) => $this->reminderSentQuery($q, self::REMINDER_TODAY_TYPE))
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');
    }

    /**
     * Visit-day reminder (7:00 AM), once, for a visit still confirmed for
     * today. Returns false when the visit is no longer confirmed or not today,
     * the visitor already checked in, it was already sent, or the visitor is
     * a walk-in without the app.
     */
    public function sendVisitDayReminder(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (
                ! $visitRequest
                || $visitRequest->status !== 'confirmed'
                || $this->reminderAlreadySent($visitRequest, self::REMINDER_TODAY_TYPE)
            ) {
                return false;
            }

            $visitRequest->load(['visitor.account', 'pdl', 'schedule']);
            if (
                ! $visitRequest->schedule?->schedule_date?->isSameDay(today())
                || $visitRequest->checkins()->whereNotNull('check_in_time')->exists()
                || ! $this->remindable($visitRequest)
            ) {
                return false;
            }

            Notification::notify(
                $visitRequest->visitor->account_id,
                self::REMINDER_TODAY_TYPE,
                'Visit Today',
                "Your visit with {$visitRequest->pdl->full_name} is today, {$this->visitLabel($visitRequest)}. Please arrive 15 minutes early with a valid ID and your QR pass from the CustodiCore app.",
                'visit_requests',
                $visitRequest->visit_request_id
            );

            return true;
        });
    }

    public const LATE_ENTRY_TYPE = 'visit_late_entry';

    /**
     * Tells the visitor they were refused at the gate for being more than
     * VisitGateService::LATE_ENTRY_MINUTES late. Once per missed session, so
     * scanning the QR again does not repeat it. Walk-ins without the app get
     * nothing. Returns whether it was sent.
     */
    public function sendLateEntryNotice(VisitRequest $visitRequest, VisitSchedule $missed, string $message): bool
    {
        $visitRequest->loadMissing(['visitor', 'pdl']);
        if (! $this->remindable($visitRequest)) {
            return false;
        }

        $alreadySent = Notification::where('notification_type', self::LATE_ENTRY_TYPE)
            ->where('account_id', $visitRequest->visitor->account_id)
            ->where('related_record_type', 'visit_schedules')
            ->where('related_record_id', $missed->schedule_id)
            ->exists();
        if ($alreadySent) {
            return false;
        }

        Notification::notify(
            $visitRequest->visitor->account_id,
            self::LATE_ENTRY_TYPE,
            'Late for Your Visit',
            $message,
            'visit_schedules',
            $missed->schedule_id
        );

        return true;
    }

    public const REMINDER_CHECKOUT_TYPE = 'visit_reminder_checkout';

    /**
     * Gate records still marked inside after their session ended today and
     * not reminded yet. Keyed by checkin, not visit: a whole-day visitor can
     * overstay the morning and the afternoon session, one reminder each.
     * Earlier days are left out: those records are closed by Front Desk
     * ("exit not recorded"), and a late "please check out" would be wrong.
     */
    public function overdueCheckoutIds(): Collection
    {
        return VisitCheckin::query()
            ->join('visit_schedules', 'visit_schedules.schedule_id', '=', 'visit_checkins.schedule_id')
            ->where('visit_checkins.status', 'checked_in')
            ->whereNotNull('visit_checkins.check_in_time')
            ->whereDate('visit_schedules.schedule_date', today()->toDateString())
            ->where('visit_schedules.time_slot_end', '<=', now()->format('H:i:s'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('notifications')
                ->where('notifications.notification_type', self::REMINDER_CHECKOUT_TYPE)
                ->where('notifications.related_record_type', 'visit_checkins')
                ->whereColumn('notifications.related_record_id', 'visit_checkins.checkin_id'))
            ->orderBy('visit_checkins.checkin_id')
            ->pluck('visit_checkins.checkin_id');
    }

    /**
     * "Please check out" reminder, once per gate record, sent when the
     * visitor is still inside after the session's end time. Returns false
     * when the visitor checked out meanwhile, the session has not ended or is
     * not today, it was already sent, or the visitor is a walk-in without the app.
     */
    public function sendCheckoutReminder(int $checkinId): bool
    {
        return DB::transaction(function () use ($checkinId) {
            $checkin = VisitCheckin::whereKey($checkinId)->lockForUpdate()->first();

            if (! $checkin || ! $checkin->isCheckedIn() || $checkin->check_in_time === null) {
                return false;
            }

            $alreadySent = Notification::where('notification_type', self::REMINDER_CHECKOUT_TYPE)
                ->where('related_record_type', 'visit_checkins')
                ->where('related_record_id', $checkin->checkin_id)
                ->exists();
            if ($alreadySent) {
                return false;
            }

            $checkin->load(['schedule', 'visitRequest.visitor.account', 'visitRequest.pdl']);
            $session = $checkin->schedule;
            $visitRequest = $checkin->visitRequest;
            if (! $session?->schedule_date?->isSameDay(today()) || ! $visitRequest || ! $this->remindable($visitRequest)) {
                return false;
            }

            $endsAt = Carbon::parse($session->schedule_date->toDateString().' '.$session->time_slot_end);
            if ($endsAt->isFuture()) {
                return false;
            }

            Notification::notify(
                $visitRequest->visitor->account_id,
                self::REMINDER_CHECKOUT_TYPE,
                'Please Check Out',
                "Your visiting session with {$visitRequest->pdl->full_name} ended at {$endsAt->format('g:i A')}. Please proceed to the Front Desk to check out and collect your ID.",
                'visit_checkins',
                $checkin->checkin_id
            );

            return true;
        });
    }

    /**
     * Still waiting for an answer, deadline in the next 24 hours, and the
     * original window was longer than 24 hours (a short custom deadline would
     * otherwise be "reminded" right after the assignment notice).
     *
     * Uses created_at (set by the app's clock), not assigned_at, which only
     * gets the database's CURRENT_TIMESTAMP default and may be in another
     * time zone than the deadline.
     */
    private function confirmationReminderDue(VisitRequest $visitRequest): bool
    {
        $deadline = $visitRequest->confirmation_deadline;

        return $visitRequest->status === 'pending_confirmation'
            && $deadline !== null
            && $deadline->isFuture()
            && $deadline->lte(now()->addHours(self::CONFIRM_REMINDER_HOURS))
            && $visitRequest->created_at !== null
            && $visitRequest->created_at->lt($deadline->copy()->subHours(self::CONFIRM_REMINDER_HOURS));
    }

    /** A visitor with an app account; walk-ins who never signed in to the app are skipped. */
    private function remindable(VisitRequest $visitRequest): bool
    {
        return $visitRequest->visitor?->account_id !== null
            && $visitRequest->pdl !== null
            && ! $visitRequest->visitor->usesNoApp();
    }

    private function reminderAlreadySent(VisitRequest $visitRequest, string $type): bool
    {
        return Notification::where('notification_type', $type)
            ->where('related_record_type', 'visit_requests')
            ->where('related_record_id', $visitRequest->visit_request_id)
            ->exists();
    }

    private function reminderSentQuery($query, string $type): void
    {
        $query->select(DB::raw(1))
            ->from('notifications')
            ->where('notifications.notification_type', $type)
            ->where('notifications.related_record_type', 'visit_requests')
            ->whereColumn('notifications.related_record_id', 'visit_requests.visit_request_id');
    }

    /** Visit sessions on this schedule whose visit still holds a seat. */
    public function occupiedSlots(VisitSchedule $schedule): int
    {
        return VisitSession::query()
            ->join('visit_requests', 'visit_requests.visit_request_id', '=', 'visit_sessions.visit_request_id')
            ->where('visit_sessions.schedule_id', $schedule->schedule_id)
            ->whereIn('visit_requests.status', self::CAPACITY_STATUSES)
            ->count();
    }

    /** Frees the seat of every session of a visit that no longer holds one. */
    private function releaseSessionSlots(VisitRequest $visitRequest): void
    {
        VisitSchedule::whereIn('schedule_id', $visitRequest->sessions()->pluck('schedule_id'))
            ->orderBy('time_slot_start')
            ->lockForUpdate()
            ->get()
            ->each->releaseSlot();
    }

    /**
     * New bookings only (visitor requests, staff assignments, walk-in
     * bookings): an approved visitor stays approved while staff wait for a
     * replacement they asked for, but no new visit is booked until it is
     * sent and accepted (VisitorProfile::bookingBlockers). Approving or
     * confirming a visit already booked is not affected.
     */
    private function assertNoReplacementPending(VisitorProfile $visitor): void
    {
        $blockers = $visitor->bookingBlockers();
        if ($blockers !== []) {
            throw ValidationException::withMessages([
                'visitor_id' => 'New visits cannot be booked until these are replaced and accepted by facility staff: ' . implode(', ', $blockers) . '.',
            ]);
        }
    }

    private function assertVisitorAssignable(?VisitorProfile $visitor): void
    {
        if (! $visitor) {
            throw ValidationException::withMessages(['visitor_id' => 'Visitor not found.']);
        }

        $account = $visitor->account;
        if (! $account || $account->status !== 'active') {
            throw ValidationException::withMessages([
                'visitor_id' => 'This visitor account is not active and cannot be assigned a visit.',
            ]);
        }

        if ($visitor->verification_status === 'rejected') {
            throw ValidationException::withMessages([
                'visitor_id' => 'This visitor was rejected and cannot be assigned a visit.',
            ]);
        }

        // Staff-side twin of EnsureVisitorApproved: assign/approve go
        // through here, not through the visitor API middleware.
        if ($visitor->verification_status !== 'verified') {
            throw ValidationException::withMessages([
                'visitor_id' => 'This visitor\'s account has not been approved yet and cannot be assigned a visit.',
            ]);
        }
    }

    /** $date: the visit date the PDL's restrictions are checked against (default today). */
    private function assertPdlAssignable(?Pdl $pdl, \DateTimeInterface|string|null $date = null): void
    {
        if (! $pdl) {
            throw ValidationException::withMessages(['pdl_id' => 'PDL not found.']);
        }

        if ($pdl->custodyMessage() !== null) {
            throw ValidationException::withMessages(['pdl_id' => $pdl->custodyMessage()]);
        }

        if ($pdl->restrictionsOn($date ?? today())->exists()) {
            throw ValidationException::withMessages([
                'pdl_id' => 'This PDL has an active restriction and is not eligible for visitation.',
            ]);
        }
    }

    private function assertRelationshipAssignable(
        ?VisitorPdlRelationship $relationship,
        VisitorProfile $visitor,
        Pdl $pdl
    ): void {
        if (! $relationship) {
            throw ValidationException::withMessages(['relationship_id' => 'Relationship not found.']);
        }

        if (
            (int) $relationship->visitor_id !== (int) $visitor->visitor_id
            || (int) $relationship->pdl_id !== (int) $pdl->pdl_id
        ) {
            throw ValidationException::withMessages([
                'relationship_id' => 'The selected relationship does not belong to this visitor and PDL.',
            ]);
        }

        if ($relationship->verification_status === 'rejected') {
            throw ValidationException::withMessages([
                'relationship_id' => 'This relationship was rejected and cannot be used for a visit assignment.',
            ]);
        }

        // Existing relationship policy lives in priority_tier / relationship_type
        // enums on visitor_pdl_relationships — do not invent a parallel policy.
        if (! in_array($relationship->priority_tier, ['high_priority', 'requires_verification'], true)) {
            throw ValidationException::withMessages([
                'relationship_id' => 'This relationship is not allowed under the facility relationship policy.',
            ]);
        }
    }

    /**
     * The rules a visit needs on top of the account, relationship and PDL
     * checks, so that every booking is confirmed (or sent to the visitor to
     * confirm) without a review step: the relationship's requirements
     * checklist is complete (valid ID, or a minor's birth certificate, and
     * the documents of the relationship type), no visitor flag covers the
     * visit date, and the visitor's ID has not expired by the visit date.
     * A flag "until resolved" covers every date until it is resolved; a flag
     * with a time limit only the dates before it ends.
     */
    private function assertClearedToBook(
        VisitorProfile $visitor,
        VisitorPdlRelationship $relationship,
        \DateTimeInterface|string $date
    ): void {
        if ($visitor->isBarredFromVisitation()) {
            throw ValidationException::withMessages([
                'visitor_id' => self::BARRED_VISITOR_MESSAGE,
            ]);
        }
        if (self::flagCovers($visitor, $date)) {
            throw ValidationException::withMessages([
                'visitor_id' => self::FLAGGED_VISITOR_MESSAGE,
            ]);
        }
        // An officer held the account while a report is reviewed: no new booking
        // (VisitorProfile::hasReviewHold) until released or reviewed. New bookings only:
        // visits already booked are not cancelled by a hold.
        if ($visitor->hasReviewHold()) {
            throw ValidationException::withMessages([
                'visitor_id' => self::HOLD_VISITOR_MESSAGE,
            ]);
        }

        // The ID must still be valid on the visit day (expiry recorded by
        // the Record Officer; an ID without a recorded expiry is not blocked).
        $id = $visitor->currentGovernmentId();
        if ($id && $id->expiryState($date) === 'expired') {
            throw ValidationException::withMessages([
                'id' => "Your {$id->typeLabel()} expired on {$id->expiry_date->format('M j, Y')}. Upload a new ID before booking.",
            ]);
        }

        $requirements = RelationshipRequirements::for($relationship);
        if (! RelationshipRequirements::allMet($requirements)) {
            throw ValidationException::withMessages([
                'requirements' => 'Visits can be booked once the requirements for this PDL are complete. Still waiting on: '
                    .implode(', ', RelationshipRequirements::unmetLabels($requirements)).'.',
            ]);
        }
    }

    /**
     * Whether one of the visitor's active flags covers $date. A visitor who
     * reached the violation limit is covered on every date.
     */
    public static function flagCovers(VisitorProfile $visitor, \DateTimeInterface|string $date): bool
    {
        if ($visitor->isBarredFromVisitation()) {
            return true;
        }

        $day = Carbon::parse($date)->startOfDay();

        return $visitor->activeFlags()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $day))
            ->exists();
    }

    /**
     * Cancels the visitor's upcoming visits on dates an active flag covers
     * (confirmed, or waiting for the visitor to confirm), releasing their
     * seats, after a flag was added. Visits already entered at the gate are
     * left alone. Resolving the flag does not bring them back. Returns how
     * many changed.
     */
    /**
     * The Front Desk denied entry for this visit at the gate. Inside the
     * caller's transaction, with the visit row already locked:
     *  - no check-in yet: the visit is cancelled (DENIED_AT_GATE_REASON),
     *    its seats are released and the visitor is notified — so it is never
     *    counted as a no-show;
     *  - already entered a session (a whole-day visitor refused at the
     *    afternoon re-entry): the visit keeps its gate history and is left as
     *    it is.
     * Either way the visit's QR is voided. Returns whether it was cancelled.
     */
    public function denyAtGate(VisitRequest $visitRequest): bool
    {
        $visitRequest->qrCode()->whereIn('status', ['active', 'used'])->update(['status' => 'void']);

        if ($visitRequest->status !== 'confirmed' || $visitRequest->checkins()->exists()) {
            return false;
        }

        $visitRequest->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => self::DENIED_AT_GATE_REASON,
        ]);
        $this->releaseSessionSlots($visitRequest);

        $visitRequest->loadMissing(['visitor', 'pdl']);
        $scheduleLabel = $this->visitLabel($visitRequest);
        if ($visitRequest->visitor?->account_id) {
            Notification::notify(
                $visitRequest->visitor->account_id,
                'visits',
                'Visit Cancelled',
                "Your visit with {$visitRequest->pdl?->full_name} on {$scheduleLabel} was cancelled because entry was denied at the gate. Please contact the facility.",
                'visit_requests',
                $visitRequest->visit_request_id
            );
        }
        AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
            "Front Desk denied entry: visit for {$visitRequest->visitor?->full_name} → {$visitRequest->pdl?->full_name} ({$scheduleLabel}) cancelled",
            Module::CODE_CHECKIN_CHECKOUT);

        return true;
    }

    public function cancelVisitsForFlaggedVisitor(VisitorProfile $visitor): int
    {
        $ids = VisitRequest::where('visitor_id', $visitor->visitor_id)
            ->whereIn('status', self::CANCELLABLE_WHEN_PDL_UNAVAILABLE)
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', '>=', today()->toDateString()))
            ->whereDoesntHave('checkins')
            ->orderBy('visit_request_id')
            ->pluck('visit_request_id');

        $cancelled = 0;
        foreach ($ids as $id) {
            if ($this->cancelForFlaggedVisitor((int) $id)) {
                $cancelled++;
            }
        }

        return $cancelled;
    }

    private function cancelForFlaggedVisitor(int $visitRequestId): bool
    {
        return DB::transaction(function () use ($visitRequestId) {
            $visitRequest = VisitRequest::whereKey($visitRequestId)->lockForUpdate()->first();

            if (! $visitRequest || ! in_array($visitRequest->status, self::CANCELLABLE_WHEN_PDL_UNAVAILABLE, true)) {
                return false;
            }

            $visitRequest->load(['schedule', 'visitor', 'pdl']);
            $date = $visitRequest->schedule?->schedule_date;

            if (
                ! $date || $date->lt(today())
                || $visitRequest->checkins()->exists()
                || ! $visitRequest->visitor
                || ! self::flagCovers($visitRequest->visitor, $date)
            ) {
                return false;
            }

            $visitRequest->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => self::FLAGGED_VISITOR_MESSAGE,
            ]);

            $this->releaseSessionSlots($visitRequest);

            $scheduleLabel = $this->visitLabel($visitRequest);

            if ($visitRequest->visitor->account_id) {
                Notification::notify(
                    $visitRequest->visitor->account_id,
                    'visits',
                    'Visit Cancelled',
                    "Your visit with {$visitRequest->pdl?->full_name} on {$scheduleLabel} was cancelled because your account has an active flag. Please contact the facility.",
                    'visit_requests',
                    $visitRequest->visit_request_id
                );
            }

            AuditLog::record('update', 'visit_requests', $visitRequest->visit_request_id,
                "System cancelled visit for {$visitRequest->visitor->full_name} → {$visitRequest->pdl?->full_name} ({$scheduleLabel}): visitor flagged",
                Module::CODE_VISIT_SCHEDULING);

            return true;
        });
    }

    private function assertScheduleAssignable(?VisitSchedule $schedule, Pdl $pdl): void
    {
        if (! $schedule) {
            throw ValidationException::withMessages(['schedule_id' => 'Schedule not found.']);
        }

        if ($schedule->status !== 'open') {
            throw ValidationException::withMessages([
                'schedule_id' => 'This schedule is not open for new assignments.',
            ]);
        }

        if (! $schedule->hasOpenSlots()) {
            throw ValidationException::withMessages([
                'schedule_id' => 'This schedule has no remaining capacity.',
            ]);
        }

        $rule = $schedule->rule;
        if (! $rule) {
            throw ValidationException::withMessages([
                'schedule_id' => 'This schedule has no visitation rule attached.',
            ]);
        }

        // Must be one of the PDL's own visiting windows: their dorm's schedule,
        // or their classification's days when the dorm has no schedule.
        if (! $rule->appliesTo($pdl)) {
            throw ValidationException::withMessages([
                'schedule_id' => $rule->cell_block_id || FacilityVisitationRule::groupKeyForPdl($pdl) !== $pdl->classification
                    ? "This schedule is not part of the PDL's dorm visiting schedule."
                    : 'This schedule does not match the PDL classification visitation policy.',
            ]);
        }

        $date = $schedule->schedule_date;
        if ($rule->effective_from && $date->lt($rule->effective_from)) {
            throw ValidationException::withMessages([
                'schedule_id' => 'This schedule is outside the allowed visitation period.',
            ]);
        }

        if ($rule->effective_to && $date->gt($rule->effective_to)) {
            throw ValidationException::withMessages([
                'schedule_id' => 'This schedule is outside the allowed visitation period.',
            ]);
        }

        if ($date->lt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'schedule_id' => 'Cannot assign a visit to a past schedule date.',
            ]);
        }
    }

    /**
     * A staff assignment needs a session that has not ended yet, including
     * later the same day (assertScheduleAssignable only refuses earlier
     * dates). Same rule as the visitor calendar's `ended` and Manage Visitor
     * Slots: ScheduleAvailabilityService::sessionHasEnded.
     */
    private function assertSessionNotEnded(VisitSchedule $schedule): void
    {
        if ($this->availability->sessionHasEnded($schedule->schedule_date->toDateString(), $schedule->time_slot_end)) {
            throw ValidationException::withMessages([
                'schedule_id' => 'This session has already ended. Choose a later session.',
            ]);
        }
    }

    /**
     * The per-visitor booking rules every visit-creating path must pass:
     * one PDL per visitor per day, and visit.max_per_week. Must run inside
     * the creating transaction, after lockVisitor() (see there).
     */
    public function assertVisitorMayBook(
        VisitorProfile $visitor,
        Pdl $pdl,
        VisitSchedule $schedule,
        string $samePdlMessage = 'This visitor already has a visit with this PDL on the selected date.',
        string $otherPdlMessage = self::STAFF_ONE_PDL_PER_DAY_MESSAGE
    ): void {
        $this->assertOneVisitPerDay($visitor, $pdl, $schedule, $samePdlMessage, $otherPdlMessage);
        $this->assertWeeklyVisitLimit($visitor, $schedule);
    }

    /**
     * One active visit per visitor per day, with ONE PDL, whatever other
     * verified relationships the visitor has. A second session that day with
     * the same PDL is part of the same visit, chosen when the visit is
     * requested, never a separate visit (which would count twice toward the
     * weekly limit). Called inside the creating transaction, after
     * lockVisitor().
     */
    private function assertOneVisitPerDay(
        VisitorProfile $visitor,
        Pdl $pdl,
        VisitSchedule $schedule,
        string $samePdlMessage,
        string $otherPdlMessage
    ): void {
        $sameDay = VisitRequest::where('visitor_id', $visitor->visitor_id)
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', $schedule->schedule_date->toDateString()))
            ->whereIn('status', self::CAPACITY_STATUSES);

        if (! (clone $sameDay)->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            'schedule_id' => $sameDay->where('pdl_id', $pdl->pdl_id)->exists() ? $samePdlMessage : $otherPdlMessage,
        ]);
    }

    /**
     * `visit.max_per_week`: a visitor may hold at most N capacity-status
     * visits (across all PDLs) in one Monday–Sunday week of schedule_date.
     * The counting rules live in ScheduleAvailabilityService, which also
     * reports `weekly_limit` slots; this is the authoritative re-check.
     *
     * Runs inside the creating transaction after lockVisitor(), so two
     * concurrent requests by the same visitor (even for different
     * schedules) are counted one after the other.
     */
    private function assertWeeklyVisitLimit(VisitorProfile $visitor, VisitSchedule $schedule): void
    {
        $day = CarbonImmutable::parse($schedule->schedule_date->toDateString());
        $count = $this->availability->weeklyVisitCounts($visitor, $day, $day)[$this->availability->weekStart($day)] ?? 0;

        if ($count >= $this->availability->maxVisitsPerWeek()) {
            $limit = $this->availability->maxVisitsPerWeek();
            throw ValidationException::withMessages([
                'schedule_id' => self::weeklyLimitMessage($limit),
            ]);
        }
    }

    /**
     * Serializes visit creation per visitor: the weekly limit and the
     * one-PDL-per-day rule span several schedule rows, so the
     * schedule locks alone cannot stop two requests by the same visitor for
     * different sessions from both passing those checks.
     *
     * Must be the FIRST statement of the creating transaction. Lock order
     * is visitor_profiles -> visit_schedules (releases lock visit_requests
     * -> visit_schedules, staff capacity changes lock visit_schedules only).
     * Front-desk check-in (QR and manual) also locks the visitor row, in the
     * order visit_requests -> visitor_profiles -> qr_codes, then reads
     * visit_checkins without locking and inserts the gate record. It never
     * locks visit_schedules, and no path that locks the visitor row first
     * goes on to lock an existing visit_requests row, so this closes no
     * cycle. Being
     * first also means that under InnoDB REPEATABLE READ the transaction's
     * read snapshot is taken after this lock is granted, so the duplicate
     * and weekly-limit counts see every visit committed by the request that
     * held the lock before. Public for the walk-in paths (WalkInService),
     * which open their own transaction and must take this lock first.
     */
    public function lockVisitor(VisitorProfile $visitor): void
    {
        VisitorProfile::whereKey($visitor->visitor_id)->lockForUpdate()->first();
    }

    /**
     * Locks a staff-assigned visit still awaiting the visitor's answer
     * (`pending_confirmation`). $action is 'confirm' or 'decline'.
     */
    private function lockPendingConfirmation(VisitRequest $visitRequest, string $action): VisitRequest
    {
        $locked = VisitRequest::whereKey($visitRequest->visit_request_id)->lockForUpdate()->first();

        if ($locked?->status === 'assigned' && $action === 'confirm') {
            throw ValidationException::withMessages([
                'status' => 'This visit request is awaiting review by the facility and cannot be confirmed yet.',
            ]);
        }

        if (! $locked || $locked->status !== 'pending_confirmation') {
            throw ValidationException::withMessages([
                'status' => $action === 'confirm'
                    ? 'This visit can no longer be confirmed.'
                    : 'This visit can no longer be declined.',
            ]);
        }

        return $locked;
    }

    /** @return array{0:string,1:string} field + visitor-facing message for an unavailable slot */
    private function unavailableSlotError(?string $reason): array
    {
        return match ($reason) {
            ScheduleAvailabilityService::REASON_PAST => ['date', 'This date has already passed. Choose an upcoming visiting day.'],
            ScheduleAvailabilityService::REASON_ENDED => ['startTime', 'This visiting slot has already ended today. Choose a later slot.'],
            ScheduleAvailabilityService::REASON_NOT_ELIGIBLE => ['date', 'Visits with this PDL are not held on the selected day.'],
            ScheduleAvailabilityService::REASON_NOT_IN_EFFECT => ['date', 'The selected date is outside the allowed visitation period.'],
            ScheduleAvailabilityService::REASON_NOT_PUBLISHED => ['startTime', 'This visiting session has not been opened by the facility. Choose an available date.'],
            ScheduleAvailabilityService::REASON_PDL_UNAVAILABLE => ['relationshipId', 'Visits with this PDL are not available at this time. Please contact the facility for details.'],
            ScheduleAvailabilityService::REASON_CLOSED => ['startTime', 'This visiting slot is closed. Choose another available slot.'],
            ScheduleAvailabilityService::REASON_ALREADY_SCHEDULED => ['startTime', 'You already have a visit with this PDL on this date.'],
            ScheduleAvailabilityService::REASON_DAILY_LIMIT => ['schedule_id', self::ONE_PDL_PER_DAY_MESSAGE],
            ScheduleAvailabilityService::REASON_FULL => ['startTime', 'This visiting slot is full. Choose another available slot.'],
            ScheduleAvailabilityService::REASON_WEEKLY_LIMIT => [
                'schedule_id',
                self::weeklyLimitMessage($this->availability->maxVisitsPerWeek()),
            ],
            default => ['startTime', 'This visiting slot is not available.'],
        };
    }

    private function resolveDeadline(mixed $raw): Carbon
    {
        if ($raw) {
            return Carbon::parse($raw);
        }

        $hours = (int) SystemSetting::value('visit.confirmation_window_hours', '48');

        return now()->addHours(max($hours, 1));
    }

    private function scheduleLabel(VisitSchedule $schedule): string
    {
        $date = $schedule->schedule_date?->format('M j, Y') ?? 'unknown date';
        $start = substr((string) $schedule->time_slot_start, 0, 5);
        $end = substr((string) $schedule->time_slot_end, 0, 5);

        return "{$date} {$start}–{$end}";
    }

    /** "Oct 9, 2026 09:00–11:30", or "Oct 9, 2026 09:00–11:30 and 13:00–16:30" for a whole-day visit. */
    private function visitLabel(VisitRequest $visitRequest): string
    {
        $schedules = $visitRequest->sessionSchedules()->get();
        if ($schedules->isEmpty()) {
            return $visitRequest->schedule ? $this->scheduleLabel($visitRequest->schedule) : 'the scheduled date';
        }

        $date = $schedules->first()->schedule_date?->format('M j, Y') ?? 'unknown date';
        $ranges = $schedules->map(fn (VisitSchedule $s) => substr((string) $s->time_slot_start, 0, 5).'–'.substr((string) $s->time_slot_end, 0, 5));

        return $date.' '.$ranges->implode(' and ');
    }
}
