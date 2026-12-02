<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Module;
use App\Models\Notification;
use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Models\VisitorProfile;
use App\Models\VisitorRestrictionAction as Action;
use App\Models\VisitRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Every change to a visitor flag or restriction, one place for its rules:
 *
 *  report()       Front Desk: an incident at the gate, `pending_review`,
 *                 linked to the visit and the reporting officer; optionally
 *                 denies entry for that visit. Never a suspension, never a
 *                 hold, never counts toward the bar.
 *  flag()         Records Officer: a flag added directly (confirmed at once).
 *  placeHold()    Records Officer or Warden, with a reason: a pending report
 *  releaseHold()  holds the account (no new booking, no gate entry) or stops
 *                 holding it. Booked visits and QR passes are never touched.
 *  confirm()      Records Officer or Warden: a pending report becomes a flag
 *                 in force; covered visits are cancelled; its hold ends.
 *  dismiss()      Records Officer or Warden: a pending report is set aside
 *                 (its hold ends). Only the Warden may dismiss a CONFIRMED
 *                 flag — a mistake: it leaves the visitor's history and the
 *                 count. Visits already cancelled are not restored.
 *  reinstate()    Warden: a confirmed flag dismissed by mistake comes back as
 *                 it was (same row, same incident date).
 *  resolve()      Records Officer, or Warden with a reason: a flag in force
 *                 ends early (still on record, still counts).
 *  revise()       Warden, with a reason: a flag in force gets a new end.
 *  liftBar()      Warden, with a reason: a barred visitor may visit again;
 *                 every violation stays in the history, only those reported
 *                 after the lift count toward a new bar.
 *
 * Each runs in a transaction, locks the visitor row then the flag row (the
 * same order everywhere), re-checks the state under the lock (so a second,
 * concurrent request is refused), refuses a caller without a staff profile
 * or with the wrong role and review of one's own report, and writes both a
 * restriction-history row (VisitorRestrictionAction, append-only) and an
 * audit entry. The Warden's routes also ask for the password again.
 */
class VisitorFlagService
{
    public const ROLE_FRONT_DESK = 'Front Desk Officer';

    public const ROLE_RECORDS_OFFICER = 'Record Officer';

    public const ROLE_WARDEN = 'System Administrator/Warden';

    public const REVIEWER_ROLES = [self::ROLE_RECORDS_OFFICER, self::ROLE_WARDEN];

    public const NO_STAFF_PROFILE = 'Your account has no staff profile, so this action cannot be recorded. Ask an administrator to complete your staff profile.';

    /** Visitor notices: generic on purpose (no category, details or reason). */
    public const HOLD_PLACED_NOTICE = 'Your account is on hold pending review by the facility. Your booked visits are kept, but you cannot enter the facility until the review is complete. Please contact the facility.';

    public const HOLD_RELEASED_NOTICE = 'Your account is no longer on hold. Your booked visits can go ahead.';

    public const BAR_LIFTED_NOTICE = 'Your visitation privileges have been restored by the facility. You may book visits again.';

    public function __construct(private VisitAssignmentService $assignments)
    {
    }

    // ------------------------------------------------------------ Report

