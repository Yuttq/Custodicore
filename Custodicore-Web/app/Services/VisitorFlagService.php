<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Module;
use App\Models\Notification;
use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Models\VisitorProfile;
use App\Models\VisitRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Every change to a visitor flag, one place for its rules:
 *
 *  report()   Front Desk: an incident at the gate, `pending_review`, linked
 *             to the visit and the reporting officer; optionally denies entry
 *             for that visit. Never a suspension and never counts toward the
 *             bar. A prohibited-item report puts the account on hold
 *             (VisitorProfile::hasReviewHold) until reviewed.
 *  flag()     Records Officer: a flag added directly (confirmed at once).
 *  confirm()  Records Officer or Warden: a pending report becomes a flag in
 *             force for the chosen duration; covered visits are cancelled
 *             and the visitor is notified.
 *  dismiss()  Records Officer or Warden: a pending report is set aside. Only
 *             the Warden may dismiss an already-confirmed flag (to correct a
 *             mistake; the route asks for the password again). A dismissed
 *             flag never counts toward the bar and is never shown to the
 *             visitor. Visits already cancelled are not restored.
 *  resolve()  Records Officer: a flag in force ends early (still on record).
 *
 * Each runs in a transaction with the rows it changes locked, refuses a
 * caller without a staff profile or with the wrong role, refuses review by
 * the officer who reported it, and writes an audit entry.
 */
class VisitorFlagService
{
    public const ROLE_FRONT_DESK = 'Front Desk Officer';

    public const ROLE_RECORDS_OFFICER = 'Record Officer';

    public const ROLE_WARDEN = 'System Administrator/Warden';

    public const REVIEWER_ROLES = [self::ROLE_RECORDS_OFFICER, self::ROLE_WARDEN];

    public const NO_STAFF_PROFILE = 'Your account has no staff profile, so this action cannot be recorded. Ask an administrator to complete your staff profile.';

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
            $this->assignments->lockVisitor($visitor);

            if ($visitor->flags()->where('flag_type', $data['flag_type'])->active()->exists()) {
                throw ValidationException::withMessages(['flag_type' => 'This visitor already has an active flag of this type.']);
            }

            $flag = VisitorFlag::create([
                'visitor_id' => $visitor->visitor_id,
                'flag_type' => $data['flag_type'],
                'description' => $data['description'],
                'flagged_by' => $staffId,
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
                'status' => VisitorFlag::STATUS_ACTIVE,
                'expires_at' => $this->expiry($duration),
            ]);

            AuditLog::record('create', 'visitor_flags', $flag->flag_id,
                "Flagged {$visitor->full_name}: {$flag->typeLabel()} (" . VisitorFlag::DURATIONS[$duration] . ')',
                Module::CODE_VISITOR_MANAGEMENT);

            return $flag;
        });

        // After commit, as before: each covered visit is cancelled in its own transaction.
        $cancelled = $this->assignments->cancelVisitsForFlaggedVisitor($visitor);

        return ['flag' => $flag, 'cancelled' => $cancelled, 'duration' => $duration];
    }

    // ----------------------------------------------------------- Confirm

    /**
     * A pending report becomes a flag in force: from now for $duration, with
     * the text the visitor will see. Covered upcoming visits are cancelled
     * and the visitor is notified.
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
            $locked = $this->lockFlag($flag);

            if (! $locked->isPendingReview()) {
                throw ValidationException::withMessages(['flag' => $this->alreadyReviewedMessage($locked)]);
            }
            $this->assertNotOwnReport($locked, $staffId);

            $locked->update([
                'status' => VisitorFlag::STATUS_ACTIVE,
                'expires_at' => $this->expiry($duration),
                'visitor_summary' => $this->optional($visitorSummary, 500),
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);

            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} confirmed report on {$locked->visitor?->full_name}: {$locked->typeLabel()} ("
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
     * Set a report aside, with an internal reason. A Records Officer or the
     * Warden may dismiss a pending report; only the Warden may dismiss a
     * confirmed flag (active or resolved). Visits already cancelled are not
     * restored.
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
            $locked = $this->lockFlag($flag);
            $previous = $locked->status;

            if ($locked->isDismissed()) {
                throw ValidationException::withMessages(['flag' => $this->alreadyReviewedMessage($locked)]);
            }
            if ($locked->isConfirmed() && $role !== self::ROLE_WARDEN) {
                throw ValidationException::withMessages(['flag' => 'Only the Warden can dismiss a confirmed flag.']);
            }
            $this->assertNotOwnReport($locked, $staffId);

            $locked->update([
                'status' => VisitorFlag::STATUS_DISMISSED,
                'review_note' => mb_substr($reason, 0, 500),
                'reviewed_by' => $staffId,
                'reviewed_at' => now(),
            ]);

            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "{$this->roleLabel($role)} dismissed "
                .($previous === VisitorFlag::STATUS_PENDING_REVIEW ? 'report' : "confirmed ({$previous}) flag")
                ." on {$locked->visitor?->full_name}: {$locked->typeLabel()}. Reason: {$reason}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });
    }

    // ----------------------------------------------------------- Resolve

    /**
     * A flag in force ends early. It stays a violation on record.
     *
     * @throws ValidationException
     */
    public function resolve(VisitorFlag $flag, ?int $staffId): VisitorFlag
    {
        $this->assertRole($staffId, [self::ROLE_RECORDS_OFFICER], 'Only a Records Officer can resolve a flag.');

        return DB::transaction(function () use ($flag, $staffId) {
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

            AuditLog::record('update', 'visitor_flags', $locked->flag_id,
                "Resolved {$locked->typeLabel()} flag for {$locked->visitor?->full_name}",
                Module::CODE_VISITOR_MANAGEMENT);

            return $locked;
        });
    }

    // ----------------------------------------------------------- Helpers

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

    private function expiry(string $duration): ?\Illuminate\Support\Carbon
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

    /**
     * The visitor learns a violation is on record — category, the visitor
     * text and how long it applies. Never the internal description, the
     * action taken or who reported or reviewed it.
     */
    private function notifyConfirmed(VisitorFlag $flag, ?VisitorProfile $visitor): void
    {
        if (! $visitor?->account_id) {
            return;
        }

        $until = $flag->expires_at
            ? 'Visits cannot be booked until '.$flag->expires_at->format('M j, Y').'.'
            : 'Visits cannot be booked until the facility resolves it.';
        if ($visitor->isBarredFromVisitation()) {
            $until = 'Your account has reached the limit of violations, so you can no longer book visits.';
        }

        try {
            Notification::notify(
                $visitor->account_id,
                'compliance_record',
                'Violation Recorded',
                "A violation was recorded on your account: {$flag->typeLabel()}."
                    .($flag->visitor_summary ? " {$flag->visitor_summary}" : '')
                    ." {$until} See Profile › Compliance Record, or contact the facility.",
                'visitor_flags',
                $flag->flag_id
            );
        } catch (\Throwable $e) {
            // The confirmation is saved; a failed notice must not undo it.
            Log::warning("Compliance notification failed for flag #{$flag->flag_id}: ".$e->getMessage());
        }
    }
}
