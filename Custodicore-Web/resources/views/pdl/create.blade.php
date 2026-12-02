@extends('layouts.app')
@section('title', 'Register New PDL — CustodiCore')

@section('content')
<div class="topbar">
  <h1>Register New PDL</h1>
  <div class="right">
    <a class="btn btn-outline-neutral" href="{{ route('pdl.index') }}">Back to PDL Management</a>
  </div>
</div>

<div class="panel">
  <form method="POST" action="{{ route('pdl.store') }}" enctype="multipart/form-data"
        data-confirm="Register this PDL? Please double-check the name, dates, cell and photo before continuing."
        data-confirm-title="Register PDL" data-confirm-ok="Register">
    @csrf

    @if ($duplicate)
      @include('pdl.partials.duplicate-match', ['match' => $duplicate])
    @endif

    <p class="section-title"><span class="icon">@include('partials.icon', ['name' => 'user'])</span> Personal Details</p>
    <div class="row">
      @include('pdl.partials.photo-field', ['required' => true])
    </div>
    <div class="row cols-3">
      <div class="field-m">
        <label>Last Name</label>
        <input type="text" name="last_name" value="{{ old('last_name') }}" maxlength="100" required pattern="[A-Za-zÀ-ÿÑñ][A-Za-zÀ-ÿÑñ .'\-]*" title="Letters, spaces, dots, apostrophes and dashes only">
      </div>
      <div class="field-m">
        <label>First Name</label>
        <input type="text" name="first_name" value="{{ old('first_name') }}" maxlength="100" required pattern="[A-Za-zÀ-ÿÑñ][A-Za-zÀ-ÿÑñ .'\-]*" title="Letters, spaces, dots, apostrophes and dashes only">
      </div>
      <div class="field-m">
        <label>Middle Name (optional)</label>
        <input type="text" name="middle_name" value="{{ old('middle_name') }}" maxlength="100" pattern="[A-Za-zÀ-ÿÑñ][A-Za-zÀ-ÿÑñ .'\-]*" title="Letters, spaces, dots, apostrophes and dashes only">
      </div>
    </div>

    <div class="row cols-3">
      @include('pdl.partials.suffix-select', ['selected' => old('suffix')])
      <div class="field-m">
        <label>Alias (optional)</label>
        <input type="text" name="alias" value="{{ old('alias') }}" maxlength="150">
      </div>
    </div>

    <div class="row cols-3">
      <div class="field-m">
        <label>Date of Birth</label>
        <input type="date" name="date_of_birth" value="{{ old('date_of_birth') }}" required min="1900-01-02" max="{{ now()->subYears(18)->toDateString() }}">
      </div>
      <div class="field-m">
        <label>Gender</label>
        {{-- The facility houses male PDLs, so Male is the default. --}}
        <select name="gender">
          <option value="male" {{ old('gender', 'male') === 'male' ? 'selected' : '' }}>Male</option>
          <option value="female" {{ old('gender') === 'female' ? 'selected' : '' }}>Female</option>
          <option value="other" {{ old('gender') === 'other' ? 'selected' : '' }}>Other</option>
        </select>
        <p class="field-hint">Male dormitory facility: leave as Male unless told otherwise.</p>
      </div>
    </div>

    @include('pdl.partials.family-fields')

    {{-- The case decides the classification (drug_related -> Thu/Sat visits, non_drug_related -> Fri/Sun). --}}
    <p class="section-title" style="margin-top:26px;"><span class="icon">@include('partials.icon', ['name' => 'scale'])</span> Case Details</p>
    @include('pdl.partials.case-fields', ['showClassification' => true])
    @include('pdl.partials.case-status-fields', ['openOnly' => true])

    {{-- More cases on file for this PDL: same fields, saved as more legal records. --}}
    @php $oldExtraCases = is_array(old('extra_cases')) ? old('extra_cases') : []; @endphp
    <div data-extra-cases data-max="{{ \App\Http\Controllers\PdlController::MAX_EXTRA_CASES }}">
      @foreach ($oldExtraCases as $i => $unused)
        @include('pdl.partials.extra-case', ['index' => $i])
      @endforeach
    </div>
    <template data-extra-case-template>
      @include('pdl.partials.extra-case', ['index' => '__INDEX__'])
    </template>
    <div style="margin:0 0 8px;">
      <button type="button" class="btn btn-outline-neutral" data-add-case>+ Add another case</button>
    </div>

    <p class="section-title" style="margin-top:26px;"><span class="icon">@include('partials.icon', ['name' => 'building'])</span> Custody Details</p>
    <div class="row cols-2">
      <div class="field-m">
        <label>Admission Date</label>
        <input type="date" name="admission_date" value="{{ old('admission_date', now()->toDateString()) }}" required max="{{ now()->toDateString() }}">
      </div>
    </div>
    <div class="row">
      @include('pdl.partials.cell-block-select', ['selected' => old('cell_block')])
    </div>

    <div style="display:flex;gap:10px;margin-top:8px;">
      <button class="btn btn-blue" type="submit">Register PDL</button>
      <a class="btn btn-outline-neutral" href="{{ route('pdl.index') }}">Cancel</a>
    </div>
  </form>
</div>

<script>
  // "+ Add another case": copies the template, numbers the cases (Case 2, 3 …)
  // and hides the button at the limit.
  document.addEventListener('DOMContentLoaded', function () {
    var list = document.querySelector('[data-extra-cases]');
    var template = document.querySelector('[data-extra-case-template]');
    var addButton = document.querySelector('[data-add-case]');
    var form = list.closest('form');
    var max = parseInt(list.dataset.max, 10);
    var next = 0;
    list.querySelectorAll('[data-extra-case]').forEach(function (box) {
      var name = box.querySelector('[name]').name; // extra_cases[3][case_number]
      var n = parseInt(name.replace(/^extra_cases\[(\d+)\].*$/, '$1'), 10);
      if (!isNaN(n) && n >= next) next = n + 1;
    });

    function renumber() {
      var boxes = list.querySelectorAll('[data-extra-case]');
      boxes.forEach(function (box, i) {
        box.querySelector('[data-extra-case-title]').textContent = 'Case ' + (i + 2);
      });
      addButton.hidden = boxes.length >= max;
    }

    addButton.addEventListener('click', function () {
      var html = template.innerHTML.replace(/__INDEX__/g, String(next++));
      var holder = document.createElement('div');
      holder.innerHTML = html.trim();
      var box = holder.firstElementChild;
      list.appendChild(box);
      window.initCaseFields(box.querySelector('[data-case-fields]'));
      window.initCaseStatusFields(box.querySelector('[data-case-status]'));
      renumber();
      box.querySelector('input[type="text"]').focus();
    });

    list.addEventListener('click', function (e) {
      var remove = e.target.closest('[data-remove-case]');
      if (!remove) return;
      remove.closest('[data-extra-case]').remove();
      renumber();
      window.refreshCaseClassification(form);
    });

    renumber();
  });
</script>
@endsection