    /**
     * A Front Desk report at the gate for a visit scheduled today.
     *
     * @param  array{flag_type: string, description: string, action_taken?: ?string}  $data
     * @return array{flag: VisitorFlag, cancelled: bool}
     *
     * @throws ValidationException
     */
    public function report(VisitRequest $visit, ?int $staffId, array $data, bool $denyEntry): array
    {
        $this->assertRole($staffId, [self::ROLE_FRONT_DESK], 'Only a Front Desk officer can report an incident at the gate.');

        if (! in_array($data['flag_type'] ?? null, VisitorFlag::REPORT_TYPES, true)) {
            throw ValidationException::withMessages(['flag_type' => 'Choose a violation category from the list.']);
        }

        return DB::transaction(function () use ($visit, $staffId, $data, $denyEntry) {
            // Lock order as at the gate: the visit, then its visitor.
            $locked = VisitRequest::whereKey($visit->visit_request_id)->lockForUpdate()->first();
            if (! $locked || ! $locked->visitor_id) {
                throw ValidationException::withMessages(['visit' => 'This visit no longer exists.']);
            }
            $this->assignments->lockVisitor(VisitorProfile::findOrFail($locked->visitor_id));
            $locked->load(['visitor', 'pdl', 'schedule']);

            if (! $locked->schedule?->schedule_date?->isToday()) {
                throw ValidationException::withMessages(['visit' => 'Incidents can only be reported for a visit scheduled today.']);
            }

            $open = VisitorFlag::where('related_visit_request_id', $locked->visit_request_id)
                ->whereIn('status', [VisitorFlag::STATUS_PENDING_REVIEW, VisitorFlag::STATUS_ACTIVE])
                ->exists();
            if ($open) {
                throw ValidationException::withMessages(['visit' => 'An open report already exists for this visit.']);
            }

            if ($denyEntry && $locked->checkins()->where('status', 'checked_in')->exists()) {
                throw ValidationException::withMessages(['visit' => 'This visitor is inside. Report the incident without denying entry, then check them out.']);
            }

            $flag = VisitorFlag::create([
                'visitor_id' => $locked->visitor_id,
                'flag_type' => $data['flag_type'],
                'description' => trim($data['description']),
                'action_taken' => $this->optional($data['action_taken'] ?? null, 255),
                'related_visit_request_id' => $locked->visit_request_id,
                'flagged_by' => $staffId,
                'status' => VisitorFlag::STATUS_PENDING_REVIEW,
            ]);

            $cancelled = $denyEntry && $this->assignments->denyAtGate($locked);

            AuditLog::record('create', 'visitor_flags', $flag->flag_id,
                "Front Desk reported {$locked->visitor->full_name}: {$flag->typeLabel()} at visit #{$locked->visit_request_id}"
                .($denyEntry ? '; entry denied' : '').' (pending review)',
                Module::CODE_CHECKIN_CHECKOUT);

            return ['flag' => $flag, 'cancelled' => $cancelled];
        });
    }

    // ------------------------------------------------------- Direct flag

    /**
     * A flag the Records Officer adds directly (as on the visitor page):
     * confirmed at once. One flag in force per type.
     *
     * @param  array{flag_type: string, description: string, duration?: ?string}  $data
     * @return array{flag: VisitorFlag, cancelled: int, duration: string}
     *
     * @throws ValidationException
     */
    public function flag(VisitorProfile $visitor, ?int $staffId, array $data): array
    {
        $this->assertRole($staffId, [self::ROLE_RECORDS_OFFICER], 'Only a Records Officer can flag a visitor directly.');

        $duration = $data['duration'] ?? 'until_resolved';
        $this->assertDuration($duration);

        $flag = DB::transaction(function () use ($visitor, $staffId, $data, $duration) {
            $this->lockVisitor($visitor->visitor_id);

            if ($visitor->flags()->where('flag_type', $data['flag_type'])->active()->exists()) {
                throw ValidationException::withMessages(['flag_type' => 'This visitor already has an active flag of this type.']);
            }

            $flag = VisitorFlag::create([
                'visitor_id' => $visitor->visitor_id,
                'flag_type' => $data['flag_type'],
                'description' => $data['description'],
                // What the visitor sees; the description stays internal.
                'visitor_summary' => $this->optional($data['visitor_summary'] ?? null, 500),
                'flagged_by' => $staffId,
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
                'status' => VisitorFlag::STATUS_ACTIVE,
                'expires_at' => $this->expiry($duration),
            ]);

            Action::record($visitor->visitor_id, $flag, Action::CONFIRMED, $staffId,
                'Flagged directly by the Records Officer (' . VisitorFlag::DURATIONS[$duration] . ').',
                ['expires_at' => $flag->expires_at?->toIso8601String()]);
            AuditLog::record('create', 'visitor_flags', $flag->flag_id,
                "Flagged {$visitor->full_name}: {$flag->typeLabel()} (" . VisitorFlag::DURATIONS[$duration] . ')',
                Module::CODE_VISITOR_MANAGEMENT);

            return $flag;
        });

        // After commit, as before: each covered visit is cancelled in its own transaction.
        $cancelled = $this->assignments->cancelVisitsForFlaggedVisitor($visitor);

        // The same "Violation Recorded" notice a confirmed report sends:
        // category, the visitor message and how long it applies — never the
        // internal description. Read fresh so the bar wording is current.
        $this->notifyConfirmed($flag, $visitor->fresh());

        return ['flag' => $flag, 'cancelled' => $cancelled, 'duration' => $duration];
    }

