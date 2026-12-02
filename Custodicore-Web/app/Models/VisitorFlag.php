<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VisitorFlag extends Model
{
    protected $table = 'visitor_flags';
    protected $primaryKey = 'flag_id';
    public $timestamps = false; // only has created_at

    const TYPES = [
        'denied_visit', 'disciplinary_issue', 'officer_conflict',
        'rule_violation', 'prohibited_item_attempt', 'disruptive_behavior', 'other',
    ];

    const CREATED_AT = 'created_at';

    /**
     * A visitor with this many violations on record (every CONFIRMED flag
     * counts, active, expired or resolved; pending and dismissed reports do
     * not) can no longer visit: each booking is refused and each visit
     * request is rejected automatically.
     */
    public const BAR_AFTER_VIOLATIONS = 3;

    /** A Front Desk report waiting for the Records Officer or Warden. */
    public const STATUS_PENDING_REVIEW = 'pending_review';

    /** A confirmed flag in force (until it ends or is resolved). */
    public const STATUS_ACTIVE = 'active';

    /** A confirmed flag ended early by an officer. Still a violation on record. */
    public const STATUS_RESOLVED = 'resolved';

    /** A report or flag set aside: no effect, never counts, never shown to the visitor. */
    public const STATUS_DISMISSED = 'dismissed';

    /** Confirmed flags: the violations on record (count toward the bar). */
    public const CONFIRMED_STATUSES = [self::STATUS_ACTIVE, self::STATUS_RESOLVED];

    /**
     * Pending reports of this type reach the Warden's badge at once (other
     * reports after REVIEW_ESCALATION_HOURS). A hold is never automatic: a
     * Records Officer or the Warden places it (on_hold, with a reason).
     */
    public const URGENT_TYPES = ['prohibited_item_attempt'];

    /** Categories the Front Desk can report at the gate. */
    public const REPORT_TYPES = ['prohibited_item_attempt', 'rule_violation', 'disruptive_behavior', 'other'];

    protected $fillable = [
        'visitor_id',
        'flag_type',
        'description',
        'action_taken',
        'visitor_summary',
        'review_note',
        'related_visit_request_id',
        'flagged_by',
        'reviewed_by',
        'reviewed_at',
        'status',
        'on_hold',
        'expires_at',
        'resolved_by',
        'resolved_at',
    ];

    protected $casts = [
        'on_hold' => 'boolean',
        'reviewed_at' => 'datetime',
        'resolved_at' => 'datetime',
        'expires_at' => 'datetime',
        // $timestamps is off, so Eloquent won't cast created_at by itself.
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // $timestamps is off, so created_at would come from the database
        // default (the database clock). Set it from the app clock instead:
        // "reported at the gate today" compares it with the app's date.
        static::creating(function (self $flag) {
            $flag->created_at ??= now();
        });

        // A new or resolved flag changes the eligibility of this visitor's
        // requests still awaiting review: re-check them.
        static::saved(fn (self $flag) => EligibilityAssessment::recheckAwaitingReview(visitorId: $flag->visitor_id));
    }

    public function visitor()
    {
        return $this->belongsTo(VisitorProfile::class, 'visitor_id', 'visitor_id');
    }

    public function flaggedBy()
    {
        return $this->belongsTo(StaffProfile::class, 'flagged_by', 'staff_id');
    }

    public function resolvedBy()
    {
        return $this->belongsTo(StaffProfile::class, 'resolved_by', 'staff_id');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(StaffProfile::class, 'reviewed_by', 'staff_id');
    }

    /** The visit a Front Desk report was made at (null for a flag added directly). */
    public function relatedVisit()
    {
        return $this->belongsTo(VisitRequest::class, 'related_visit_request_id', 'visit_request_id');
    }

    public function isPendingReview(): bool
    {
        return $this->status === self::STATUS_PENDING_REVIEW;
    }

    public function isDismissed(): bool
    {
        return $this->status === self::STATUS_DISMISSED;
    }

    public function isConfirmed(): bool
    {
        return in_array($this->status, self::CONFIRMED_STATUSES, true);
    }

    /** Whether this pending report holds the visitor's account (placed by an officer). */
    public function isHold(): bool
    {
        return $this->isPendingReview() && (bool) $this->on_hold;
    }

    /** The restriction history of this flag (append-only). */
    public function restrictionActions()
    {
        return $this->hasMany(VisitorRestrictionAction::class, 'flag_id', 'flag_id');
    }

    /**
     * The status it had before it was dismissed, from the history, when it
     * was a confirmed record (so the Warden can reinstate it); else null.
     */
    public function statusBeforeDismissal(): ?string
    {
        if (! $this->isDismissed()) {
            return null;
        }

        $previous = $this->restrictionActions()
            ->where('action', VisitorRestrictionAction::DISMISSED)
            ->orderByDesc('action_id')
            ->first()?->details['previous_status'] ?? null;

        return in_array($previous, self::CONFIRMED_STATUSES, true) ? $previous : null;
    }

    /** Confirmed flags: active or resolved (violations on record). */
    public function scopeConfirmed($query)
    {
        return $query->whereIn('status', self::CONFIRMED_STATUSES);
    }

    public function scopePendingReview($query)
    {
        return $query->where('status', self::STATUS_PENDING_REVIEW);
    }

    /** Pending reports waiting longer than $hours (Warden escalation). */
    public function scopeOverdueReview($query, int $hours = self::REVIEW_ESCALATION_HOURS)
    {
        return $query->pendingReview()->where('created_at', '<=', now()->subHours($hours));
    }

    /**
     * Pending reports on the Warden's badge: URGENT_TYPES (a prohibited
     * item) at once, any other after REVIEW_ESCALATION_HOURS.
     */
    public function scopeNeedsWardenAttention($query)
    {
        return $query->pendingReview()->where(fn ($q) => $q->whereIn('flag_type', self::URGENT_TYPES)
            ->orWhere('created_at', '<=', now()->subHours(self::REVIEW_ESCALATION_HOURS)));
    }

    /** Pending reports older than this appear on the Warden's badge. */
    public const REVIEW_ESCALATION_HOURS = 48;

    /**
     * Reports made at the gate on $date (tied to a visit) that are still
     * open: pending review, or confirmed and in force. Such a visitor is
     * refused for the rest of that day (VisitorProfile::hasOpenReportOn).
     */
    public function scopeOpenGateReportOn($query, \DateTimeInterface|string $date)
    {
        return $query->whereNotNull('related_visit_request_id')
            ->whereIn('status', [self::STATUS_PENDING_REVIEW, self::STATUS_ACTIVE])
            ->whereDate('created_at', \Illuminate\Support\Carbon::parse($date)->toDateString());
    }

    /** Pending reports that currently hold the account (on_hold, placed by an officer). */
    public function scopeHolds($query)
    {
        return $query->pendingReview()->where('on_hold', true);
    }

    /** How long a new flag can apply, in days (null = until resolved). */
    public const DURATIONS = [
        '7' => '7 days',
        '30' => '30 days',
        '90' => '90 days',
        '180' => '6 months',
        '365' => '1 year',
        'until_resolved' => 'Until resolved',
    ];

    /** Not resolved, and its time limit (if any) hasn't passed. */
    public function isActive(): bool
    {
        return $this->status === 'active' && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function hasExpired(): bool
    {
        return $this->status === 'active' && $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    /** Active, unexpired flags (query). */
    public function scopeActive($query)
    {
        return $query->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * "Flagged until Nov 20, 2026 · 30 days left", "Flagged until resolved",
     * "Expired Nov 20, 2026" or "Resolved Oct 21, 2026".
     */
    public function durationLabel(): string
    {
        if ($this->isPendingReview()) {
            return 'Pending review';
        }
        if ($this->isDismissed()) {
            return 'Dismissed ' . ($this->reviewed_at?->format('M j, Y') ?? '');
        }
        if ($this->status === 'resolved') {
            return 'Resolved ' . ($this->resolved_at?->format('M j, Y') ?? '');
        }
        if ($this->expires_at === null) {
            return 'Flagged until resolved';
        }
        if (! $this->expires_at->isFuture()) {
            return 'Flagged has ended. ' . $this->expires_at->format('M j, Y');
        }

        $days = (int) ceil(now()->floatDiffInDays($this->expires_at));

        return 'Flagged until ' . $this->expires_at->format('M j, Y') . ' · ' . $days . ' ' . ($days === 1 ? 'day' : 'days') . ' left';
    }

    /**
     * The one status every staff page shows, so the five states are never
     * confused: PENDING REVIEW (a report waiting for review), CONFIRMED ·
     * ACTIVE (in force), CONFIRMED · EXPIRED (ran out on its own), RESOLVED
     * (ended early by an officer; still on record) and DISMISSED (set aside;
     * never counts).
     */
    public function statusLabel(): string
    {
        return match (true) {
            $this->isPendingReview() => 'PENDING REVIEW',
            $this->isDismissed() => 'DISMISSED',
            $this->status === self::STATUS_RESOLVED => 'RESOLVED',
            $this->hasExpired() => 'CONFIRMED · EXPIRED',
            default => 'CONFIRMED · ACTIVE',
        };
    }

    /** Badge class for public/css/styles.css (.badge.<class>), per statusLabel(). */
    public function statusBadge(): string
    {
        return match (true) {
            $this->isPendingReview() => 'detained',
            $this->isDismissed() => 'deceased',
            $this->status === self::STATUS_RESOLVED => 'active',
            $this->hasExpired() => 'released',
            default => 'restricted',
        };
    }

    /** Chip class for the Tailwind pages (cc-chip-*), per statusLabel(). */
    public function statusChip(): string
    {
        return match (true) {
            $this->isPendingReview() => 'cc-chip-info',
            $this->isDismissed() => 'cc-chip-neutral',
            $this->status === self::STATUS_RESOLVED => 'cc-chip-success',
            $this->hasExpired() => 'cc-chip-neutral',
            default => 'cc-chip-danger',
        };
    }

    public function typeLabel(): string
    {
        return ucwords(str_replace('_', ' ', $this->flag_type));
    }
}
