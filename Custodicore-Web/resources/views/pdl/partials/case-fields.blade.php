{{--
  Case number + offense (from App\Support\Offenses, or "Other" with own
  wording) + court. Used on Register PDL and "Add Legal Record".
    $showClassification — true on Register PDL: shows the classification the
                          chosen offense(s) will give the PDL (and its visiting days)
    $prefix — optional input-name prefix, e.g. "extra_cases[2]" for the extra
              cases on Register PDL (fields become extra_cases[2][case_number] …)
--}}
@php
  use App\Support\Offenses;
  $showClassification = $showClassification ?? false;
  $prefix = $prefix ?? null;
  $field = fn (string $name) => $prefix ? "{$prefix}[{$name}]" : $name;
  $oldKey = fn (string $name) => $prefix ? str_replace(['[', ']'], ['.', ''], $prefix) . ".{$name}" : $name;
  $oldCode = old($oldKey('offense_code'));
@endphp
<div class="case-fields" data-case-fields data-other-code="{{ Offenses::OTHER }}">
  <div class="row cols-3">
    <div class="field-m">
      <label>Case Number</label>
      <input type="text" name="{{ $field('case_number') }}" value="{{ old($oldKey('case_number')) }}" required maxlength="50"
             pattern="[A-Za-z0-9][A-Za-z0-9 .\/\-]*" title="Letters, numbers, spaces, dots, slashes and dashes only"
             placeholder="e.g. CR-2026-0142">
    </div>
    <div class="field-m">
      <label>Offense</label>
      <select name="{{ $field('offense_code') }}" required data-offense-select>
        <option value="">— Choose the offense —</option>
        @foreach (Offenses::GROUPS as $group => $offenses)
          <optgroup label="{{ $group }}">
            @foreach ($offenses as $code => [$label, $isDrug])
              <option value="{{ $code }}" data-drug="{{ $isDrug ? '1' : '0' }}" {{ $oldCode === $code ? 'selected' : '' }}>{{ $label }}</option>
            @endforeach
          </optgroup>
        @endforeach
        <option value="{{ Offenses::OTHER }}" data-drug="0" {{ $oldCode === Offenses::OTHER ? 'selected' : '' }}>Other (type it in)</option>
      </select>
    </div>
    <div class="field-m">
      <label>Court (optional)</label>
      <input type="text" name="{{ $field('court') }}" value="{{ old($oldKey('court')) }}" maxlength="150" placeholder="e.g. RTC Branch 12, Quezon City">
    </div>
  </div>
  <div class="row" data-offense-other {{ $oldCode === Offenses::OTHER ? '' : 'hidden' }}>
    <div class="field-m">
      <label>Offense (as written in the case)</label>
      <input type="text" name="{{ $field('offense_other') }}" value="{{ old($oldKey('offense_other')) }}" minlength="3" maxlength="255"
             placeholder="e.g. Reckless imprudence resulting in homicide" {{ $oldCode === Offenses::OTHER ? 'required' : '' }}>
      <p class="field-hint">Cases typed in here count as non-drug-related. If it's a drug case, pick it from the RA 9165 group instead.</p>
    </div>
  </div>
  @if ($showClassification)
    <div class="classification-preview" data-classification-preview hidden>
      Classification: <strong data-classification-label></strong>
      <span class="muted-cell" data-classification-days></span>
    </div>
  @endif
</div>

@once
<script>
  (function () {
    // The classification preview (Register PDL) looks at every case in its
    // form: one drug offense (RA 9165) makes the PDL drug-related.
    function refreshClassification(form) {
      if (!form) return;
      form.querySelectorAll('[data-classification-preview]').forEach(function (preview) {
        var chosen = 0, drug = false;
        form.querySelectorAll('[data-offense-select]').forEach(function (select) {
          if (!select.value) return;
          chosen++;
          var opt = select.options[select.selectedIndex];
          if (opt && opt.dataset.drug === '1') drug = true;
        });
        if (!chosen) { preview.hidden = true; return; }
        preview.hidden = false;
        preview.classList.toggle('is-drug', drug);
        preview.querySelector('[data-classification-label]').textContent = drug ? 'Drug-related' : 'Non-drug-related';
        preview.querySelector('[data-classification-days]').textContent = chosen > 1
          ? (drug ? '· set automatically: one of the cases is a drug offense (RA 9165). Decides the visiting days.'
                  : '· set automatically from the offenses. Decides the visiting days.')
          : (drug ? '· set automatically from the offense (RA 9165). Decides the visiting days.'
                  : '· set automatically from the offense. Decides the visiting days.');
      });
    }

    function init(box) {
      if (box.dataset.caseFieldsReady) return;
      box.dataset.caseFieldsReady = '1';
      var select = box.querySelector('[data-offense-select]');
      var otherRow = box.querySelector('[data-offense-other]');
      var otherInput = otherRow.querySelector('input');

      function update() {
        var isOther = select.value === box.dataset.otherCode;
        otherRow.hidden = !isOther;
        otherInput.required = isOther;
        refreshClassification(box.closest('form'));
      }

      select.addEventListener('change', update);
      update();
    }

    // Also used by Register PDL's "Add another case" for the boxes it adds.
    window.initCaseFields = init;
    window.refreshCaseClassification = refreshClassification;

    // After the page loads: this partial can appear more than once on a page (PDL profile: Edit + Re-admit).
    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('[data-case-fields]').forEach(init);
    });
  })();
</script>
@endonce