    // ------------------------------------------------------------- Holds

    /**
     * Hold the account while this pending report is reviewed: no new
     * booking and no gate entry. Booked visits and QR passes are kept.
     * The visitor is told (generic notice) when this is their first hold.
     *
     * @throws ValidationException
     */
    public function placeHold(VisitorFlag $flag, ?int $staffId, string $reason): VisitorFlag
    {
        $role = $this->assertRole($staffId, self::REVIEWER_ROLES, 'Only a Records Officer or the Warden can place a hold.');
        $reason = $this->requireReason($reason, 'placing the hold');

        return DB::transaction(function () use ($flag, $staffId, $reason, $role) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            if (! $locked->isPendingReview()) {
                throw ValidationException::withMessages(['flag' => 'Only a report still waiting for review can be put on hold.']);
            }
            if ($locked->on_hold) {
                throw ValidationException::withMessages(['flag' => 'This report is already holding the account.']);
            }
            $this->assertNotOwnReport($locked, $staffId);

            $wasHeld = $visitor->hasReviewHold();
            $locked->update(['on_hold' => true]);

            Action::record($visitor->visitor_id, $locked, Action::HOLD_PLACED, $staffId, $reason);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} placed a hold on {$visitor->full_name} pending review of the {$locked->typeLabel()} report. Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            if (! $wasHeld) {
                $this->notify($visitor, 'Account On Hold', self::HOLD_PLACED_NOTICE, $locked);
            }

            return $locked;
        });
    }

    /**
     * Stop this pending report holding the account. The visitor is told
     * when no other hold remains; their booked visits go ahead.
     *
     * @throws ValidationException
     */
    public function releaseHold(VisitorFlag $flag, ?int $staffId, string $reason): VisitorFlag
    {
        $role = $this->assertRole($staffId, self::REVIEWER_ROLES, 'Only a Records Officer or the Warden can release a hold.');
        $reason = $this->requireReason($reason, 'releasing the hold');

        return DB::transaction(function () use ($flag, $staffId, $reason, $role) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            if (! $locked->isHold()) {
                throw ValidationException::withMessages(['flag' => 'This report is not holding the account.']);
            }

            $this->endHold($visitor, $locked, $staffId, $reason, notify: true);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} released the hold on {$visitor->full_name} ({$locked->typeLabel()} report). Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });
    }

    // ----------------------------------------------------------- Confirm

    /**
     * A pending report becomes a flag in force: from now for $duration, with
     * the text the visitor will see. Its hold (if any) ends. Covered upcoming
     * visits are cancelled and the visitor is notified.
     *
     * @return array{flag: VisitorFlag, cancelled: int}
     *
     * @throws ValidationException
     */
    public function confirm(VisitorFlag $flag, ?int $staffId, string $duration, ?string $visitorSummary): array
    {
        $role = $this->assertRole($staffId, self::REVIEWER_ROLES, 'Only a Records Officer or the Warden can review a report.');
        $this->assertDuration($duration);

        $flag = DB::transaction(function () use ($flag, $staffId, $duration, $visitorSummary, $role) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            if (! $locked->isPendingReview()) {
                throw ValidationException::withMessages(['flag' => $this->alreadyReviewedMessage($locked)]);
            }
            $this->assertNotOwnReport($locked, $staffId);

            if ($locked->on_hold) {
                // The suspension takes over: no separate "hold released" notice.
                $this->endHold($visitor, $locked, $staffId, 'Report confirmed.', notify: false);
            }

            $locked->update([
                'status' => VisitorFlag::STATUS_ACTIVE,
                'expires_at' => $this->expiry($duration),
                'visitor_summary' => $this->optional($visitorSummary, 500),
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);

            Action::record($visitor->visitor_id, $locked, Action::CONFIRMED, $staffId,
                'Report confirmed (' . VisitorFlag::DURATIONS[$duration] . ').',
                ['expires_at' => $locked->expires_at?->toIso8601String()]);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} confirmed report on {$visitor->full_name}: {$locked->typeLabel()} ("
                .VisitorFlag::DURATIONS[$duration].')',
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });

        $visitor = $flag->visitor()->first();
        $cancelled = $visitor ? $this->assignments->cancelVisitsForFlaggedVisitor($visitor) : 0;
        $this->notifyConfirmed($flag, $visitor);

        return ['flag' => $flag->fresh(), 'cancelled' => $cancelled];
    }

    // ----------------------------------------------------------- Dismiss

    /**
     * Set a record aside, with an internal reason. A Records Officer or the
     * Warden may dismiss a pending report (its hold ends); only the Warden
     * may dismiss a confirmed flag (a mistake). Visits already cancelled
     * are not restored. The status before dismissal is kept in the history
     * so the Warden can reinstate a confirmed flag.
     *
     * @throws ValidationException
     */
    public function dismiss(VisitorFlag $flag, ?int $staffId, string $reason): VisitorFlag
    {
        $role = $this->assertRole($staffId, self::REVIEWER_ROLES, 'Only a Records Officer or the Warden can review a report.');

        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['review_note' => 'Give the reason for dismissing in at least 10 characters.']);
        }

        return DB::transaction(function () use ($flag, $staffId, $reason, $role) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);
            $previous = $locked->status;

            if ($locked->isDismissed()) {
                throw ValidationException::withMessages(['flag' => $this->alreadyReviewedMessage($locked)]);
            }
            if ($locked->isConfirmed() && $role !== self::ROLE_WARDEN) {
                throw ValidationException::withMessages(['flag' => 'Only the Warden can dismiss a confirmed flag.']);
            }
            $this->assertNotOwnReport($locked, $staffId);

            if ($locked->on_hold) {
                $this->endHold($visitor, $locked, $staffId, 'Report dismissed.', notify: true);
            }

            $locked->update([
                'status' => VisitorFlag::STATUS_DISMISSED,
                'review_note' => mb_substr($reason, 0, 500),
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);

            Action::record($visitor->visitor_id, $locked, Action::DISMISSED, $staffId, $reason,
                ['previous_status' => $previous]);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} dismissed "
                .($previous === VisitorFlag::STATUS_PENDING_REVIEW ? 'report' : "confirmed ({$previous}) flag")
                ." on {$visitor->full_name}: {$locked->typeLabel()}. Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });
    }

    // --------------------------------------------------------- Reinstate

    /**
     * Warden: a confirmed flag dismissed by mistake comes back exactly as it
     * was — the same row, status, end date and incident date (created_at),
     * so it counts toward the bar only if it was reported after the latest
     * lift. If it is in force, its covered visits are cancelled again.
     *
     * @return array{flag: VisitorFlag, cancelled: int}
     *
     * @throws ValidationException
     */
    public function reinstate(VisitorFlag $flag, ?int $staffId, string $reason): array
    {
        $this->assertRole($staffId, [self::ROLE_WARDEN], 'Only the Warden can reinstate a dismissed flag.');
        $reason = $this->requireReason($reason, 'reinstating');

        $flag = DB::transaction(function () use ($flag, $staffId, $reason) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            $restore = $locked->statusBeforeDismissal();
            if ($restore === null) {
                throw ValidationException::withMessages(['flag' => 'Only a confirmed flag that was dismissed can be reinstated.']);
            }

            $locked->update([
                'status' => $restore,
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);

            Action::record($visitor->visitor_id, $locked, Action::REINSTATED, $staffId, $reason,
                ['restored_status' => $restore]);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "Warden reinstated {$locked->typeLabel()} flag on {$visitor->full_name} as {$restore}. Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });

        $visitor = $flag->visitor()->first();
        $cancelled = $visitor && $flag->isActive() ? $this->assignments->cancelVisitsForFlaggedVisitor($visitor) : 0;
        if ($visitor) {
            $this->notify($visitor, 'Violation Record Restored',
                "A violation record on your account was restored: {$flag->typeLabel()}. See Profile › Compliance Record, or contact the facility.", $flag);
        }

        return ['flag' => $flag->fresh(), 'cancelled' => $cancelled];
    }

    // ----------------------------------------------------------- Resolve

    /**
     * A flag in force ends early. It stays a violation on record. The
     * Warden must give a reason; for a Records Officer it is optional.
     *
     * @throws ValidationException
     */
    public function resolve(VisitorFlag $flag, ?int $staffId, ?string $reason = null): VisitorFlag
    {
        $role = $this->assertRole($staffId, self::REVIEWER_ROLES, 'Only a Records Officer or the Warden can resolve a flag.');
        $reason = $role === self::ROLE_WARDEN
            ? $this->requireReason((string) $reason, 'resolving')
            : ($this->optional($reason, 500) ?? 'Resolved by the Records Officer.');

        return DB::transaction(function () use ($flag, $staffId, $reason, $role) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            if ($locked->status !== VisitorFlag::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['flag' => $locked->isPendingReview()
                    ? 'This report is still waiting for review. Confirm or dismiss it instead.'
                    : 'This flag has already been resolved.']);
            }
            if ($locked->hasExpired()) {
                throw ValidationException::withMessages(['flag' => 'This flag already ended on '
                    .$locked->expires_at->format('M j, Y').'. The visitor can book a visit again.']);
            }

            $locked->update([
                'status' => VisitorFlag::STATUS_RESOLVED,
                'resolved_by' => $staffId,
                'resolved_at' => now(),
            ]);

            Action::record($visitor->visitor_id, $locked, Action::RESOLVED, $staffId, $reason);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "Resolved {$locked->typeLabel()} flag for {$visitor->full_name}"
                .($role === self::ROLE_WARDEN ? " (Warden). Reason: {$reason}" : ''),
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });
    }

    // ------------------------------------------------------------ Revise

    /**
     * Warden: a flag in force gets a new end — a future date (it ends at the
     * end of that day) or null for "until resolved". Lengthening cancels the
     * newly covered visits; shortening restores nothing.
     *
     * @return array{flag: VisitorFlag, cancelled: int}
     *
     * @throws ValidationException
     */
    public function revise(VisitorFlag $flag, ?int $staffId, ?string $endDate, string $reason): array
    {
        $this->assertRole($staffId, [self::ROLE_WARDEN], 'Only the Warden can revise how long a flag applies.');
        $reason = $this->requireReason($reason, 'revising');

        $newEnd = null;
        if ($endDate !== null && $endDate !== '') {
            try {
                // Whole seconds, as the database stores it (so "unchanged" compares equal).
                $newEnd = Carbon::createFromFormat('Y-m-d', $endDate)->endOfDay()->startOfSecond();
            } catch (\Throwable) {
                throw ValidationException::withMessages(['end_date' => 'Choose a valid end date.']);
            }
            if (! $newEnd->isFuture()) {
                throw ValidationException::withMessages(['end_date' => 'The new end date must be today or later.']);
            }
        }

        $flag = DB::transaction(function () use ($flag, $staffId, $newEnd, $reason) {
            $visitor = $this->lockVisitor($flag->visitor_id);
            $locked = $this->lockFlag($flag);

            if (! $locked->isActive()) {
                throw ValidationException::withMessages(['flag' => 'Only a flag still in force can be revised.']);
            }
            $old = $locked->expires_at;
            $unchanged = ($old === null && $newEnd === null)
                || ($old !== null && $newEnd !== null && $old->toDateTimeString() === $newEnd->toDateTimeString());
            if ($unchanged) {
                throw ValidationException::withMessages(['end_date' => 'Choose an end different from the current one.']);
            }

            $locked->update(['expires_at' => $newEnd]);

            $label = fn (?Carbon $d) => $d ? $d->format('M j, Y') : 'until resolved';
            Action::record($visitor->visitor_id, $locked, Action::DURATION_REVISED, $staffId, $reason, [
                'from' => $old?->toIso8601String(),
                'to' => $newEnd?->toIso8601String(),
            ]);
            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "Warden revised {$locked->typeLabel()} flag on {$visitor->full_name}: {$label($old)} → {$label($newEnd)}. Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });

        $visitor = $flag->visitor()->first();
        $cancelled = $visitor ? $this->assignments->cancelVisitsForFlaggedVisitor($visitor) : 0;
        if ($visitor) {
            $this->notify($visitor, 'Suspension Updated', $flag->expires_at
                ? 'The suspension on your account now ends on '.$flag->expires_at->format('M j, Y').'. See Profile › Compliance Record, or contact the facility.'
                : 'The suspension on your account now lasts until the facility resolves it. See Profile › Compliance Record, or contact the facility.', $flag);
        }

        return ['flag' => $flag->fresh(), 'cancelled' => $cancelled];
    }

    // ---------------------------------------------------------- Lift bar

    /**
     * Warden: lift a permanent bar. Every violation stays on record; only
     * violations reported after this lift count toward a new bar. Visits
     * cancelled earlier are not restored. Each lift is its own history row.
     *
     * @throws ValidationException
     */
    public function liftBar(VisitorProfile $visitor, ?int $staffId, string $reason): VisitorProfile
    {
        $this->assertRole($staffId, [self::ROLE_WARDEN], 'Only the Warden can lift a permanent bar.');
        $reason = $this->requireReason($reason, 'lifting the bar');

        return DB::transaction(function () use ($visitor, $staffId, $reason) {
            $locked = $this->lockVisitor($visitor->visitor_id);

            if (! $locked->isBarredFromVisitation()) {
                throw ValidationException::withMessages(['visitor' => 'This visitor is not barred.']);
            }
            $counted = $locked->violationCount();

            $locked->forceFill(['bar_lifted_at' => now()])->save();

            Action::record($locked->visitor_id, null, Action::BAR_LIFTED, $staffId, $reason, [
                'violations_counted' => $counted,
                'violations_total' => $locked->totalViolationCount(),
            ]);
            AuditLog::record('update', 'visitor_profiles', $locked->visitor_id,
                "Warden lifted the permanent bar on {$locked->full_name} ({$counted} counted violations). Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            $this->notify($locked, 'Visitation Restored', self::BAR_LIFTED_NOTICE, null);

            return $locked;
        });
    }

    // ----------------------------------------------------------- Helpers

    /**
     * End $flag's hold inside the caller's transaction (visitor and flag
     * already locked): history row, and the generic notice when no other
     * hold remains and $notify.
     */
    private function endHold(VisitorProfile $visitor, VisitorFlag $flag, int $staffId, string $reason, bool $notify): void
    {
        $flag->update(['on_hold' => false]);
        Action::record($visitor->visitor_id, $flag, Action::HOLD_RELEASED, $staffId, $reason);

        if ($notify && ! $visitor->hasReviewHold()) {
            $this->notify($visitor, 'Hold Released', self::HOLD_RELEASED_NOTICE, $flag);
        }
    }

    /** The caller's role name, or a refusal (no staff profile / wrong role). */
    private function assertRole(?int $staffId, array $roles, string $message): string
    {
        if ($staffId === null) {
            throw ValidationException::withMessages(['staff' => self::NO_STAFF_PROFILE]);
        }

        $role = StaffProfile::with('account.role')->find($staffId)?->account?->role?->role_name;
        if (! in_array($role, $roles, true)) {
            throw ValidationException::withMessages(['staff' => $message]);
        }

        return $role;
    }

    private function assertNotOwnReport(VisitorFlag $flag, int $staffId): void
    {
        if ((int) $flag->flagged_by === $staffId) {
            throw ValidationException::withMessages(['flag' => 'You reported this yourself, so another officer must review it.']);
        }
    }

    private function assertDuration(string $duration): void
    {
        if (! array_key_exists($duration, VisitorFlag::DURATIONS)) {
            throw ValidationException::withMessages(['duration' => 'Choose how long the flag applies.']);
        }
    }

    private function requireReason(string $reason, string $what): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => "Give the reason for {$what} in at least 10 characters."]);
        }

        return mb_substr($reason, 0, 500);
    }

    /** First lock of every flag action: the visitor row (then the flag). */
    private function lockVisitor(int $visitorId): VisitorProfile
    {
        $visitor = VisitorProfile::whereKey($visitorId)->lockForUpdate()->first();
        if (! $visitor) {
            throw ValidationException::withMessages(['visitor' => 'This visitor no longer exists.']);
        }

        return $visitor;
    }

    private function lockFlag(VisitorFlag $flag): VisitorFlag
    {
        $locked = VisitorFlag::whereKey($flag->flag_id)->lockForUpdate()->first();
        if (! $locked) {
            throw ValidationException::withMessages(['flag' => 'This flag no longer exists.']);
        }

        return $locked->load('visitor');
    }

    private function alreadyReviewedMessage(VisitorFlag $flag): string
    {
        $by = $flag->reviewedBy()->value('full_name');

        return 'This report was already '.($flag->isDismissed() ? 'dismissed' : 'confirmed')
            .($by ? " by {$by}" : '').'.';
    }

    private function expiry(string $duration): ?Carbon
    {
        return $duration === 'until_resolved' ? null : now()->addDays((int) $duration);
    }

    private function optional(?string $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function roleLabel(string $role): string
    {
        return $role === self::ROLE_WARDEN ? 'Warden' : 'Records Officer';
    }

    /** In-app notice to the visitor; a failure never undoes the action. */
    private function notify(VisitorProfile $visitor, string $title, string $message, ?VisitorFlag $flag): void
    {
        if (! $visitor->account_id) {
            return;
        }

        try {
            Notification::notify($visitor->account_id, 'compliance_record', $title, $message,
                $flag ? 'visitor_flags' : 'visitor_profiles', $flag?->flag_id ?? $visitor->visitor_id);
        } catch (\Throwable $e) {
            Log::warning("Compliance notification failed for visitor #{$visitor->visitor_id}: ".$e->getMessage());
        }
    }

    /**
     * The visitor learns a violation is on record — category, the visitor
     * text and how long it applies. Never the internal description, the
     * action taken or who reported or reviewed it.
     */
    private function notifyConfirmed(VisitorFlag $flag, ?VisitorProfile $visitor): void
    {
        if (! $visitor) {
            return;
        }

        $until = $flag->expires_at
            ? 'Visits cannot be booked until '.$flag->expires_at->format('M j, Y').'.'
            : 'Visits cannot be booked until the facility resolves it.';
        if ($visitor->isBarredFromVisitation()) {
            $until = 'Your account has reached the limit of violations, so you can no longer book visits.';
        }

        $this->notify($visitor, 'Violation Recorded',
            "A violation was recorded on your account: {$flag->typeLabel()}."
                .($flag->visitor_summary ? " {$flag->visitor_summary}" : '')
                ." {$until} See Profile › Compliance Record, or contact the facility.",
            $flag);
    }
}
