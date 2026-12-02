<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pdl;
use App\Models\VisitCheckin;
use App\Models\VisitorProfile;
use App\Models\VisitRequest;
use App\Models\VisitSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Module 1.7 Audit Trail and Basic Reporting — analytics dashboard.
 * Now reads the real tables (same ones the Records Officer module writes
 * to) instead of hardcoded sample numbers.
 */
class DashboardController extends Controller
{
    /**
     * GET admin/ — the Warden's home page.
     *
     * How it works: every block on the page is worked out here as a plain
     * array and passed to the view, which only displays them:
     *  - $stats            the three number cards at the top
     *  - $todaysVisits     the list opened by the "Today's Scheduled Visits" card
     *  - $peakHours        the bar chart of the busiest slots in the chosen month
     *  - $visitsTrend      check-ins per day for the last 7 days (line chart)
     *  - $mostVisitedPdls  top 5 PDLs by number of visits (bar chart)
     *  - $mostCaseOffenses top 5 offenses among PDLs in custody, with each PDL's name and dorm
     *  - $leastVisitedPdls PDLs in custody who have had no visits at all
     */
    public function index(Request $request): View
    {
        // Analytics month for Peak Hours ONLY (the Most / Least Visited lists
        // are not filtered: they cover each PDL's whole stay). Defaults to the PREVIOUS month (a finished month gives complete
        // numbers; the current one is still filling up). ?month=YYYY-MM picks
        // any of the last 12 months, including the current one.
        $thisMonth = now()->startOfMonth();
        // Build the month dropdown: "2026-12" => "December 2026", going back 12 months.
        $monthOptions = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $thisMonth->copy()->subMonths($i);
            $monthOptions[$m->format('Y-m')] = $m->format('F Y');
        }
        $requested = $request->query('month');
        $defaultMonth = $thisMonth->copy()->subMonth()->format('Y-m');
        // Only accept a month that is in the dropdown; anything else (typos,
        // tampered URLs) falls back to the default month.
        $selectedMonth = is_string($requested) && isset($monthOptions[$requested]) ? $requested : $defaultMonth;
        // First and last moment of the chosen month, used to filter the chart.
        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01')->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $monthLabel = $monthStart->format('F Y');

        // The three cards at the top. Each card has a big number ('value'),
        // a small line under it ('hint'), a colour ('accent'), an icon, and
        // a link ('href') to the page that lists the records it counts.
        $stats = [
            [
                // In custody now; released/transferred/deceased are subtracted.
                'label' => 'PDLs in Custody',
                'value' => (string) Pdl::where('custody_status', 'active')->count(),
                'hint' => Pdl::where('custody_status', 'released')->count() . ' released · '
                    . Pdl::where('custody_status', 'transferred')->count() . ' transferred',
                'accent' => 'info', 'icon' => 'identification',
                'href' => route('admin.pdls.index', ['filter' => 'active']),
            ],
            [
                // Visitors whose accounts the Records Officer has approved.
                'label' => 'Verified Visitors',
                'value' => (string) VisitorProfile::where('verification_status', 'verified')->count(),
                'hint' => VisitorProfile::where('verification_status', 'pending')->count() . ' pending verification',
                'accent' => 'success', 'icon' => 'check-circle',
                'href' => route('admin.visitors.index', ['filter' => 'verified']),
            ],
            [
                // Visit requests whose schedule slot falls on today's date.
                'label' => "Today's Scheduled Visits",
                'value' => (string) VisitRequest::whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', today()))->count(),
                'hint' => VisitRequest::where('status', 'pending_confirmation')
                    ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', today()))
                    ->count() . ' awaiting confirmation',
                'accent' => 'warning', 'icon' => 'calendar',
                // Opens the "Today's Scheduled Visits" list on this page (see the dashboard view).
                'href' => '#todays-visits',
            ],
        ];

        // The visits behind the "Today's Scheduled Visits" card, earliest time slot first.
        $todaysVisits = VisitRequest::query()
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', today()))
            ->with(['visitor', 'pdl', 'schedule'])
            ->get()
            // Sorted in PHP by the slot's start time ("09:00" before "13:00").
            ->sortBy(fn ($v) => $v->schedule?->time_slot_start)
            // substr(..., 0, 5) cuts "09:00:00" down to "09:00".
            ->map(fn ($v) => [
                'visitor_id' => $v->visitor_id,
                'visitor' => $v->visitor?->listName() ?? 'Unknown',
                'pdl' => $v->pdl?->listName() ?? '—',
                'pdl_number' => $v->pdl?->pdl_number,
                'time' => $v->schedule
                    ? substr($v->schedule->time_slot_start, 0, 5) . '–' . substr($v->schedule->time_slot_end, 0, 5)
                    : '—',
                'status' => $v->status,
            ])
            ->values()
            ->all();

