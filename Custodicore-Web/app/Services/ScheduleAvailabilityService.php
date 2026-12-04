<?php

namespace App\Services;

use App\Models\FacilityVisitationRule;
use App\Models\SystemSetting;
use App\Models\VisitorFlag;
use App\Models\VisitorPdlRelationship;
use App\Models\VisitorProfile;
use App\Models\VisitRequest;
use App\Models\VisitSchedule;
use App\Models\VisitSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Read-only visit-slot availability for the mobile visitor calendar.
 *
 * The facility_visitation_rules policy says which sessions a PDL can have
 * on each day; a session is bookable only once the Record Officer has
 * created (published) it as a visit_schedules row in Manage Visitor Slots,
 * left it open, and it still has seats. A rule session with no row is
 * `not_published`: dates are never open by default, and neither this
 * service nor booking creates visit_schedules rows for visitors.
 *
 * Slots are the sessions of a visiting day (morning, afternoon). A visit is
 * one day: the visitor picks one or more of that day's available sessions
 * and they form ONE visit (one visit.max_per_week count). Each day also
 * reports `wholeDay` — all of its sessions as one visit — when it has more
 * than one session.
 *
 * Unavailable slots carry a machine-readable `reason`:
 *   past             — the date is before today (Asia/Manila)
 *   ended            — today, but the slot's end time has passed
 *   not_eligible     — the PDL's classification has no visiting rule that day
 *   not_in_effect    — a rule exists for that day but is outside effective_from/to
 *   not_published    — the Record Officer has not created this session for the date
 *   pdl_unavailable  — PDL not in active custody, or has an active restriction
 *   closed           — the overlaid visit_schedules row is closed
 *   already_scheduled — this visitor already has an active visit for this PDL on this date
 *   daily_limit      — this visitor already has an active visit with ANOTHER PDL on this
 *                      date (one PDL per visitor per day)
 *   full             — no capacity left
 *   weekly_limit     — the visitor already holds visit.max_per_week visits that week
 *   reported_today  — the visitor has an open gate report for this date
 *   visitor_restricted — a visitor flag, account hold, or visitation bar prevents booking
 */
class ScheduleAvailabilityService
{
    public const REASON_PAST = 'past';
    public const REASON_ENDED = 'ended';
    public const REASON_NOT_ELIGIBLE = 'not_eligible';
    public const REASON_NOT_IN_EFFECT = 'not_in_effect';
    public const REASON_NOT_PUBLISHED = 'not_published';
    public const REASON_PDL_UNAVAILABLE = 'pdl_unavailable';
    public const REASON_CLOSED = 'closed';
    public const REASON_ALREADY_SCHEDULED = 'already_scheduled';
    public const REASON_DAILY_LIMIT = 'daily_limit';
    public const REASON_FULL = 'full';
    public const REASON_WEEKLY_LIMIT = 'weekly_limit';
    public const REASON_REPORTED_TODAY = 'reported_today';
    public const REASON_VISITOR_RESTRICTED = 'visitor_restricted';

