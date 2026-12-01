<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A weekly visiting window: day + hours + visitor capacity per session.
 *
 * Each rule belongs to one "group":
 *   - a dorm (cell_block_id set) — that dorm's own visiting schedule, or
 *   - a PDL classification (cell_block_id null) — the original facility-wide
 *     policy: drug_related Thu/Sat, non_drug_related Fri/Sun (DatabaseSeeder).
 *
 * A PDL follows their dorm's rules when the dorm has any; otherwise the
 * classification rules still apply (both classifications' rules for a PDL
 * with drug and non-drug cases). rulesForPdl()/groupKeysForPdl() are the
 * single place that decides this — every scheduling path goes through them.
 */
class FacilityVisitationRule extends Model
{
    protected $table = 'facility_visitation_rules';
    protected $primaryKey = 'rule_id';
    public $timestamps = false;

    public const DAY_LABELS = [
        'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday',
        'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday',
    ];

    protected $fillable = [
        'cell_block_id',
        'pdl_classification',
        'day_of_week',
        'time_slot_start',
        'time_slot_end',
        'max_capacity',
        'effective_from',
        'effective_to',
        'special_reason',
    ];

    protected $casts = [
        'effective_from' => 'date',
        'effective_to' => 'date',
    ];

    public function schedules()
    {
        return $this->hasMany(VisitSchedule::class, 'rule_id', 'rule_id');
    }

    public function cellBlock()
    {
        return $this->belongsTo(CellBlock::class, 'cell_block_id', 'cell_block_id');
    }

    // --- Groups -------------------------------------------------------------

    /** "dorm:12" for a dorm rule, otherwise the classification. */
    public function groupKey(): string
    {
        return $this->cell_block_id ? 'dorm:' . $this->cell_block_id : (string) $this->pdl_classification;
    }

