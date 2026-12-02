{{--
  "Scan ID" and "Select date on ID" for an ID's expiry box (public/js/id-expiry-scan.js).
    $src — the ID picture's URL (route visitor.ids.file)
  Must sit inside a [data-id-scan-box] that holds the [data-id-expiry-date] box.
--}}
<div class="id-scan-row">
  <button type="button" class="btn btn-outline-neutral" data-id-scan data-src="{{ $src }}">Scan ID</button>
  <button type="button" class="btn btn-outline-neutral" data-id-select data-src="{{ $src }}">Select date on ID</button>
</div>
<div class="id-scan-status" data-id-scan-status aria-live="polite">Reads the expiry date off the ID picture. Check it before saving.</div>