    private const DAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    public function timezone(): string
    {
        return config('visitation.timezone', 'Asia/Manila');
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    /**
     * The visitor's verified relationships, optionally narrowed to one.
     *
     * @return Collection<int, VisitorPdlRelationship>
     */
    public function verifiedRelationships(VisitorProfile $visitor): Collection
    {
        return VisitorPdlRelationship::where('visitor_id', $visitor->visitor_id)
            ->where('verification_status', 'verified')
            ->with(['pdl.restrictions'])
            ->orderBy('relationship_id')
            ->get()
            ->filter(fn ($r) => $r->pdl !== null)
            ->values();
    }

    /**
     * Availability for each relationship over [from, to] (inclusive, Y-m-d).
     *
     * @param  Collection<int, VisitorPdlRelationship>  $relationships
     * @return array<int, array<string, mixed>>
     */
    public function forRelationships(
        VisitorProfile $visitor,
        Collection $relationships,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        if ($relationships->isEmpty()) {
            return [];
        }

        $now = $this->now();
        $rules = FacilityVisitationRule::orderBy('time_slot_start')->get();
        $schedules = $this->schedulesInRange($from, $to);
        $occupied = $this->occupiedBySchedule($schedules);
        $ownBookings = $this->visitorBookings($visitor, $from, $to);
        $openReportDates = $this->openGateReportDates($visitor, $from, $to);
        $visitorRestrictedDates = $this->visitorRestrictedDates($visitor, $from, $to);
        $weekly = [
            'counts' => $this->weeklyVisitCounts($visitor, $from, $to),
            'limit' => $this->maxVisitsPerWeek(),
        ];

        return $relationships->map(fn (VisitorPdlRelationship $relationship) => $this->relationshipAvailability(
            $relationship, $rules, $schedules, $occupied, $ownBookings, $openReportDates,
            $visitorRestrictedDates, $weekly, $from, $to, $now
        ))->values()->all();
    }

    /** Only integer stored values from 1 through 7 are valid; missing/corrupt values fall back to 2. */
    public function maxVisitsPerWeek(): int
    {
        $raw = trim((string) SystemSetting::value('visit.max_per_week', '2'));

        if (preg_match('/^-?\d+$/', $raw) !== 1) {
            return 2;
        }

        $limit = (int) $raw;

        return $limit >= 1 && $limit <= 7 ? $limit : 2;
    }

    /**
     * `visit.max_per_week` counts: the visitor's visits in capacity statuses
     * (across all PDLs) per Monday–Sunday week of visit_schedules.schedule_date,
     * over the complete weeks covering [from, to]. A visit is one
     * visit_requests row however many sessions it has, so a whole-day visit
     * counts once.
     *
     * @return array<string, int> weekStart (Y-m-d Monday) => visits that week
     */
    public function weeklyVisitCounts(VisitorProfile $visitor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $weekStart = $this->weekStart($from);
        $weekEnd = CarbonImmutable::parse($this->weekStart($to))->addDays(6)->toDateString();

        $counts = [];
        VisitRequest::query()
            ->join('visit_schedules', 'visit_schedules.schedule_id', '=', 'visit_requests.schedule_id')
            ->where('visit_requests.visitor_id', $visitor->visitor_id)
            ->whereIn('visit_requests.status', VisitAssignmentService::CAPACITY_STATUSES)
            ->whereDate('visit_schedules.schedule_date', '>=', $weekStart)
            ->whereDate('visit_schedules.schedule_date', '<=', $weekEnd)
            ->selectRaw('visit_schedules.schedule_date as schedule_date, COUNT(*) as aggregate')
            ->groupBy('visit_schedules.schedule_date')
            ->toBase()
            ->get()
            ->each(function ($row) use (&$counts) {
                $week = $this->weekStart(CarbonImmutable::parse(substr((string) $row->schedule_date, 0, 10)));
                $counts[$week] = ($counts[$week] ?? 0) + (int) $row->aggregate;
            });

        return $counts;
    }

    /**
     * The visitor's weekly-limit usage for every Monday–Sunday week touching
     * [from, to], for the app's "1 of 2 visits used" counter. Read-only; it
     * uses the same counts as the `weekly_limit` slot reason and the booking
     * re-check (weeklyVisitCounts), so all three always agree.
     *
     * @return array{limit:int, weeks:array<int, array{weekStart:string, weekEnd:string, used:int, remaining:int}>}
     */
    public function weeklySummary(VisitorProfile $visitor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $limit = $this->maxVisitsPerWeek();
        $counts = $this->weeklyVisitCounts($visitor, $from, $to);

        $weeks = [];
        $last = $this->weekStart($to);
        for ($week = CarbonImmutable::parse($this->weekStart($from)); $week->toDateString() <= $last; $week = $week->addWeek()) {
            $used = $counts[$week->toDateString()] ?? 0;
            $weeks[] = [
                'weekStart' => $week->toDateString(),
                'weekEnd' => $week->addDays(6)->toDateString(),
                'used' => $used,
                'remaining' => max($limit - $used, 0),
            ];
        }

        return ['limit' => $limit, 'weeks' => $weeks];
    }

    /** @return array<string, true> Dates with an open report tied to a gate visit. */
    private function openGateReportDates(VisitorProfile $visitor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return VisitorFlag::query()
            ->where('visitor_id', $visitor->visitor_id)
            ->whereNotNull('related_visit_request_id')
            ->whereIn('status', [VisitorFlag::STATUS_PENDING_REVIEW, VisitorFlag::STATUS_ACTIVE])
            ->whereDate('created_at', '>=', $from->toDateString())
            ->whereDate('created_at', '<=', $to->toDateString())
            ->selectRaw('DATE(created_at) as report_date')
            ->distinct()
            ->pluck('report_date')
            ->mapWithKeys(fn ($date) => [(string) $date => true])
            ->all();
    }

    /** @return array<string, true> Dates covered by a visitor-level restriction. */
    private function visitorRestrictedDates(VisitorProfile $visitor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $freshVisitor = VisitorProfile::whereKey($visitor->visitor_id)->firstOrFail();
        $barred = $freshVisitor->isBarredFromVisitation();
        $onHold = $freshVisitor->hasReviewHold();
        $activeFlags = $freshVisitor->activeFlags()->get(['flag_id', 'expires_at']);
        $restrictedDates = [];

        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $day = $date->startOfDay();
            $coveredByFlag = $activeFlags->contains(
                fn (VisitorFlag $flag) => $flag->expires_at === null || $flag->expires_at->gt($day)
            );

            if ($barred || $onHold || $coveredByFlag) {
                $restrictedDates[$date->toDateString()] = true;
            }
        }

        return $restrictedDates;
    }

