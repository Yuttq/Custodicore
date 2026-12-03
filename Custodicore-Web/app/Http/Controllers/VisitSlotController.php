can<?php

namespace App\Http\Controllers;

use App\Models\FacilityVisitationRule;
use App\Models\VisitSchedule;
use App\Models\VisitSession;
use App\Services\ScheduleAvailabilityService;
use App\Services\VisitAssignmentService;
use App\Services\VisitSlotService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Record Officer — Manage Visitor Slots: create dated visiting sessions, set
 * their capacity, open/close them to new bookings, and see their bookings.
 * Visitors can only book sessions created here. The rules live in
 * VisitSlotService; this controller only validates input shape.
 */
class VisitSlotController extends Controller
{
    /** Visit statuses as staff read them on the bookings list. */
    public const STATUS_LABELS = [
        'assigned' => 'Awaiting review',
        'pending_confirmation' => 'Awaiting visitor confirmation',
        'confirmed' => 'Confirmed',
        'completed' => 'Completed',
        'no_show' => 'No-show',
        'declined' => 'Declined by visitor',
        'cancelled' => 'Cancelled',
    ];

    private const DAY_ORDER = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function __construct(
        private VisitSlotService $slots,
        private ScheduleAvailabilityService $availability
    ) {
    }

    public function index(Request $request): View
    {
        $today = $this->availability->now()->toDateString();
        $from = $this->dateFilter($request->query('from')) ?? $today;
        $to = $this->dateFilter($request->query('to'));
        $groups = self::groups();
        $classification = array_key_exists((string) $request->query('classification'), $groups)
            ? $request->query('classification') : '';
        $status = in_array($request->query('status'), ['open', 'full', 'closed'], true)
            ? $request->query('status') : '';

        $schedules = VisitSchedule::query()
            ->with('rule')
            ->whereDate('schedule_date', '>=', $from)
            ->when($to, fn ($q) => $q->whereDate('schedule_date', '<=', $to))
            ->when($classification, fn ($q) => $q->whereHas('rule', fn ($r) => $r->forGroup($classification)))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('schedule_date')
            ->orderBy('time_slot_start')
            ->get();

        $summaries = $this->slots->summaries($schedules);
        $editable = $schedules->mapWithKeys(fn (VisitSchedule $s) => [$s->schedule_id => $this->slots->isEditable($s)])->all();

        $stats = [
            'sessions' => $schedules->count(),
            'capacity' => array_sum(array_column($summaries, 'capacity')),
            'booked' => array_sum(array_column($summaries, 'booked')),
            'remaining' => array_sum(array_column($summaries, 'remaining')),
        ];

        $rules = FacilityVisitationRule::query()
            ->regular()
            ->get()
            ->sortBy(fn (FacilityVisitationRule $r) => [
                $r->cell_block_id ? 1 : 0,
                $groups[$r->groupKey()] ?? $r->groupKey(),
                array_search($r->day_of_week, self::DAY_ORDER, true),
                (string) $r->time_slot_start,
            ])
            ->values();

        $filters = compact('from', 'to', 'classification', 'status');

        // Weekly sessions in the next week with no published session (the sidebar "!").
        $unpublished = app(\App\Services\NavBadges::class)->unpublishedSessions();

        return view('visitor-slots.index', compact('schedules', 'summaries', 'editable', 'stats', 'rules', 'filters', 'today', 'groups', 'unpublished'));
    }

    /**
     * Rule groups a session can belong to: the two PDL classifications, plus
     * every dorm that has its own visiting schedule ("dorm:{id}" => name).
     *
     * @return array<string, string>
     */
    public static function groups(): array
    {
        $dorms = FacilityVisitationRule::query()
            ->whereNotNull('facility_visitation_rules.cell_block_id')
            ->join('cell_blocks', 'cell_blocks.cell_block_id', '=', 'facility_visitation_rules.cell_block_id')
            ->orderBy('cell_blocks.name')
            ->pluck('cell_blocks.name', 'facility_visitation_rules.cell_block_id')
            ->mapWithKeys(fn ($name, $id) => ['dorm:' . $id => $name])
            ->all();

        return ['drug_related' => 'Drug-related', 'non_drug_related' => 'Non-drug-related'] + $dorms;
    }

