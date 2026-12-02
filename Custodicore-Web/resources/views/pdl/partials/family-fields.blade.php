{{--
  Family background (optional), as printed on the PDL's PSA documents.
  Names are in separate parts, like the PDL's own name (Pdl::FAMILY_NAMES).
  Visitors' relationship documents are checked against it on Account Review
  and the visitor's page (App\Services\RelationshipCheck).
  Optional: $pdl — the PDL being edited (null when registering).
--}}
@php
  $pdl = $pdl ?? null;
  $namePattern = "[A-Za-zÀ-ÿÑñ][A-Za-zÀ-ÿÑñ .'\\-]*";
  $people = [
    'father' => ['label' => "Father's Name", 'hint' => null, 'last' => 'Last Name', 'suffix' => true],
    'mother' => ['label' => "Mother's Maiden Name", 'hint' => 'Her name before marriage, as on the birth certificate.', 'last' => 'Maiden Last Name', 'suffix' => false],
    'spouse' => ['label' => "Spouse's Name", 'hint' => 'If married (or widowed), as on the marriage certificate.', 'last' => 'Last Name', 'suffix' => true],
  ];
  $value = fn (string $field) => old($field, $pdl?->{$field});
@endphp
<p class="section-title" style="margin-top:26px;"><span class="icon">@include('partials.icon', ['name' => 'user'])</span> Family Background <span class="muted-cell" style="font-weight:500;">(optional)</span></p>
<p class="field-hint" style="margin:-4px 0 10px;">As written on the PDL's PSA birth certificate and marriage records. Used to check visitors' relationship documents. Leave a whole name blank if unknown.</p>

<div class="row cols-3">
  <div class="field-m">
    <label for="place_of_birth">Place of Birth</label>
    <input type="text" id="place_of_birth" name="place_of_birth" value="{{ $value('place_of_birth') }}" maxlength="150" placeholder="City / Municipality, Province">
  </div>
  <div class="field-m">
    <label for="civil_status">Civil Status</label>
    <select id="civil_status" name="civil_status">
      <option value="">Not recorded</option>
      @foreach (\App\Models\Pdl::CIVIL_STATUSES as $status => $label)
        <option value="{{ $status }}" @selected($value('civil_status') === $status)>{{ $label }}</option>
      @endforeach
    </select>
  </div>
</div>

@foreach ($people as $prefix => $person)
  <p class="family-name-title">{{ $person['label'] }}</p>
  @if ($person['hint'])<p class="field-hint" style="margin:-2px 0 6px;">{{ $person['hint'] }}</p>@endif
  <div class="row cols-{{ $person['suffix'] ? '4' : '3' }}">
    @foreach (['last_name' => $person['last'], 'first_name' => 'First Name', 'middle_name' => 'Middle Name (optional)'] as $part => $partLabel)
      @php $field = "{$prefix}_{$part}"; @endphp
      <div class="field-m">
        <label for="{{ $field }}">{{ $partLabel }}</label>
        <input type="text" id="{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" maxlength="100"
               pattern="{{ $namePattern }}" title="Letters, spaces, dots, apostrophes and dashes only">
        @error($field)<p class="field-hint" style="color:var(--red-text);">{{ $message }}</p>@enderror
      </div>
    @endforeach
    @if ($person['suffix'])
      @php $field = "{$prefix}_suffix"; @endphp
      <div class="field-m">
        <label for="{{ $field }}">Suffix (optional)</label>
        <select id="{{ $field }}" name="{{ $field }}">
          <option value="">None</option>
          @foreach (\App\Support\Sanitizer::SUFFIXES as $suffix)
            <option value="{{ $suffix }}" @selected($value($field) === $suffix)>{{ $suffix }}</option>
          @endforeach
        </select>
        @error($field)<p class="field-hint" style="color:var(--red-text);">{{ $message }}</p>@enderror
      </div>
    @endif
  </div>
@endforeach