    /** The Monday (Y-m-d) of $date's Monday–Sunday week. */
    public function weekStart(CarbonImmutable $date): string
    {
        return $date->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }

    /**
     * The one slot starting at $startTime ("HH:MM") on $date for this
     * relationship, with the same availability/reason the calendar shows,
     * or null when the facility has no slot at that time that day.
     *
     * @return array<string, mixed>|null
     */
    public function slotFor(
        VisitorProfile $visitor,
        VisitorPdlRelationship $relationship,
        CarbonImmutable $date,
        string $startTime
    ): ?array {
        $relationship->loadMissing('pdl.restrictions');
        if (! $relationship->pdl) {
            return null;
        }

        $result = $this->forRelationships($visitor, collect([$relationship]), $date, $date)[0];

        return collect($result['days'][0]['slots'] ?? [])->firstWhere('startTime', $this->hm($startTime));
    }

    private function relationshipAvailability(
        VisitorPdlRelationship $relationship,
        Collection $rules,
        Collection $schedules,
        array $occupied,
        array $ownBookings,
        array $openReportDates,
        array $visitorRestrictedDates,
        array $weekly,
        CarbonImmutable $from,
        CarbonImmutable $to,
        CarbonImmutable $now
    ): array {
        $pdl = $relationship->pdl;
        $classification = $pdl->classification;
        // Today, for the relationship-level message; each day below is
        // checked against its own date (a restriction may start or end later).
        $pdlAvailable = $pdl->isVisitableOn($now);
        // The PDL's dorm schedule if their dorm has one, else their classification's days.
        $classificationRules = FacilityVisitationRule::rulesForPdl($pdl, $rules);

        $days = [];
        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $days[] = $this->dayAvailability(
                $date, $relationship, $classificationRules, $rules, $schedules,
                $occupied, $ownBookings, isset($openReportDates[$date->toDateString()]),
                isset($visitorRestrictedDates[$date->toDateString()]), $weekly,
                $pdl->isVisitableOn($date), $now
            );
        }

        $today = $now->startOfDay();
        // Regular weekly days only; a special visiting day shows in `days`.
        $visitingDays = $classificationRules
            ->reject(fn ($rule) => $rule->isSpecial())
            ->filter(fn ($rule) => $this->ruleInEffect($rule, $today))
            ->pluck('day_of_week')
            ->unique()
            // Monday-first, so the app reads "Friday and Sunday".
            ->sortBy(fn ($day) => (array_search($day, self::DAY_KEYS, true) + 6) % 7)
            ->values()
            ->all();