    public function show(VisitSchedule $visitSchedule): View
    {
        $visitSchedule->load('rule');
        $summary = $this->slots->summaries(collect([$visitSchedule]))[$visitSchedule->schedule_id];
        $editable = $this->slots->isEditable($visitSchedule);

        $bookings = VisitSession::query()
            ->where('schedule_id', $visitSchedule->schedule_id)
            ->with(['visitRequest.visitor', 'visitRequest.pdl', 'visitRequest.sessionSchedules'])
            ->get()
            ->pluck('visitRequest')
            ->filter()
            ->sortBy(fn ($visit) => [
                in_array($visit->status, VisitAssignmentService::CAPACITY_STATUSES, true) ? 0 : 1,
                $visit->visit_request_id,
            ])
            ->values();

        return view('visitor-slots.show', [
            'schedule' => $visitSchedule,
            'summary' => $summary,
            'editable' => $editable,
            'bookings' => $bookings,
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            // A classification, or "dorm:{id}" for a dorm with its own visiting schedule.
            'pdl_classification' => ['required', Rule::in(array_keys(self::groups()))],
            'session' => ['required', Rule::in([...VisitSlotService::SESSIONS, VisitSlotService::WHOLE_DAY])],
            'max_capacity' => $this->capacityRules(),
            'is_open' => ['nullable', 'boolean'],
        ], $this->messages());

        $date = CarbonImmutable::createFromFormat('Y-m-d', $validated['schedule_date'], $this->availability->timezone())->startOfDay();

        // Whole day: morning + afternoon together, then back to that day's list.
        if ($validated['session'] === VisitSlotService::WHOLE_DAY) {
            try {
                $created = $this->slots->createWholeDay($validated['pdl_classification'], $date, (int) $validated['max_capacity'], $request->boolean('is_open'));
            } catch (ValidationException $e) {
                return back()->withErrors($e->errors())->withInput();
            }

            $names = collect($created)->map(fn ($s) => VisitSlotService::sessionOf($s->time_slot_start))->join(' and ');

            return redirect()
                ->route('visitor-slots.index', ['from' => $date->toDateString(), 'to' => $date->toDateString()])
                ->with('success', ucfirst($names) . " sessions created for {$date->format('D, M j, Y')} with {$validated['max_capacity']} slots each."
                    . (count($created) === 1 ? ' The other session already existed or has ended.' : ''));
        }

        try {
            $schedule = $this->slots->create(
                $validated['pdl_classification'],
                CarbonImmutable::createFromFormat('Y-m-d', $validated['schedule_date'], $this->availability->timezone())->startOfDay(),
                $validated['session'],
                (int) $validated['max_capacity'],
                $request->boolean('is_open')
            );
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('visitor-slots.show', $schedule->schedule_id)
            ->with('success', "Visiting session created with {$schedule->max_capacity} slots.");
    }

    /**
     * Special visiting day: morning + afternoon sessions for one
     * classification on a date outside its regular visiting days.
     */
    public function storeSpecial(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'special_date' => ['required', 'date_format:Y-m-d'],
            'special_classification' => ['required', Rule::in(['drug_related', 'non_drug_related'])],
            'special_capacity' => $this->capacityRules(),
            'special_reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'special_date.required' => 'Choose the special visiting date.',
            'special_date.date_format' => 'Enter the visiting date as YYYY-MM-DD.',
            'special_capacity.required' => 'Enter the number of visitor slots.',
            'special_capacity.min' => 'Capacity must be at least :min.',
            'special_capacity.max' => 'Capacity cannot be more than :max.',
            'special_reason.required' => 'Give the reason for this special visiting day.',
            'special_reason.min' => 'The reason must be at least :min characters.',
        ]);

        $date = CarbonImmutable::createFromFormat('Y-m-d', $validated['special_date'], $this->availability->timezone())->startOfDay();

        try {
            $created = $this->slots->createSpecialDay(
                $validated['special_classification'],
                $date,
                (int) $validated['special_capacity'],
                trim($validated['special_reason'])
            );
        } catch (ValidationException $e) {
            // Keyed to this form's fields so the special-day modal reopens with the error.
            $errors = collect($e->errors())->mapWithKeys(fn ($messages, $field) => [
                match ($field) {
                    'max_capacity' => 'special_capacity',
                    default => 'special_date',
                } => $messages,
            ])->all();

            return back()->withErrors($errors)->withInput();
        }

        $names = collect($created)->map(fn ($s) => VisitSlotService::sessionOf($s->time_slot_start))->join(' and ');

        return redirect()
            ->route('visitor-slots.index', ['from' => $date->toDateString(), 'to' => $date->toDateString()])
            ->with('success', "Special visiting day opened for {$date->format('D, M j, Y')}: {$names} sessions with {$validated['special_capacity']} slots each.");
    }

    public function update(Request $request, VisitSchedule $visitSchedule): RedirectResponse
    {
        $validated = $request->validate([
            'max_capacity' => $this->capacityRules(),
            'is_open' => ['nullable', 'boolean'],
        ], $this->messages());

        try {
            $schedule = $this->slots->update($visitSchedule, (int) $validated['max_capacity'], $request->boolean('is_open'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()
            ->route('visitor-slots.show', $schedule->schedule_id)
            ->with('success', "Session updated: capacity {$schedule->max_capacity}, "
                .($schedule->status === 'closed' ? 'closed to new bookings.' : 'open to bookings'.($schedule->status === 'full' ? ' (currently full).' : '.')));
    }

    public function updateStatus(Request $request, VisitSchedule $visitSchedule): RedirectResponse
    {
        $validated = $request->validate([
            'is_open' => ['required', 'boolean'],
        ]);

        try {
            $schedule = $this->slots->setOpen($visitSchedule, (bool) $validated['is_open']);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $schedule->status === 'closed'
            ? 'Session closed. Existing bookings are kept; no new bookings will be accepted.'
            : 'Session reopened to new bookings.');
    }

    private function capacityRules(): array
    {
        return ['required', 'integer', 'min:'.VisitSlotService::MIN_CAPACITY, 'max:'.VisitSlotService::MAX_CAPACITY];
    }

    private function messages(): array
    {
        return [
            'max_capacity.required' => 'Enter the number of visitor slots.',
            'max_capacity.integer' => 'Capacity must be a whole number.',
            'max_capacity.min' => 'Capacity must be at least :min. To stop new bookings, close the session instead.',
            'max_capacity.max' => 'Capacity cannot be more than :max.',
            'schedule_date.date_format' => 'Enter the visiting date as YYYY-MM-DD.',
        ];
    }

    private function dateFilter(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value)->format('Y-m-d') === $value ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
