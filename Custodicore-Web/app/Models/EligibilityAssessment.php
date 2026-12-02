<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EligibilityAssessment extends Model
{
    protected $table = 'eligibility_assessments';
    protected $primaryKey = 'assessment_id';
    public $timestamps = false; // has assessed_at instead

    const CREATED_AT = null;

    protected $fillable = [
        'visit_request_id',
        'identity_check_result',
        'relationship_check_result',
        'history_check_result',
        'pdl_restriction_check_result',
        'overall_result',
        'flagged_reason',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'assessed_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function visitRequest()
    {
        return $this->belongsTo(VisitRequest::class, 'visit_request_id', 'visit_request_id');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(StaffProfile::class, 'reviewed_by', 'staff_id');
    }

    public function needsReview(): bool
    {
        return $this->overall_result === 'flagged_for_review' && $this->reviewed_at === null;
    }

    /**
     * Run the four checks for a visit request and store the result.
     * Re-running for the same visit_request updates the existing row
     * (visit_request_id is unique) rather than creating a duplicate —
     * useful since e.g. an ID getting verified after the fact should let
     * staff re-run the check rather than leaving a stale assessment.
     *
     * NOTE: this reads the *current* state of IDs/relationships/flags/
     * restrictions at the moment it's run. It's a snapshot, not something
     * that updates itself, except that adding, lifting or resolving a PDL
     * restriction or visitor flag re-runs it for the requests still awaiting
     * review (see recheckAwaitingReview). Otherwise re-run it with the
     * "Run Eligibility Check" button if something's changed.
     */
    /**
     * Re-run the check on the requests still awaiting review for a visitor
     * or a PDL, after one of their flags or restrictions changed. Returns
     * how many were re-checked.
     */
    public static function recheckAwaitingReview(?int $visitorId = null, ?int $pdlId = null): int
    {
        $visits = VisitRequest::awaitingReview()
            ->when($visitorId, fn ($q) => $q->where('visitor_id', $visitorId))
            ->when($pdlId, fn ($q) => $q->where('pdl_id', $pdlId))
            ->with(['visitor.idDocuments', 'visitor.flags', 'pdl.restrictions', 'relationship'])
            ->get();

        $visits->each(fn (VisitRequest $visit) => self::assessFor($visit));

        return $visits->count();
    }

    /**
     * The visitor's violations (active flags) that cover $date: a flag
     * "until resolved" covers every date until it is resolved, a flag with a
     * time limit only the dates before it ends (same rule as
     * VisitAssignmentService::flagCovers, which refuses the booking).
     *
     * @return \Illuminate\Support\Collection<int, VisitorFlag>
     */
    public static function violationsOn(VisitorProfile $visitor, \DateTimeInterface|string $date): \Illuminate\Support\Collection
    {
        $day = \Illuminate\Support\Carbon::parse($date)->startOfDay();

        return $visitor->activeFlags()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $day))
            ->orderBy('created_at')
            ->get();
    }

    /** "Visitor has violations on record: Rule Violation, Prohibited Item Attempt. Automatically rejected from visitation." */
    public static function violationsReason(\Illuminate\Support\Collection $violations): string
    {
        $types = $violations->map(fn (VisitorFlag $f) => $f->typeLabel())->unique()->join(', ');

        return "Visitor has violations on record: {$types}. Automatically rejected from visitation.";
    }

    public static function assessFor(VisitRequest $visitRequest): self
    {
        $visitor = $visitRequest->visitor;
        $pdl = $visitRequest->pdl;
        $relationship = $visitRequest->relationship;

        // 1. Identity check — the visitor's CURRENT government ID only (newest,
        // set-aside duplicates excluded; VisitorProfile::currentGovernmentId,
        // the same ID the booking rules use). An older ID rejected before a
        // replacement was approved is history and must not block the visit.
        $identityResult = 'flagged';
        $currentId = $visitor?->currentGovernmentId();
        if ($currentId?->verification_status === 'rejected') {
            $identityResult = 'rejected';
        } elseif ($currentId?->verification_status === 'verified') {
            $identityResult = 'pass';
        }

        // 2. Relationship check
        $relationshipResult = ($relationship && $relationship->verification_status === 'verified')
            ? 'pass'
            : 'requires_review';

        // Checks 3 and 4 are made against the visit date: a flag or
        // restriction may start or end before it.
        $visitDate = $visitRequest->relationLoaded('schedule')
            ? $visitRequest->schedule?->schedule_date
            : VisitSchedule::whereKey($visitRequest->schedule_id)->value('schedule_date');

        // 3. History check — the visitor's list of violations (flags) still
        // in force on the visit date. Any one of them rejects the visit.
        // A visitor who reached the violation limit can no longer visit at all.
        $violations = $visitor ? self::violationsOn($visitor, $visitDate ?? today()) : collect();
        $barred = $visitor?->isBarredFromVisitation() ?? false;
        $historyResult = ($barred || $violations->isNotEmpty()) ? 'has_prior_violations' : 'clean';

        // 4. PDL restriction check
        $restrictionResult = ($pdl && $pdl->restrictionsOn($visitDate ?? today())->exists())
            ? 'restricted'
            : 'no_restriction';

        // Overall — identity rejection, a violation on the visitor's record
        // and a PDL restriction are hard blockers: the visit is rejected
        // automatically ("If restricted -> visitation cannot proceed").
        // Everything else that needs a human look gets flagged rather than
        // auto-rejected.
        $flaggedReason = null;
        if ($identityResult === 'rejected') {
            $overall = 'rejected';
            $flaggedReason = 'Visitor identity document was rejected.';
        } elseif ($historyResult === 'has_prior_violations') {
            $overall = 'rejected';
            $flaggedReason = $barred
                ? 'Visitor reached the limit of ' . VisitorFlag::BAR_AFTER_VIOLATIONS . ' violations on record and can no longer visit. Automatically rejected from visitation.'
                : self::violationsReason($violations);
        } elseif ($restrictionResult === 'restricted') {
            $overall = 'rejected';
            $flaggedReason = 'PDL has an active restriction in place.';
        } elseif ($identityResult === 'flagged' || $relationshipResult === 'requires_review') {
            $overall = 'flagged_for_review';
            $reasons = [];
            if ($identityResult === 'flagged') $reasons[] = 'identity not yet verified';
            if ($relationshipResult === 'requires_review') $reasons[] = 'relationship not yet verified';
            $flaggedReason = ucfirst(implode('; ', $reasons)) . '.';
        } else {
            $overall = 'eligible';
        }

        return self::updateOrCreate(
            ['visit_request_id' => $visitRequest->visit_request_id],
            [
                'identity_check_result' => $identityResult,
                'relationship_check_result' => $relationshipResult,
                'history_check_result' => $historyResult,
                'pdl_restriction_check_result' => $restrictionResult,
                'overall_result' => $overall,
                'flagged_reason' => $flaggedReason,
                // Re-running clears any previous review — a changed input
                // means the earlier human sign-off no longer applies to
                // the new result.
                'reviewed_by' => null,
                'reviewed_at' => null,
            ]
        );
    }
}