{{--
    Admin dashboard (home page). Data comes from Admin\DashboardController::index():
      $stats            — the three number cards at the top
      $todaysVisits     — today's visits, shown in a popup when that card is clicked
      $visitsTrend      — check-ins per day for the last 7 days (line chart)
      $peakHours        — the 5 fullest slots of the chosen month (bar chart)
      $monthOptions / $selectedMonth / $monthLabel / $defaultMonth — the month dropdown
      $mostVisitedPdls  — top 5 visited PDLs (horizontal bar chart; "View all" lists the rest)
      $mostCaseOffenses — top 5 offenses among PDLs in custody, each with its PDLs' names and dorms (horizontal bar chart)
      $leastVisitedPdls — PDLs in custody with no visits (list)

    How it works: the page is drawn on the server with the data above. The two
    charts are drawn in the browser by Chart.js (script at the bottom of
    this file), using the same data passed in as JSON. Changing the
    month reloads the page with ?month=YYYY-MM.
--}}
@extends('layouts.admin')

@section('title', 'Dashboard')

@section('content')
    <div class="grid grid-cols-1 gap-md sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($stats as $stat)
            @include('admin.partials.stat-card', $stat)
        @endforeach
    </div>

    {{-- "Today's Scheduled Visits" card opens this list. --}}
    <dialog id="todays-visits" class="cc-modal">
        <div class="mb-md flex items-center justify-between">
            <div>
                <p class="text-card-title">Today's Scheduled Visits</p>
                <p class="text-metadata text-text-secondary">{{ now()->format('l, F j, Y') }} · {{ count($todaysVisits) }} {{ count($todaysVisits) === 1 ? 'visit' : 'visits' }} · times in 24-hour format</p>
            </div>
            <button type="button" class="cc-modal-close" onclick="document.getElementById('todays-visits').close()">Close</button>
        </div>

        <div class="max-h-[60vh] overflow-y-auto">
            <table class="w-full text-left text-body">
                <thead>
                    <tr class="border-b border-border text-section-label text-text-secondary">
                        <th class="py-sm pr-md">Time</th>
                        <th class="py-sm pr-md">Visitor</th>
                        <th class="py-sm pr-md">PDL</th>
                        <th class="py-sm pr-md">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($todaysVisits as $visit)
                        <tr>
                            <td class="py-sm pr-md text-text-secondary">{{ $visit['time'] }}</td>
                            <td class="py-sm pr-md">
                                @if ($visit['visitor_id'])
                                    <a href="{{ route('admin.visitors.show', $visit['visitor_id']) }}" class="font-semibold hover:underline">{{ $visit['visitor'] }}</a>
                                @else
                                    <span class="font-semibold">{{ $visit['visitor'] }}</span>
                                @endif
                            </td>
                            <td class="py-sm pr-md">
                                {{ $visit['pdl'] }}
                                @if ($visit['pdl_number'])
                                    <span class="block text-metadata text-text-secondary">{{ $visit['pdl_number'] }}</span>
                                @endif
                            </td>
                            <td class="py-sm pr-md">@include('admin.partials.status-chip', ['status' => $visit['status']])</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="py-lg text-center text-text-secondary">No visits are scheduled for today.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </dialog>
    {{-- The "Today's Scheduled Visits" card links to #todays-visits. Instead of
         jumping to that anchor, open the popup above. --}}
    <script>
        (function () {
            var card = document.querySelector('a[href="#todays-visits"]');
            var dialog = document.getElementById('todays-visits');
            if (card && dialog) {
                card.addEventListener('click', function (e) { e.preventDefault(); dialog.showModal(); });
            }
        })();
    </script>

    <div class="grid grid-cols-1 gap-lg xl:grid-cols-3">
        {{-- Left: weekly trend and peak hours share one column width; Most / Least Visited sit beside them. --}}
        <div class="space-y-lg xl:col-span-2">
            <div class="cc-card">
                <p class="text-card-title">Visits This Week</p>
                <p class="text-metadata text-text-secondary">Daily visit volume, last 7 days</p>
                <div class="mt-md h-64">
                    <canvas id="visitsTrendChart"></canvas>
                </div>
            </div>

            <div class="cc-card">
                <div class="flex flex-wrap items-start justify-between gap-sm">
                    <div>
                        <p class="text-card-title">Peak Hours & Crowd Management</p>
                        <p class="text-metadata text-text-secondary">Top 5 busiest visiting slots in {{ $monthLabel }}</p>
                    </div>
                    {{-- This month filter applies to Peak Hours only. --}}
                    <form method="GET" action="{{ route('admin.dashboard') }}">
                        <label class="flex flex-col text-metadata text-text-secondary">
                            Month
                            <select name="month" onchange="this.form.submit()"
                                    class="h-[38px] rounded-button border border-border bg-white px-sm text-body text-text-primary">
                                @foreach ($monthOptions as $value => $label)
                                    <option value="{{ $value }}" @selected($value === $selectedMonth)>{{ $label }}@if ($value === $defaultMonth) (previous month)@endif</option>
                                @endforeach
                            </select>
                        </label>
                        <noscript><button type="submit" class="cc-btn-secondary mt-xs">Show</button></noscript>
                    </form>
                </div>

                {{-- The chart is always drawn, even when the month has no slots yet. --}}
                <div class="mt-md h-64">
                    <canvas id="peakHoursChart"></canvas>
                </div>
            </div>

            <div class="cc-card">
                <p class="text-card-title">Most Common Offenses</p>
                <p class="text-metadata text-text-secondary">Top 5 offenses (cases) among PDLs in custody, with the names of the PDLs and their dorm · hover a bar for the full list</p>
                {{-- One bar per offense, most cases first. The case count and the PDLs (name and dorm) are written on each bar. --}}
                <div class="mt-md h-80">
                    <canvas id="mostCasesChart" aria-label="Bar chart of the 5 most common offenses, with the PDLs' names and dorms"></canvas>
                </div>
            </div>
        </div>

        <div class="space-y-lg">
            <div class="cc-card">
                {{-- The heading opens the full list (every visited PDL, most visits first). --}}
                <a href="{{ route('admin.pdls.visits', ['order' => 'most']) }}" class="cc-dash-card-head" title="See every PDL who has received visits">
                    <span>
                        <span class="text-card-title" style="display:block;">Most Visited PDLs</span>
                        <span class="text-metadata text-text-secondary">Top 5 by total visits · View all for the rest</span>
                    </span>
                    <span class="cc-dash-viewall">View all &rsaquo;</span>
                </a>

                {{-- List of the top 5 visited PDLs (most visits first). The other
                     visited PDLs are on the "View all" page linked above. Clicking
                     a row opens that PDL's profile. --}}
                @if (count($mostVisitedPdls) > 0)
                    <ul class="mt-md space-y-sm">
                        @foreach (array_slice($mostVisitedPdls, 0, 5) as $pdl)
                            <li class="border-b border-border pb-sm last:border-0 last:pb-0">
                              <a href="{{ $pdl['url'] }}" title="Open {{ $pdl['list_name'] }}'s profile"
                                 class="cc-dash-pdl-link flex items-center justify-between gap-sm rounded-sm">
                                <div class="flex items-center gap-sm">
                                    @include('admin.partials.avatar', ['name' => $pdl['list_name'], 'photo' => $pdl['photo'] ?? null, 'size' => 'h-9 w-9'])
                                    <div>
                                        <p class="text-body font-semibold leading-tight">{{ $pdl['list_name'] }}</p>
                                        <p class="text-metadata text-text-secondary">{{ $pdl['pdl_number'] }}</p>
                                    </div>
                                </div>
                                <span class="flex items-center gap-xs">
                                    <span class="rounded-chip bg-[#DBEAFE] px-[10px] py-[3px] text-body font-semibold text-[#0F3D7A]">{{ $pdl['visits_this_month'] }}</span>
                                    <span aria-hidden="true" class="text-text-secondary">&rsaquo;</span>
                                </span>
                              </a>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-md text-metadata text-text-secondary">No visits recorded yet.</p>
                @endif
            </div>

            <div class="cc-card">
                {{-- The heading opens the full list (every PDL with zero visits). --}}
                <a href="{{ route('admin.pdls.visits', ['order' => 'least']) }}" class="cc-dash-card-head" title="See every PDL who has not received a visit">
                    <span>
                        <span class="text-card-title" style="display:block;">No Visits Yet</span>
                        <span class="text-metadata text-text-secondary">
                            PDLs in custody who have not received any visit
                            <span class="cc-chip cc-chip-neutral ml-xs">{{ count($leastVisitedPdls) }}</span>
                        </span>
                    </span>
                    <span class="cc-dash-viewall">View all &rsaquo;</span>
                </a>

                {{-- Shows the first 5; "View all" above opens the full list. --}}
                <ul class="mt-md space-y-sm">
                    @forelse (array_slice($leastVisitedPdls, 0, 5) as $pdl)
                        <li class="border-b border-border pb-sm last:border-0 last:pb-0">
                          <a href="{{ route('admin.pdls.show', $pdl['id']) }}" title="Open {{ $pdl['full_name'] }}'s profile"
                             class="cc-dash-pdl-link flex items-center justify-between gap-sm rounded-sm">
                            <div class="flex items-center gap-sm">
                                @include('admin.partials.avatar', ['name' => $pdl['full_name'], 'photo' => $pdl['photo'] ?? null, 'size' => 'h-9 w-9'])
                                <div>
                                    <p class="text-body font-semibold leading-tight">{{ $pdl['list_name'] }}</p>
                                    <p class="text-metadata text-text-secondary">
                                        {{ $pdl['pdl_number'] }} · No visit on record
                                    </p>
                                </div>
                            </div>
                            <span class="flex items-center gap-xs">
                                <span class="rounded-chip bg-[#FEF3C7] px-[10px] py-[3px] text-body font-semibold text-[#B45309]">0</span>
                                <span aria-hidden="true" class="text-text-secondary">&rsaquo;</span>
                            </span>
                          </a>
                        </li>
                    @empty
                        <li class="text-metadata text-text-secondary">Every PDL in custody has had at least one visit.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
    <style>
        .cc-dash-card-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; color: inherit; text-decoration: none; padding: 6px 8px; margin: -6px -8px; border-radius: 8px; transition: background-color .15s; }
        .cc-dash-card-head:hover, .cc-dash-card-head:focus-visible { background-color: rgba(15, 61, 122, .06); }
        .cc-dash-card-head:hover .text-card-title { color: #0F3D7A; text-decoration: underline; }
        .cc-dash-viewall { flex-shrink: 0; font-size: 13px; font-weight: 600; color: #0F3D7A; white-space: nowrap; }
        .cc-dash-pdl-link { color: inherit; text-decoration: none; padding: 4px 6px; margin: -4px -6px; transition: background-color .15s; }
        .cc-dash-pdl-link:hover, .cc-dash-pdl-link:focus-visible { background-color: rgba(15, 61, 122, .06); }
        .cc-dash-pdl-link:hover p.font-semibold { color: #0F3D7A; text-decoration: underline; }
    </style>
@endsection

@push('scripts')
    <script>
    {{-- Chart.js loads from resources/js/app.js, a deferred module script,
         so it may not have run yet at this point in the page — waiting for
         DOMContentLoaded guarantees window.Chart is set before we use it. --}}
    document.addEventListener('DOMContentLoaded', function () {
        const trendCtx = document.getElementById('visitsTrendChart');
        if (trendCtx && window.Chart) {
            new Chart(trendCtx, {
                type: 'line',
                data: {
                    labels: {!! json_encode($visitsTrend['labels']) !!},
                    datasets: [{
                        label: 'Visits',
                        data: {!! json_encode($visitsTrend['values']) !!},
                        fill: true,
                        backgroundColor: 'rgba(13, 165, 138, 0.15)',
                        borderColor: '#0DA58A',
                        borderWidth: 3,
                        tension: 0.35,
                        pointBackgroundColor: '#FFFFFF',
                        pointBorderColor: '#0DA58A',
                        pointBorderWidth: 2.5,
                        pointRadius: 4,
                        pointHoverRadius: 6,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        y: { beginAtZero: true, grid: { color: '#E5E7EB' }, ticks: { color: '#6B7280' } },
                        x: { grid: { display: false }, ticks: { color: '#6B7280' } },
                    },
                },
            });
        }

        const peakHoursCtx = document.getElementById('peakHoursChart');
        if (peakHoursCtx && window.Chart) {
            const peakSlots = {!! json_encode($peakHours) !!};

            // Writes the % on top of every bar so the value is readable without hovering.
            const barValues = {
                id: 'barValues',
                afterDatasetsDraw(chart) {
                    const { ctx } = chart;
                    ctx.save();
                    ctx.font = '600 12px sans-serif';
                    ctx.fillStyle = '#0F3D7A';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'bottom';
                    chart.getDatasetMeta(0).data.forEach((bar, i) => {
                        if (peakSlots[i]) ctx.fillText(peakSlots[i].value + '%', bar.x, bar.y - 4);
                    });
                    ctx.restore();
                },
            };

            // With no slots in the month, keep the empty chart and say why on top of it.
            const emptyMessage = {
                id: 'emptyMessage',
                afterDraw(chart) {
                    if (peakSlots.length > 0) return;
                    const { ctx, chartArea } = chart;
                    ctx.save();
                    ctx.font = '600 14px sans-serif';
                    ctx.fillStyle = '#6B7280';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.fillText({!! json_encode('No visiting slots recorded for ' . $monthLabel) !!}, (chartArea.left + chartArea.right) / 2, (chartArea.top + chartArea.bottom) / 2);
                    ctx.restore();
                },
            };

            new Chart(peakHoursCtx, {
                type: 'bar',
                data: {
                    // Two lines per bar: the date, then the time window (24-hour).
                    labels: peakSlots.map((slot) => [slot.day, slot.time]),
                    datasets: [{
                        label: 'Capacity used',
                        data: peakSlots.map((slot) => slot.value),
                        // Navy to teal, one colour per slot (repeats if there are more slots).
                        backgroundColor: ['#0F3D7A', '#1558A8', '#2F7BC4', '#0DA58A', '#7FD6C6'],
                        borderRadius: 8,
                        maxBarThickness: 56,
                    }],
                },
                plugins: [emptyMessage, barValues],
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    layout: { padding: { top: 22 } },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                title: (items) => peakSlots[items[0].dataIndex].date + ' · ' + peakSlots[items[0].dataIndex].time,
                                label: (item) => {
                                    const slot = peakSlots[item.dataIndex];
                                    return `${item.parsed.y}% of capacity (${slot.taken} of ${slot.capacity} booked)`;
                                },
                            },
                        },
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100,
                            title: { display: true, text: 'Capacity used (% of slot booked)', color: '#374151', font: { weight: '600' } },
                            grid: { color: '#E5E7EB' },
                            ticks: { color: '#6B7280', callback: (value) => value + '%' },
                        },
                        x: {
                            title: { display: true, text: 'Visiting slot (date and time, 24-hour)', color: '#374151', font: { weight: '600' } },
                            grid: { display: false },
                            ticks: { color: '#6B7280' },
                        },
                    },
                },
            });
        }

        // Most Visited PDLs: horizontal bars, top 5 PDLs (the rest are on the
        // "View all" page). The visit count is written at the end of each
        // bar. Clicking a bar opens the PDL's profile.
        const mostVisitedCtx = document.getElementById('mostVisitedChart');
        if (mostVisitedCtx && window.Chart) {
            const visited = @json($mostVisitedPdls);

            const visitCounts = {
                id: 'visitCounts',
                afterDatasetsDraw(chart) {
                    const { ctx } = chart;
                    ctx.save();
                    ctx.font = '600 12px sans-serif';
                    ctx.fillStyle = '#0F3D7A';
                    ctx.textAlign = 'left';
                    ctx.textBaseline = 'middle';
                    chart.getDatasetMeta(0).data.forEach((bar, i) => {
                        ctx.fillText(visited[i].visits_this_month, bar.x + 6, bar.y);
                    });
                    ctx.restore();
                },
            };

            new Chart(mostVisitedCtx, {
                type: 'bar',
                data: {
                    labels: visited.map((p) => p.list_name),
                    datasets: [{
                        label: 'Visits',
                        data: visited.map((p) => p.visits_this_month),
                        backgroundColor: ['#0F3D7A', '#1558A8', '#2F7BC4', '#0DA58A', '#7FD6C6'],
                        borderRadius: 6,
                        maxBarThickness: 22,
                    }],
                },
                plugins: [visitCounts],
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    layout: { padding: { right: 28 } },
                    onClick: (e, items) => { if (items.length) window.location = visited[items[0].index].url; },
                    onHover: (e, items) => { e.native.target.style.cursor = items.length ? 'pointer' : 'default'; },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                title: (items) => visited[items[0].dataIndex].list_name,
                                label: (item) => {
                                    const p = visited[item.dataIndex];
                                    return `${p.pdl_number} · ${p.visits_this_month} ${p.visits_this_month === 1 ? 'visit' : 'visits'} (#${item.dataIndex + 1})`;
                                },
                            },
                        },
                    },
                    scales: {
                        x: { beginAtZero: true, grid: { color: '#E5E7EB' }, ticks: { color: '#6B7280', precision: 0 } },
                        y: {
                            grid: { display: false },
                            ticks: {
                                color: '#374151',
                                autoSkip: false,
                                // Long names are shortened on the axis; the tooltip shows the full name.
                                callback: function (value) {
                                    const name = this.getLabelForValue(value);
                                    return name.length > 18 ? name.slice(0, 17) + '…' : name;
                                },
                            },
                        },
                    },
                },
            });
        }
        // Most common offenses: horizontal bars, top 5 offenses among PDLs in
        // custody. Each bar shows the number of cases, then the PDLs with that
        // offense and their dorm, e.g. "DELA CRUZ, Juan (Dorm 3)". Names that do
        // not fit end in "+N more"; the tooltip lists everyone.
        const mostCasesCtx = document.getElementById('mostCasesChart');
        if (mostCasesCtx && window.Chart) {
            const offenses = @json($mostCaseOffenses);
            const who = (p) => `${p.list_name} (${p.dorm.startsWith('No dorm') ? p.dorm : 'Dorm ' + p.dorm.replace(/^dorm\s*/i, '')})`;

            const offenseLabels = {
                id: 'offenseLabels',
                afterDatasetsDraw(chart) {
                    const { ctx, chartArea } = chart;
                    ctx.save();
                    ctx.textBaseline = 'middle';
                    chart.getDatasetMeta(0).data.forEach((bar, i) => {
                        const o = offenses[i];
                        const count = o.cases + (o.cases === 1 ? ' case' : ' cases');
                        let x = bar.x + 8;
                        ctx.font = '700 12px sans-serif';
                        ctx.fillStyle = '#0F3D7A';
                        ctx.fillText(count, x, bar.y);
                        x += ctx.measureText(count).width + 10;

                        // As many "Name (Dorm)" entries as fit to the right edge.
                        ctx.font = '500 12px sans-serif';
                        ctx.fillStyle = '#374151';
                        const room = chartArea.right + 4 - x;
                        let text = '';
                        for (let k = 0; k < o.pdls.length; k++) {
                            const next = (text ? text + ', ' : '') + who(o.pdls[k]);
                            const left = o.pdls.length - k - 1;
                            const tail = left > 0 ? `, +${left} more` : '';
                            if (ctx.measureText(next + tail).width > room) {
                                text = text ? `${text}, +${o.pdls.length - k} more` : `${o.pdls.length} PDLs (hover to see)`;
                                break;
                            }
                            text = next;
                        }
                        ctx.fillText('— ' + text, x, bar.y);
                    });
                    ctx.restore();
                },
            };

            const noCases = {
                id: 'noCases',
                afterDraw(chart) {
                    if (offenses.length > 0) return;
                    const { ctx, chartArea } = chart;
                    ctx.save();
                    ctx.font = '600 14px sans-serif';
                    ctx.fillStyle = '#6B7280';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.fillText('No cases recorded for PDLs in custody', (chartArea.left + chartArea.right) / 2, (chartArea.top + chartArea.bottom) / 2);
                    ctx.restore();
                },
            };

            // The bars take up to 40% of the width so the names fit beside them.
            const maxCases = Math.max(1, ...offenses.map((o) => o.cases));

            new Chart(mostCasesCtx, {
                type: 'bar',
                data: {
                    labels: offenses.map((o) => o.offense),
                    datasets: [{
                        label: 'Cases',
                        data: offenses.map((o) => o.cases),
                        backgroundColor: ['#0F3D7A', '#1558A8', '#2F7BC4', '#0DA58A', '#7FD6C6'],
                        borderRadius: 6,
                        maxBarThickness: 32,
                    }],
                },
                plugins: [noCases, offenseLabels],
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                title: (items) => offenses[items[0].dataIndex].offense,
                                label: (item) => {
                                    const o = offenses[item.dataIndex];
                                    return [
                                        `${o.cases} ${o.cases === 1 ? 'case' : 'cases'} · ${o.pdls.length} ${o.pdls.length === 1 ? 'PDL' : 'PDLs'}`,
                                        ...o.pdls.map((p) => `• ${who(p)}${p.cases > 1 ? ` — ${p.cases} cases` : ''}`),
                                    ];
                                },
                            },
                        },
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            max: Math.ceil(maxCases * 2.5),
                            display: false,
                        },
                        y: {
                            grid: { display: false },
                            ticks: {
                                color: '#374151',
                                autoSkip: false,
                                font: { size: 12, weight: '600' },
                                // Long offense names are shortened; the tooltip shows the full name.
                                callback: function (value) {
                                    const name = this.getLabelForValue(value);
                                    return name.length > 28 ? name.slice(0, 27) + '…' : name;
                                },
                            },
                        },
                    },
                },
            });
        }
    });
    </script>
@endpush
