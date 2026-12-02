{{--
  Family background (optional), as printed on the PDL's PSA documents.
  Visitors' relationship documents are checked against it on Account Review
  and the visitor's page (App\Services\RelationshipCheck).
  Optional: $pdl — the PDL being edited (null when registering).
--}}
@php
  $pdl = $pdl ?? null;
  $namePattern = "[A-Za-zÀ-ÿÑñ][A-Za-zÀ-ÿÑñ .'\\-]*";
@endphp
<p class="section-title" style="margin-top:26px;"><span class="icon">@include('partials.icon', ['name' => 'user'])</span> Family Background <span class="muted-cell" style="font-weight:500;">(optional)</span></p>
<p class="field-hint" style="margin:-4px 0 10px;">As written on the PDL's PSA birth certificate and marriage records. Used to check visitors' relationship documents.</p>
<div class="row cols-3">
  <div class="field-m">
    <label for="father_name">Father's Full Name</label>
    <input type="text" id="father_name" name="father_name" value="{{ old('father_name', $pdl?->father_name) }}" maxlength="150" pattern="{{ $namePattern }}" title="Letters, spaces, dots, apostrophes and dashes only">
  </div>
  <div class="field-m">
    <label for="mother_maiden_name">Mother's Full Maiden Name</label>
    <input type="text" id="mother_maiden_name" name="mother_maiden_name" value="{{ old('mother_maiden_name', $pdl?->mother_maiden_name) }}" maxlength="150" pattern="{{ $namePattern }}" title="Letters, spaces, dots, apostrophes and dashes only">
    <p class="field-hint">Her name before marriage, as on the birth certificate.</p>
  </div>
  <div class="field-m">
    <label for="place_of_birth">Place of Birth</label>
    <input type="text" id="place_of_birth" name="place_of_birth" value="{{ old('place_of_birth', $pdl?->place_of_birth) }}" maxlength="150" placeholder="City / Municipality, Province">
  </div>
</div>
<div class="row cols-3">
  <div class="field-m">
    <label for="civil_status">Civil Status</label>
    <select id="civil_status" name="civil_status">
      <option value="">Not recorded</option>
      @foreach (\App\Models\Pdl::CIVIL_STATUSES as $value => $label)
        <option value="{{ $value }}" @selected(old('civil_status', $pdl?->civil_status) === $value)>{{ $label }}</option>
      @endforeach
    </select>
  </div>
  <div class="field-m">
    <label for="spouse_name">Spouse's Full Name</label>
    <input type="text" id="spouse_name" name="spouse_name" value="{{ old('spouse_name', $pdl?->spouse_name) }}" maxlength="150" pattern="{{ $namePattern }}" title="Letters, spaces, dots, apostrophes and dashes only">
    <p class="field-hint">If married (or widowed), as on the marriage certificate.</p>
  </div>
</div>
