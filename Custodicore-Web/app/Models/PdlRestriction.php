<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PdlRestriction extends Model
{
    protected $table = 'pdl_restrictions';
    protected $primaryKey = 'restriction_id';

    // CONFIRMED full enum from the actual migration — the phpMyAdmin
    // screenshot had truncated this to just the first 3 values.
    const TYPES = [
        'disciplinary', 'quarantine', 'court_order', 'transfer_pending',
        'legal_prohibition', 'victim_related', 'restraining_order',
    ];

    protected $fillable = [
        'pdl_id',
        'disciplinary_record_id',
        'restriction_type',
        'status',
        'start_date',
        'end_date',
        'reason',
        'imposed_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    protected static function booted(): void
    {
        // A new or lifted restriction changes the eligibility of this PDL's
        // requests still awaiting review: re-check them.
        static::saved(fn (self $restriction) => EligibilityAssessment::recheckAwaitingReview(pdlId: $restriction->pdl_id));

        // An active restriction cancels the PDL's upcoming visits it covers.
        static::saved(function (self $restriction) {
            if ($restriction->isActive() && $restriction->pdl) {
                app(\App\Services\VisitAssignmentService::class)->cancelVisitsForUnavailablePdl(
                    $restriction->pdl,
                    str_replace('_', ' ', $restriction->restriction_type).' restriction from '
                        .$restriction->start_date?->format('M j, Y')
                        .($restriction->end_date ? ' to '.$restriction->end_date->format('M j, Y') : ' (no end date)')
                );
            }
        });
    }

    /**
     * Active restrictions whose dates cover $date: started on or before it
     * and not ended before it (no end date = open-ended).
     */
    public function scopeInEffectOn($query, \DateTimeInterface|string $date)
    {
        $day = \Illuminate\Support\Carbon::parse($date)->toDateString();

        return $query->where('status', 'active')
            ->whereDate('start_date', '<=', $day)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $day));
    }

    /** Whether this restriction is active and its dates cover $date. */
    public function coversDate(\DateTimeInterface|string $date): bool
    {
        $day = \Illuminate\Support\Carbon::parse($date)->startOfDay();

        return $this->isActive()
            && $this->start_date && $this->start_date->lte($day)
            && (! $this->end_date || $this->end_date->gte($day));
    }

    public function pdl()
    {
        return $this->belongsTo(Pdl::class, 'pdl_id', 'pdl_id');
    }

    // The disciplinary incident that led to this restriction, if any.
    public function disciplinaryRecord()
    {
        return $this->belongsTo(PdlDisciplinaryRecord::class, 'disciplinary_record_id', 'disciplinary_record_id');
    }

    public function imposedBy()
    {
        // Corrected: imposed_by -> staff_profiles.staff_id
        return $this->belongsTo(StaffProfile::class, 'imposed_by', 'staff_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Not lifted, but its end date has passed: it stopped applying on its
     * own (bookings and the gate only count the dates a restriction covers),
     * so there is nothing left to lift.
     */
    public function hasEnded(): bool
    {
        return $this->isActive() && $this->end_date !== null && $this->end_date->lt(today());
    }

    /** Active and not yet past its end date (it may still start later). */
    public function isCurrent(): bool
    {
        return $this->isActive() && ! $this->hasEnded();
    }

    /**
     * Marks every restriction whose end date has passed as lifted (end date
     * kept, audited as done by the system), for one PDL or all of them.
     * Runs nightly (restrictions:lift-ended) and when PDL Records pages open,
     * so a restriction says "Lifted" as soon as its end date has passed.
     * A row that can't be lifted is logged and skipped, never thrown.
     *
     * @return array{lifted: int, failed: int}
     */
    public static function liftEnded(?int $pdlId = null): array
    {
        $ids = static::where('status', 'active')
            ->when($pdlId, fn ($q) => $q->where('pdl_id', $pdlId))
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', today()->toDateString())
            ->orderBy('restriction_id')
            ->pluck('restriction_id');

        $lifted = 0;
        $failed = 0;
        $liftedPdlIds = [];
        foreach ($ids as $id) {
            try {
                if ($pdlIdLifted = static::liftIfEnded((int) $id)) {
                    $lifted++;
                    $liftedPdlIds[$pdlIdLifted] = true;
                }
            } catch (\Throwable $e) {
                $failed++;
                \Illuminate\Support\Facades\Log::error("Could not lift ended restriction {$id}: {$e->getMessage()}");
            }
        }

        // Once per PDL, after all its ended restrictions are lifted, so a
        // visitor gets one notice even when several ended together.
        foreach (array_keys($liftedPdlIds) as $liftedPdlId) {
            try {
                static::notifyVisitorsPdlAvailable($liftedPdlId);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Could not notify visitors of PDL {$liftedPdlId}: {$e->getMessage()}");
            }
        }

        return ['lifted' => $lifted, 'failed' => $failed];
    }

    /**
     * After a restriction is lifted (by an officer or automatically), tells
     * the PDL's verified visitors in the app that visits can be booked again,
     * but only if the PDL is actually visitable today (still in custody, no
     * other restriction in effect). The wording stays generic, like the
     * cancellation notice, so restriction details stay with staff.
     * Not emailed: `visit_pdl_available` is not in Notification::EMAILED_TYPES.
     * The app files any `visit…` type under Visits.
     *
     * @return int how many visitors were notified
     */
    public static function notifyVisitorsPdlAvailable(int $pdlId): int
    {
        $pdl = Pdl::find($pdlId);
        if (! $pdl || ! $pdl->isVisitableOn(today())) {
            return 0;
        }

        $accountIds = $pdl->visitorRelationships()
            ->where('verification_status', 'verified')
            ->with('visitor:visitor_id,account_id')
            ->get()
            ->pluck('visitor.account_id')
            ->filter()
            ->unique();

        foreach ($accountIds as $accountId) {
            Notification::notify(
                (int) $accountId,
                'visit_pdl_available',
                'PDL Available for Visits',
                "{$pdl->full_name} is available for visitation again. You can now book a visit.",
                'pdls',
                $pdl->pdl_id
            );
        }

        return $accountIds->count();
    }

    /** Lifts one restriction if it has ended. Locked and re-checked, so running twice changes nothing. */
    /** @return int|null the lifted restriction's PDL id, or null when nothing changed */
    private static function liftIfEnded(int $restrictionId): ?int
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($restrictionId) {
            $restriction = static::whereKey($restrictionId)->lockForUpdate()->first();

            if (! $restriction || ! $restriction->hasEnded()) {
                return null;
            }

            $restriction->update(['status' => 'lifted']);

            $restriction->loadMissing('pdl');
            $log = AuditLog::record('update', 'pdl_restrictions', $restriction->restriction_id,
                'System lifted '.str_replace('_', ' ', $restriction->restriction_type).' restriction for '
                    .($restriction->pdl?->full_name ?? 'PDL #'.$restriction->pdl_id)
                    .' automatically: it ended on '.$restriction->end_date->format('M j, Y'),
                Module::CODE_PDL_MANAGEMENT);
            // Done by the system, not by the officer whose page view triggered it.
            if ($log->account_id !== null) {
                $log->update(['account_id' => null]);
            }

            return (int) $restriction->pdl_id;
        });
    }
}
