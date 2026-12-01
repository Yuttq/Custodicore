{{--
    PDL list page ("PDL Records" in the sidebar). Read-only.
    Data comes from Admin\PdlController::index():
      $summary  — Total / Active in Custody / With Restrictions cards (clickable filters)
      $pdls     — one page of PDLs
      $filter / $filterLabel — the card filter in use ('active' or 'restricted')
      $search / $totalPdls   — the search text and the overall PDL count

    How it works: the search form and the cards reload this page with ?q=
    and ?filter=; the controller does the filtering. "View" opens the PDL's
    profile (admin/pdls/{id}).
--}}
@extends('layouts.admin')

@section('title', 'PDL Management')

@section('content')
    <div class="grid grid-cols-1 gap-md sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($summary as $stat)
            @include('admin.partials.stat-card', $stat)
        @endforeach
    </div>

    <div class="cc-card">
        <div class="mb-md flex flex-col gap-sm lg:flex-row lg:items-center lg:justify-between">
            <div>
                <p class="text-card-title">Persons Deprived of Liberty</p>
                <p class="text-metadata text-text-secondary">
                    @if ($filterLabel)
                        <span class="font-semibold text-text-primary">{{ $filterLabel }}</span> ·
                    @endif
                    @if ($search)
                        {{ $pdls->total() }} of {{ $totalPdls }} records match "{{ $search }}"
                    @else
                        {{ $pdls->total() }} records
                    @endif
                    @if ($filter)
                        · <a href="{{ route('admin.pdls.index') }}" class="font-semibold text-primary-navy hover:underline">Show all</a>
                    @endif
                </p>
            </div>
            {{-- Working search: name (first / middle / last / alias), PDL # or cell block. --}}
            <form method="GET" action="{{ route('admin.pdls.index') }}" class="flex items-center gap-sm">
                @if ($filter)<input type="hidden" name="filter" value="{{ $filter }}" />@endif
                <input type="search" name="q" value="{{ $search }}" maxlength="100"
                       placeholder="Search name, PDL # or cell block…"
                       class="h-[38px] w-full rounded-button border border-border bg-white px-md text-body sm:w-72" />
                <button type="submit" class="cc-btn-secondary shrink-0">Search</button>
                @if ($search)
                    <a href="{{ route('admin.pdls.index', array_filter(['filter' => $filter])) }}" class="cc-btn-secondary shrink-0">Clear</a>
                @endif
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-body">
                <thead>
                    <tr class="border-b border-border text-section-label text-text-secondary">
                        <th class="py-sm pr-md">PDL #</th>
                        <th class="py-sm pr-md">Name</th>
                        <th class="py-sm pr-md">Cell Block</th>
                        <th class="py-sm pr-md">Custody Status</th>
                        <th class="py-sm pr-md">Active Restrictions</th>
                        <th class="py-sm pr-md">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($pdls as $pdl)
                        <tr class="transition hover:bg-background">
                            <td class="py-sm pr-md text-text-secondary">{{ $pdl['pdl_number'] }}</td>
                            <td class="py-sm pr-md">
                                <div class="flex items-center gap-sm">
                                    @include('admin.partials.avatar', ['name' => $pdl['full_name'], 'photo' => $pdl['photo'] ?? null, 'size' => 'h-8 w-8'])
                                    <a href="{{ route('admin.pdls.show', $pdl['id']) }}" class="font-semibold hover:underline">{{ $pdl['list_name'] }}</a>
                                </div>
                            </td>
                            <td class="py-sm pr-md text-text-secondary">{{ $pdl['cell_block'] }}</td>
                            <td class="py-sm pr-md">@include('admin.partials.status-chip', ['status' => $pdl['custody_status']])</td>
                            <td class="py-sm pr-md">
                                {{-- Red chip with the count when restrictions are in force, green "None" otherwise. --}}
                                @if ($pdl['active_restrictions'] > 0)
                                    <span class="cc-chip cc-chip-danger">{{ $pdl['active_restrictions'] }} active</span>
                                @else
                                    <span class="cc-chip cc-chip-success">None</span>
                                @endif
                            </td>
                            <td class="py-sm pr-md">
                                <a href="{{ route('admin.pdls.show', $pdl['id']) }}" class="cc-btn-ghost">View</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-lg text-center text-text-secondary">
                                {{ $search || $filter ? 'No PDL matches your search.' : 'No PDL records yet.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination-footer', ['paginator' => $pdls, 'label' => 'records'])
    </div>
@endsection