        return [
            'relationshipId' => (string) $relationship->relationship_id,
            'pdlId' => (string) $pdl->pdl_id,
            'pdlName' => $pdl->full_name,
            'relationshipLabel' => $relationship->relationshipLabel(),
            'classification' => $classification,
            'classificationLabel' => $classification === 'drug_related' ? 'Drug-related' : 'Non-drug-related',
            'visitingDays' => $visitingDays,
            'pdlAvailable' => $pdlAvailable,
            // Left custody: say why (released / transferred / deceased).
            // A restriction keeps the general wording.
            'message' => $pdlAvailable
                ? null
                : ($pdl->custodyMessage()
                    ?? 'Visits with this PDL are not available at this time. Please contact the facility for details.'),
            'days' => $days,
        ];
    }

    private function dayAvailability(
        CarbonImmutable $date,
        VisitorPdlRelationship $relationship,
        Collection $classificationRules,
        Collection $allRules,
        Collection $schedules,
        array $occupied,
        array $ownBookings,
        bool $openReport,
        bool $visitorRestricted,
        array $weekly,
        bool $pdlAvailable,
        CarbonImmutable $now
    ): array {
        $dateString = $date->toDateString();
        $dayKey = self::DAY_KEYS[$date->dayOfWeek];
        $dayRules = $classificationRules->where('day_of_week', $dayKey);
        $effectiveRules = $dayRules->filter(fn ($rule) => $this->ruleInEffect($rule, $date));

        $slots = [];

        if ($effectiveRules->isNotEmpty()) {
            foreach ($effectiveRules as $rule) {
                $slots[] = $this->ruleSlot(
                    $date, $rule, $relationship, $schedules, $occupied, $ownBookings,
                    $openReport, $visitorRestricted, $weekly, $pdlAvailable, $now
                );
            }
            $slots = $this->oneSlotPerStartTime($slots);
        } else {
            // No visiting for this PDL today: still describe the facility's
            // usual windows (from any rule in effect) so the app can show
            // "Not available for your schedule" rather than nothing.
            $reason = $dayRules->isNotEmpty() ? self::REASON_NOT_IN_EFFECT : self::REASON_NOT_ELIGIBLE;
            $windows = $allRules
                ->filter(fn ($rule) => $this->ruleInEffect($rule, $date))
                ->unique(fn ($rule) => $this->hm($rule->time_slot_start).'|'.$this->hm($rule->time_slot_end));

            foreach ($windows as $rule) {
                $slots[] = $this->slotPayload($date, $rule, $relationship, [
                    'available' => false,
                    'reason' => $this->timeReason($date, $rule, $now)
                        ?? ($openReport ? self::REASON_REPORTED_TODAY : $reason),
                    'capacity' => 0,
                    'slotsRemaining' => 0,
                    'ruleId' => null,
                    'scheduleId' => null,
                ]);
            }
        }

        usort($slots, fn ($a, $b) => strcmp($a['startTime'], $b['startTime']));

        return [
            'date' => $dateString,
            'dayOfWeek' => $dayKey,
            'available' => collect($slots)->contains('available', true),
            'wholeDay' => $effectiveRules->isNotEmpty() && count($slots) > 1 ? $this->wholeDay($slots) : null,
            'slots' => $slots,
        ];
    }

    /**
     * A PDL with drug and non-drug cases can have two groups' sessions on one
     * day. Booking picks a slot by start time, so sessions starting at the
     * same time are shown as one: the available one, then the one with more
     * seats left, then the later end, then the lower rule_id. Seats are never
     * pooled — the kept slot's scheduleId is the session that is booked.
     *
     * @param  array<int, array<string, mixed>>  $slots
     * @return array<int, array<string, mixed>>
     */
    private function oneSlotPerStartTime(array $slots): array
    {
        return collect($slots)
            ->sort(fn ($a, $b) => [$b['available'], $b['slotsRemaining'], $b['endTime'], (int) $a['ruleId']]
                <=> [$a['available'], $a['slotsRemaining'], $a['endTime'], (int) $b['ruleId']])
            ->unique('startTime')
            ->values()
            ->all();
    }

    /**
     * All of the day's sessions booked as one visit (POST /api/visit-requests
     * with every startTime). Available only when every session is.
     *
     * @param  array<int, array<string, mixed>>  $slots  the day's slots, sorted by start
     */
    private function wholeDay(array $slots): array
    {
        $blocking = collect($slots)->firstWhere('available', false);

        return [
            'available' => $blocking === null,
            'reason' => $blocking['reason'] ?? null,
            'startTime' => $slots[0]['startTime'],
            'endTime' => $slots[count($slots) - 1]['endTime'],
            'startTimes' => array_column($slots, 'startTime'),
        ];
    }

    private function ruleSlot(
        CarbonImmutable $date,
        FacilityVisitationRule $rule,
        VisitorPdlRelationship $relationship,
        Collection $schedules,
        array $occupied,
        array $ownBookings,
        bool $openReport,
        bool $visitorRestricted,
        array $weekly,
        bool $pdlAvailable,
        CarbonImmutable $now
    ): array {
        $schedule = $schedules->get($this->scheduleKey($date->toDateString(), $rule->time_slot_start, $rule->rule_id));

        // Only a session the Record Officer created has seats to offer.
        $capacity = (int) ($schedule?->max_capacity ?? 0);
        $taken = $schedule
            ? max((int) $schedule->slots_taken, $occupied[$schedule->schedule_id] ?? 0)
            : 0;
        $remaining = max($capacity - $taken, 0);

        $reason = $this->timeReason($date, $rule, $now);
        if (! $reason && $openReport) {
            $reason = self::REASON_REPORTED_TODAY;
        }
        if (! $reason && ! $schedule) {
            $reason = self::REASON_NOT_PUBLISHED;
        }
        if (! $reason && ! $pdlAvailable) {
            $reason = self::REASON_PDL_UNAVAILABLE;
        }
        if (! $reason && $schedule?->status === 'closed') {
            $reason = self::REASON_CLOSED;
        }
        if (! $reason && isset($ownBookings[$relationship->pdl_id.'|'.$date->toDateString()])) {
            $reason = self::REASON_ALREADY_SCHEDULED;
        }
        if (! $reason && isset($ownBookings[$date->toDateString()])) {
            $reason = self::REASON_DAILY_LIMIT;
        }
        if (! $reason && ($schedule?->status === 'full' || $remaining <= 0)) {
            $reason = self::REASON_FULL;
        }
        if (! $reason && ($weekly['counts'][$this->weekStart($date)] ?? 0) >= $weekly['limit']) {
            $reason = self::REASON_WEEKLY_LIMIT;
        }
        if (! $reason && $visitorRestricted) {
            $reason = self::REASON_VISITOR_RESTRICTED;
        }

        return $this->slotPayload($date, $rule, $relationship, [
            'available' => $reason === null,
            'reason' => $reason,
            'capacity' => $capacity,
            'slotsRemaining' => $reason === self::REASON_CLOSED ? 0 : $remaining,
            'ruleId' => (string) $rule->rule_id,
            'scheduleId' => $schedule ? (string) $schedule->schedule_id : null,
        ]);
    }

    private function slotPayload(
        CarbonImmutable $date,
        FacilityVisitationRule $rule,
        VisitorPdlRelationship $relationship,
        array $state
    ): array {
        $start = $this->hm($rule->time_slot_start);
        $end = $this->hm($rule->time_slot_end);

        return [
            'slotKey' => $date->toDateString().'|'.$start,
            'date' => $date->toDateString(),
            'period' => (int) substr($start, 0, 2) < 12 ? 'morning' : 'afternoon',
            'startTime' => $start,
            'endTime' => $end,
            'available' => $state['available'],
            'reason' => $state['reason'],
            'capacity' => $state['capacity'],
            'slotsRemaining' => $state['slotsRemaining'],
            'relationshipId' => (string) $relationship->relationship_id,
            'ruleId' => $state['ruleId'],
            'scheduleId' => $state['scheduleId'],
        ];
    }

    /** `past` for an earlier date, `ended` once today's slot end time has passed. */
    private function timeReason(CarbonImmutable $date, FacilityVisitationRule $rule, CarbonImmutable $now): ?string
    {
        $today = $now->toDateString();
        $dateString = $date->toDateString();

        if ($dateString < $today) {
            return self::REASON_PAST;
        }

        if ($dateString === $today && $this->sessionHasEnded($dateString, $rule->time_slot_end, $now)) {
            return self::REASON_ENDED;
        }

        return null;
    }

    /**
     * Whether a session on $date (Y-m-d) ending at $endTime has ended: from
     * its end time on, in the facility timezone. The one end-of-session
     * rule — the calendar's `ended`, Manage Visitor Slots edits and staff
     * assignment all use it.
     */
    public function sessionHasEnded(string $date, $endTime, ?CarbonImmutable $now = null): bool
    {
        $end = CarbonImmutable::parse($date.' '.$this->hm($endTime), $this->timezone());

        return ($now ?? $this->now())->gte($end);
    }

    private function ruleInEffect(FacilityVisitationRule $rule, CarbonImmutable $date): bool
    {
        $day = $date->toDateString();

        if ($rule->effective_from && $day < $rule->effective_from->toDateString()) {
            return false;
        }

        if ($rule->effective_to && $day > $rule->effective_to->toDateString()) {
            return false;
        }

        return true;
    }

    /** @return Collection<string, VisitSchedule> keyed by date|HH:MM|rule_id */
    private function schedulesInRange(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return VisitSchedule::whereDate('schedule_date', '>=', $from->toDateString())
            ->whereDate('schedule_date', '<=', $to->toDateString())
            ->get()
            ->keyBy(fn (VisitSchedule $s) => $this->scheduleKey(
                $s->schedule_date->toDateString(), $s->time_slot_start, $s->rule_id
            ));
    }

    /**
     * Also used by VisitSlotService (Manage Visitor Slots) for the booked count.
     *
     * @param  Collection<int, VisitSchedule>  $schedules
     * @return array<int, int> schedule_id => visit sessions that still hold a seat
     */
    public function occupiedBySchedule(Collection $schedules): array
    {
        if ($schedules->isEmpty()) {
            return [];
        }

        return VisitSession::query()
            ->join('visit_requests', 'visit_requests.visit_request_id', '=', 'visit_sessions.visit_request_id')
            ->whereIn('visit_sessions.schedule_id', $schedules->pluck('schedule_id'))
            ->whereIn('visit_requests.status', VisitAssignmentService::CAPACITY_STATUSES)
            ->selectRaw('visit_sessions.schedule_id as schedule_id, COUNT(*) as aggregate')
            ->groupBy('visit_sessions.schedule_id')
            ->toBase()
            ->pluck('aggregate', 'schedule_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * A visitor holds at most one active visit per day, with one PDL; its
     * sessions are chosen when it is requested.
     *
     * @return array<string, true> two kinds of key: "pdl_id|Y-m-d" (a visit with
     *                             that PDL that day) and "Y-m-d" (a visit with any PDL that day)
     */
    private function visitorBookings(VisitorProfile $visitor, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $bookings = [];
        VisitRequest::query()
            ->join('visit_schedules', 'visit_schedules.schedule_id', '=', 'visit_requests.schedule_id')
            ->where('visit_requests.visitor_id', $visitor->visitor_id)
            ->whereIn('visit_requests.status', VisitAssignmentService::CAPACITY_STATUSES)
            ->whereDate('visit_schedules.schedule_date', '>=', $from->toDateString())
            ->whereDate('visit_schedules.schedule_date', '<=', $to->toDateString())
            ->toBase()
            ->get(['visit_requests.pdl_id', 'visit_schedules.schedule_date'])
            ->each(function ($v) use (&$bookings) {
                $day = substr((string) $v->schedule_date, 0, 10);
                $bookings[$v->pdl_id.'|'.$day] = true;
                $bookings[$day] = true;
            });

        return $bookings;
    }

    private function scheduleKey(string $date, $start, $ruleId): string
    {
        return $date.'|'.$this->hm($start).'|'.$ruleId;
    }

    /** "09:00:00" -> "09:00" */
    private function hm($time): string
    {
        return substr((string) $time, 0, 5);
    }
}
