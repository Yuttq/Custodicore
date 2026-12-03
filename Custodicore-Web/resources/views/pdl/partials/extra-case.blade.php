{{--
  One more case on Register PDL ("Add another case"). Same fields and checks
  as the first case, sent as extra_cases[$index][...].
    $index — the array key; "__INDEX__" in the <template> the button copies
--}}
<div class="extra-case" data-extra-case>
  <div class="extra-case-head">
    <p class="extra-case-title" data-extra-case-title>Another case</p>
    <button type="button" class="btn btn-outline-neutral acct-small" data-remove-case>Remove</button>
  </div>
  @include('pdl.partials.case-fields', ['prefix' => "extra_cases[{$index}]"])
  @include('pdl.partials.case-status-fields', ['prefix' => "extra_cases[{$index}]", 'openOnly' => true])
</div>