        // The five busiest visiting slots of the chosen month. Every bar is
        // one slot: its height is the share of that slot's capacity that was
        // booked (slots_taken ÷ max_capacity); the tooltip adds the real counts.
        $peakHours = VisitSchedule::query()
            // Only slots that were actually in use (not closed/cancelled ones).
            ->whereIn('status', ['open', 'full'])
            ->whereBetween('schedule_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            // Skip zero-capacity slots so the division below never divides by 0.
            ->where('max_capacity', '>', 0)
            // Fullest slot first; ties go to the slot with more bookings,
            // then the earlier date and time.
            ->orderByRaw('slots_taken / max_capacity desc')
            ->orderByDesc('slots_taken')
            ->orderBy('schedule_date')
            ->orderBy('time_slot_start')
            ->take(5)
            ->get()
            ->map(fn ($s) => [
                // x-axis label, as the chart always had it: "Thu 09:00–11:30".
                'label' => ucfirst($s->schedule_date->format('D')) . ' ' . substr($s->time_slot_start, 0, 5) . '–' . substr($s->time_slot_end, 0, 5),
                'date' => $s->schedule_date->format('D, M j, Y'),
                'day' => $s->schedule_date->format('D, M j'),
                'time' => substr($s->time_slot_start, 0, 5) . '–' . substr($s->time_slot_end, 0, 5),
                'taken' => (int) $s->slots_taken,
                'capacity' => (int) $s->max_capacity,
                // Bar height: percent of the slot that was booked (0–100).
                'value' => (int) round(($s->slots_taken / $s->max_capacity) * 100),
            ])
            ->all();

        // Visits trend: one point per day for the last 7 days (6 days ago up
        // to today). Each value is the number of gate check-ins on that day.
        $visitsTrend = ['labels' => [], 'values' => []];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->copy()->subDays($i);
            $visitsTrend['labels'][] = $day->format('M j');
            $visitsTrend['values'][] = VisitCheckin::whereDate('check_in_time', $day->toDateString())->count();
        }

        // Most visited PDLs: count visit requests per PDL, most visits first.
        // A visit counts once it has been assigned a schedule (assigned_at
        // is set). Only the top 5 are charted; the card's "View all" link
        // opens the full list (admin.pdls.visits). Note: despite the name
        // 'visits_this_month', this counts ALL of the PDL's visits, not
        // just the selected month's.
        $mostVisitedPdls = VisitRequest::query()
            ->whereNotNull('assigned_at')
            ->selectRaw('pdl_id, count(*) as visits_this_month')
            ->groupBy('pdl_id')
            ->orderByDesc('visits_this_month')
            ->orderBy('pdl_id')
            ->take(5)
            ->with('pdl')
            ->get()
            // Drop rows whose PDL record no longer exists.
            ->filter(fn ($row) => $row->pdl !== null)
            ->map(fn ($row) => [
                'id' => $row->pdl->pdl_id,
                'pdl_number' => $row->pdl->pdl_number,
                'full_name' => $row->pdl->full_name,
                'list_name' => $row->pdl->listName(),
                'photo' => PdlController::photoUrl($row->pdl),
                'url' => route('admin.pdls.show', $row->pdl->pdl_id),
                'visits_this_month' => (int) $row->visits_this_month,
            ])
            ->values()
            ->all();

        // The other end of the same measure: PDLs in active custody who have
        // NEVER had a visit during their stay, so staff can see who is not
        // receiving visitors. The whole list is returned (up to 200); the card
        // scrolls instead of cutting it off.
        $leastVisitedPdls = Pdl::query()
            ->where('custody_status', 'active')
            // "Has no visit request that was ever assigned a schedule".
            ->whereDoesntHave('visitRequests', fn ($q) => $q->whereNotNull('assigned_at'))
            ->orderBy('pdl_number')
            ->take(200)
            ->get()
            ->map(fn ($pdl) => [
                'id' => $pdl->pdl_id,
                'pdl_number' => $pdl->pdl_number,
                'full_name' => $pdl->full_name,
                'list_name' => $pdl->listName(),
                'photo' => PdlController::photoUrl($pdl),
            ])
            ->all();

        // Top 5 offenses (cases) among PDLs in custody, by number of cases
        // of any status. Each offense lists the PDLs charged with it and the
        // dorm each is held in. A listed offense groups by its code; a typed-in
        // ("Other") offense groups by its text, ignoring case and spacing.
        // Ties go to the offense name, A to Z.
        $mostCaseOffenses = \App\Models\PdlLegalRecord::query()
            ->whereHas('pdl', fn ($q) => $q->where('custody_status', 'active'))
            ->with('pdl')
            ->get()
            ->groupBy(function ($record) {
                $label = \App\Support\Offenses::label($record->offense_code);

                return $label ?? mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $record->offense))) ?: 'unspecified';
            })
            ->map(function ($records) {
                $first = $records->first();
                $offense = \App\Support\Offenses::label($first->offense_code)
                    ?? (trim((string) $first->offense) ?: 'Unspecified offense');

                return [
                    'offense' => $offense,
                    'cases' => $records->count(),
                    'pdls' => $records->groupBy('pdl_id')
                        ->map(fn ($own) => [
                            'pdl_number' => $own->first()->pdl->pdl_number,
                            'list_name' => $own->first()->pdl->listName(),
                            'dorm' => $own->first()->pdl->cell_block ?: 'No dorm assigned',
                            'cases' => $own->count(),
                        ])
                        ->sortBy('list_name')
                        ->values()
                        ->all(),
                ];
            })
            ->sortBy([['cases', 'desc'], ['offense', 'asc']])
            ->take(5)
            ->values()
            ->all();

        // compact() turns each variable name into a key the view can use,
        // e.g. 'stats' => $stats.
        return view('admin.dashboard.index', compact(
            'stats',
            'todaysVisits',
            'peakHours',
            'visitsTrend',
            'mostVisitedPdls',
            'mostCaseOffenses',
            'leastVisitedPdls',
            'monthOptions',
            'selectedMonth',
            'monthLabel',
            'defaultMonth'
        ));
    }
}