    /** Which rule group a PDL's visits follow: their dorm's, if it has rules; else their classification's. */
    public static function groupKeyForPdl(Pdl $pdl): string
    {
        // Per-request cache (container instance): dorm name => id for dorms with their own rules.
        if (! app()->bound(self::CACHE_KEY)) {
            // Only dorms with hours still in effect; a dorm whose hours were all
            // removed falls back to the classification days.
            app()->instance(self::CACHE_KEY, self::query()
                ->whereNotNull('facility_visitation_rules.cell_block_id')
                ->whereNull('facility_visitation_rules.special_reason')
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString()))
                ->join('cell_blocks', 'cell_blocks.cell_block_id', '=', 'facility_visitation_rules.cell_block_id')
                ->pluck('facility_visitation_rules.cell_block_id', 'cell_blocks.name')
                ->all());
        }
        $dormsWithRules = app(self::CACHE_KEY);

        $dormId = $pdl->cell_block !== null ? ($dormsWithRules[$pdl->cell_block] ?? null) : null;

        return $dormId ? 'dorm:' . $dormId : (string) $pdl->classification;
    }

    /** Forget the cached dorm lookup (after dorm rules are added or removed). */
    public static function flushGroupCache(): void
    {
        app()->forgetInstance(self::CACHE_KEY);
    }

    private const CACHE_KEY = 'visitation.dorms_with_rules';

    protected static function booted(): void
    {
        static::saved(fn () => self::flushGroupCache());
        static::deleted(fn () => self::flushGroupCache());
    }

    /**
     * A special visiting day's session: a one-day rule (effective_from =
     * effective_to) opened by a Record Officer outside the regular days.
     */
    public function isSpecial(): bool
    {
        return $this->special_reason !== null;
    }

    /** Only the regular weekly rules (no special visiting days). */
    public function scopeRegular(Builder $query): Builder
    {
        return $query->whereNull('special_reason');
    }

    public function scopeForGroup(Builder $query, string $groupKey): Builder
    {
        if (str_starts_with($groupKey, 'dorm:')) {
            return $query->where('cell_block_id', (int) substr($groupKey, 5));
        }

        return $query->whereNull('cell_block_id')->where('pdl_classification', $groupKey);
    }

    /**
     * Every rule group whose sessions $pdl may visit in: their dorm's alone
     * when the dorm has hours; otherwise both classifications for a PDL with
     * drug and non-drug cases (Pdl::caseGroup() 'both'), else their own one.
     *
     * @return array<int, string>
     */
    public static function groupKeysForPdl(Pdl $pdl): array
    {
        $key = self::groupKeyForPdl($pdl);

        if (! str_starts_with($key, 'dorm:') && $pdl->caseGroup() === 'both') {
            return ['drug_related', 'non_drug_related'];
        }

        return [$key];
    }

    /** The rules that apply to $pdl, filtered from $all when the caller already loaded every rule. */
    public static function rulesForPdl(Pdl $pdl, ?Collection $all = null): Collection
    {
        $keys = self::groupKeysForPdl($pdl);

        if ($all !== null) {
            return $all->filter(fn (self $rule) => in_array($rule->groupKey(), $keys, true))->values();
        }

        return self::query()
            ->where(function (Builder $query) use ($keys) {
                foreach ($keys as $key) {
                    $query->orWhere(fn (Builder $q) => $q->forGroup($key));
                }
            })
            ->orderBy('time_slot_start')
            ->get();
    }

    public function appliesTo(Pdl $pdl): bool
    {
        return in_array($this->groupKey(), self::groupKeysForPdl($pdl), true);
    }

    /** "Dorm 3" or "Drug-related PDLs" — for messages and lists. */
    public static function groupLabel(string $groupKey): string
    {
        if (str_starts_with($groupKey, 'dorm:')) {
            return CellBlock::whereKey((int) substr($groupKey, 5))->value('name') ?? 'Dorm';
        }

        return match ($groupKey) {
            'drug_related' => 'Drug-related PDLs',
            'non_drug_related' => 'Non-drug-related PDLs',
            default => $groupKey,
        };
    }

    public function isInEffectOn(string $date): bool
    {
        return (! $this->effective_from || $date >= $this->effective_from->toDateString())
            && (! $this->effective_to || $date <= $this->effective_to->toDateString());
    }

    /** "08:00–11:30" */
    public function hoursLabel(): string
    {
        return substr((string) $this->time_slot_start, 0, 5) . '–' . substr((string) $this->time_slot_end, 0, 5);
    }

    /**
     * "Thu, Sat 09:00–11:30, 13:00–16:30" for the rules in effect today or
     * starting later (sessions on the same days are listed together;
     * different day sets are separated by " · "), or null when there are none.
     */
    public static function summarize($rules): ?string
    {
        $today = now()->toDateString();
        $order = array_keys(self::DAY_LABELS);
        $rules = collect($rules)->reject(fn (self $r) => $r->isSpecial())->filter(fn (self $r) => $r->isInEffectOn($today) ||($r->effective_from && $r->effective_from->toDateString() > $today));
        if ($rules->isEmpty()) {
            return null;
        }

        // hours => "Thu, Sat", then the hours grouped under each set of days.
        return $rules->groupBy(fn ($r) => $r->hoursLabel())
            ->sortKeys()
            ->map(fn ($group) => $group->sortBy(fn ($r) => array_search($r->day_of_week, $order, true))
                ->map(fn ($r) => ucfirst($r->day_of_week))->unique()->join(', '))
            ->groupBy(fn ($days) => $days, true)
            ->map(fn ($hours, $days) => $days . ' ' . $hours->keys()->join(', '))
            ->join(' · ');
    }

    /** Visiting schedule for PDLs of a classification whose dorm has no hours of its own. */
    public static function classificationSummary(string $classification): ?string
    {
        return self::summarize(self::whereNull('cell_block_id')->where('pdl_classification', $classification)->get());
    }
}
