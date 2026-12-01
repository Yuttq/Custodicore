{{--
    Audit Trail page ("Activity History" in the sidebar).
    Data comes from Admin\AuditController::index():
      $summary   — the "Log Entries" card
      $auditLogs — one page (10 rows) of log entries, newest first
      $search / $filtered / $dateLabel — what was searched, for the heading text

    How it works: the search box sends ?q=... back to the same page (GET).
    The controller does the searching; this view only prints the result.
--}}
@extends('layouts.admin')

@section('title', 'Audit Trail')

@section('content')
    {{-- Summary card(s) at the top. --}}
    <div class="grid grid-cols-1 gap-md sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($summary as $stat)
            @include('admin.partials.stat-card', $stat)
        @endforeach
    </div>

    <div class="cc-card">
        <div class="mb-md flex flex-col gap-sm lg:flex-row lg:items-start lg:justify-between">
            <div>
                <p class="text-card-title">Recent Activity</p>
                {{-- "12 of 340 entries match October 2026" when searching,
                     otherwise the total count. --}}
                <p class="text-metadata text-text-secondary">
                    @if ($filtered)
                        {{ $auditLogs->total() }} of {{ $totalLogs }} {{ $totalLogs === 1 ? 'entry' : 'entries' }} match
                        @if ($dateLabel) <span class="font-semibold text-text-primary">{{ $dateLabel }}</span>@else "{{ $search }}"@endif
                    @else
                        {{ $totalLogs }} entries, newest first
                    @endif
                </p>
            </div>

            {{-- One box: a date, month, year or time (24-hour) lists every action in that period;
                 anything else searches names, actions, modules and descriptions. --}}
            <form method="GET" action="{{ route('admin.audit.index') }}" class="w-full lg:w-[28rem]">
                <div class="flex items-center gap-sm">
                    <input type="search" name="q" value="{{ $search }}" maxlength="100"
                           placeholder="Search a date, month, year or name…" autocomplete="off"
                           class="h-[38px] w-full rounded-button border border-border bg-white px-md text-body text-text-primary" />
                    <button type="submit" class="cc-btn-secondary shrink-0">Search</button>
                    @if ($filtered)
                        <a href="{{ route('admin.audit.index') }}" class="cc-btn-secondary shrink-0">Clear</a>
                    @endif
                </div>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-body">
                <thead>
                    <tr class="border-b border-border text-section-label text-text-secondary">
                        <th class="py-sm pr-md">When</th>
                        <th class="py-sm pr-md">Account</th>
                        <th class="py-sm pr-md">Action</th>
                        <th class="py-sm pr-md">Module</th>
                        <th class="py-sm pr-md">Description</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    {{-- One row per entry. "System" entries (no account) get a grey "SY" avatar.
                         When there are no entries, the "empty" row below is shown instead. --}}
                    @forelse ($auditLogs as $log)
                        <tr class="transition hover:bg-background">
                            <td class="py-sm pr-md text-text-secondary">{{ $log['created_at'] }}</td>
                            <td class="py-sm pr-md">
                                <div class="flex items-center gap-sm">
                                    @include('admin.partials.avatar', [
                                        'name' => $log['is_system'] ? 'SY' : $log['account'],
                                        'size' => 'h-8 w-8',
                                        'color' => $log['is_system'] ? 'bg-text-secondary' : null,
                                    ])
                                    <span>{{ $log['account'] }}</span>
                                </div>
                            </td>
                            <td class="py-sm pr-md">
                                <span class="cc-chip cc-chip-neutral">{{ ucwords(str_replace('_', ' ', $log['action_type'])) }}</span>
                            </td>
                            <td class="py-sm pr-md text-text-secondary">{{ $log['module'] }}</td>
                            <td class="py-sm pr-md">{{ $log['description'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-lg text-center text-text-secondary">{{ $dateLabel ? 'No actions were recorded for ' . $dateLabel . '.' : 'No entries match your search.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- "Showing 1–10 of N entries" + Previous / page numbers / Next. --}}
        @include('admin.partials.pagination-footer', ['paginator' => $auditLogs, 'label' => 'entries'])
    </div>
@endsection
