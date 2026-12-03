{{--
  "Scan ID" and "Select date on ID" for an ID's expiry box (public/js/id-expiry-scan.js).
    $src    — the ID picture's URL (route visitor.ids.file)
    $expect — optional: what the visitor gave (VisitorId::scanExpectations()), so
              Scan ID also checks the name, birthday and ID number on the ID
  Must sit inside a [data-id-scan-box] that holds the [data-id-expiry-date] box.
--}}
<div class="id-scan-row">
  <button type="button" class="btn btn-outline-neutral" data-id-scan data-src="{{ $src }}"@if (! empty($expect)) data-expect="{{ json_encode($expect) }}"@endif>Scan ID</button>
  <button type="button" class="btn btn-outline-neutral" data-id-select data-src="{{ $src }}">Select date on ID</button>
</div>
<div class="id-scan-status" data-id-scan-status aria-live="polite">Reads the expiry date off the ID picture{{ ! empty($expect) ? ' and checks it against what the visitor gave' : '' }}. Check it before saving.</div>
