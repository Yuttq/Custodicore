{{--
  "Compare with records": the visitor's and the PDL's details side by side,
  and what the relationship documents should show (App\Services\RelationshipCheck).
  Expects: $compare — RelationshipCheck::for(...) / forRelationship(...)
--}}
<div class="rel-compare">
  <div class="rel-compare-head">
    <strong>Compare the documents with the records</strong>
    <span class="muted-cell">Open each file and check it against these details.</span>
  </div>

  <div class="rel-compare-people">
    @foreach (['Visitor' => $compare['visitor'], 'PDL' => $compare['pdl']] as $who => $person)
      <div class="rel-compare-person">
        <div class="rel-compare-kicker">{{ $who }}</div>
        @if ($person)
          <div class="rel-compare-name">{{ $person['name'] }}</div>
          <dl>
            @if (! empty($person['alias']))<dt>Alias</dt><dd>{{ $person['alias'] }}</dd>@endif
            <dt>Born</dt><dd>{{ $person['birth'] ?? 'Not recorded' }}@if ($person['age'] !== null) <span class="muted-cell">({{ $person['age'] }} years old)</span>@endif</dd>
            <dt>Sex</dt><dd>{{ $person['sex'] ?? 'Not recorded' }}</dd>
            @if (! empty($person['number']))<dt>PDL No.</dt><dd>{{ $person['number'] }}</dd>@endif
            @if (array_key_exists('father', $person))
              <dt>Birthplace</dt><dd>{{ $person['birthplace'] ?? 'Not recorded' }}</dd>
              <dt>Father</dt><dd>{{ $person['father'] ?? 'Not recorded' }}</dd>
              <dt>Mother</dt><dd>{{ $person['mother'] ?? 'Not recorded' }}@if ($person['mother']) <span class="muted-cell">(maiden name)</span>@endif</dd>
              <dt>Civil status</dt><dd>{{ $person['civil'] ?? 'Not recorded' }}</dd>
            @endif
          </dl>
        @else
          <div class="muted-cell">Choose the PDL to compare.</div>
        @endif
      </div>
    @endforeach
  </div>

  @foreach ($compare['warnings'] as $warning)
    <div class="elig-note is-warn" style="margin:10px 0 0;">{{ $warning }}</div>
  @endforeach
  @foreach ($compare['matches'] ?? [] as $match)
    <div class="rel-compare-match">✓ {{ $match }} Still check the document itself.</div>
  @endforeach

  @if ($compare['checks'])
    <div class="rel-compare-checks">
      <div class="rel-compare-kicker">For {{ $compare['typeLabel'] }}, the documents should show</div>
      <ul>
        @foreach ($compare['checks'] as $check)
          <li>{{ $check }}</li>
        @endforeach
      </ul>
    </div>
  @elseif ($compare['pdl'] && ! $compare['type'])
    <p class="muted-cell" style="margin:10px 0 0;">Choose the relationship to see what the documents should show.</p>
  @endif
</div>
