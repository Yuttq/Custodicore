@extends('layouts.app')
@section('title', 'Export Data — CustodiCore')

@php use App\Http\Controllers\DataExportController as Export; @endphp

@section('content')
<a class="row-action" href="{{ route('activity-log.index') }}">← Back to Activity History</a>
<div class="topbar">
  <h1>Export Data</h1>
</div>

<p class="muted-cell" style="margin:-6px 0 18px;">
  Download records as CSV files that open in Excel or Google Sheets, for reports and analytics.
  The files contain personal data: keep them private and delete them when you are done. Every export is recorded in the audit log.
</p>

{{-- PDL records --}}
<div class="panel export-panel">
  <p class="section-title"><span class="icon">@include('partials.icon', ['name' => 'users'])</span> PDL Records</p>
  <p class="field-hint">One row per PDL: name, PDL number, age, gender, cell, admission, custody status, classification, number of cases, offenses, next hearing, restriction and last visit.</p>
  <form class="filters export-filters" method="GET" action="{{ route('exports.pdls') }}">
    <div class="field">
      <label for="pdl-status">Custody Status</label>
      <select id="pdl-status" name="status">
        <option value="">All statuses</option>
        @foreach (Export::CUSTODY_STATUSES as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <label for="pdl-cell">Cell/Block</label>
      <select id="pdl-cell" name="cell">
        <option value="">All cells/blocks</option>
        @foreach ($cellBlocks as $block)
          <option value="{{ $block }}">{{ $block }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <label for="pdl-cases">Case Group</label>
      <select id="pdl-cases" name="cases">
        <option value="">All</option>
        @foreach ($caseGroups as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <button class="btn btn-blue" type="submit">Download CSV</button>
    </div>
  </form>
</div>

{{-- Legal cases --}}
<div class="panel export-panel">
  <p class="section-title"><span class="icon">@include('partials.icon', ['name' => 'scale'])</span> Legal Cases</p>
  <p class="field-hint">One row per case: PDL, case number, offense, drug-related or not, court, case status, date filed, conviction and sentence, next hearing and number of past hearings.</p>
  <form class="filters export-filters" method="GET" action="{{ route('exports.cases') }}">
    <div class="field">
      <label for="case-status">Case Status</label>
      <select id="case-status" name="case_status">
        <option value="">All cases</option>
        @foreach (Export::CASE_STATUS_GROUPS as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <label for="case-kind">Offense Type</label>
      <select id="case-kind" name="kind">
        <option value="">Drug and non-drug</option>
        @foreach (Export::CASE_KINDS as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <label for="case-pdl-status">PDL Custody Status</label>
      <select id="case-pdl-status" name="status">
        <option value="">All statuses</option>
        @foreach (Export::CUSTODY_STATUSES as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <button class="btn btn-blue" type="submit">Download CSV</button>
    </div>
  </form>
</div>

{{-- Visits --}}
<div class="panel export-panel">
  <p class="section-title"><span class="icon">@include('partials.icon', ['name' => 'clock'])</span> Visits</p>
  <p class="field-hint">One row per visit in the chosen dates: date, day, session, status, walk-in or not, visitor, relationship, PDL, when it was requested, confirmed or cancelled, and check-in / check-out times. Up to {{ Export::MAX_VISIT_DAYS }} days at a time.</p>
  <form class="filters export-filters" method="GET" action="{{ route('exports.visits') }}">
    <div class="field">
      <label for="visit-from">From</label>
      <input id="visit-from" type="date" name="from" value="{{ old('from', $visitFrom) }}" required>
    </div>
    <div class="field">
      <label for="visit-to">To</label>
      <input id="visit-to" type="date" name="to" value="{{ old('to', $visitTo) }}" required>
    </div>
    <div class="field">
      <label for="visit-status">Visit Status</label>
      <select id="visit-status" name="visit_status">
        <option value="">All statuses</option>
        @foreach (Export::VISIT_STATUSES as $value => $label)
          <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field">
      <button class="btn btn-blue" type="submit">Download CSV</button>
    </div>
  </form>
</div>
@endsection
