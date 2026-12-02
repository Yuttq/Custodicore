<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One action on a visitor's restrictions, kept forever (append-only): hold
 * placed / released, report confirmed / dismissed / reinstated, flag
 * resolved, duration revised, permanent bar lifted. Who, when and the
 * internal reason — never shown to the visitor.
 *
 * Rows are only ever created (through VisitorFlagService). Updating or
 * deleting one throws here; on MySQL, database triggers also reject it
 * (migration 2026_12_02_000500). They are removed only with their visitor,
 * by the foreign-key cascade.
 */
class VisitorRestrictionAction extends Model
{
    protected $table = 'visitor_restriction_actions';

    protected $primaryKey = 'action_id';

    public $timestamps = false;

    public const HOLD_PLACED = 'hold_placed';

    public const HOLD_RELEASED = 'hold_released';

    public const CONFIRMED = 'confirmed';

    public const DISMISSED = 'dismissed';

    public const REINSTATED = 'reinstated';

    public const RESOLVED = 'resolved';

    public const DURATION_REVISED = 'duration_revised';

    public const BAR_LIFTED = 'bar_lifted';

    private const LABELS = [
        self::HOLD_PLACED => 'Hold placed',
        self::HOLD_RELEASED => 'Hold released',
        self::CONFIRMED => 'Confirmed',
        self::DISMISSED => 'Dismissed',
        self::REINSTATED => 'Reinstated',
        self::RESOLVED => 'Resolved',
        self::DURATION_REVISED => 'Duration revised',
        self::BAR_LIFTED => 'Permanent bar lifted',
    ];

    protected $fillable = ['visitor_id', 'flag_id', 'action', 'reason', 'details', 'staff_id', 'created_at'];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $action) {
            $action->created_at ??= now();
        });

        static::updating(function () {
            throw new \LogicException('Restriction history is append-only: an action cannot be changed.');
        });

        static::deleting(function () {
            throw new \LogicException('Restriction history is append-only: an action cannot be deleted.');
        });
    }

    public static function record(int $visitorId, ?VisitorFlag $flag, string $action, ?int $staffId, string $reason, ?array $details = null): self
    {
        return self::create([
            'visitor_id' => $visitorId,
            'flag_id' => $flag?->flag_id,
            'action' => $action,
            'reason' => mb_substr($reason, 0, 500),
            'details' => $details,
            'staff_id' => $staffId,
        ]);
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? ucfirst(str_replace('_', ' ', $this->action));
    }

    public function visitor()
    {
        return $this->belongsTo(VisitorProfile::class, 'visitor_id', 'visitor_id');
    }

    public function flag()
    {
        return $this->belongsTo(VisitorFlag::class, 'flag_id', 'flag_id');
    }

    public function staff()
    {
        return $this->belongsTo(StaffProfile::class, 'staff_id', 'staff_id');
    }
}
