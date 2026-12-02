{{--
  BJMP requirements checklist for one visitor↔PDL relationship.
  Expects:
    $relationship — VisitorPdlRelationship (with visitor + documents loaded)
    $items        — App\Services\RelationshipRequirements::for($relationship)
  Each file has its own Reject (or Request replacement once approved), with
  a reason; files are approved with the relationship's Approve (or the
  account's), and a replacement on a verified relationship with Accept
  replacements. Other officer actions (confirmations, details) are hidden
  once the relationship is verified.
--}}
@php
  $visitorId = $relationship->visitor_id;
  $locked = $relationship->verification_status === 'verified';
  $metCount = collect($items)->where('status', 'met')->count();
  $statusBadge = [
    'met' => ['active', 'Met'],
    'pending_review' => ['transferred', 'Awaiting review'],
    'rejected' => ['rejected', 'Rejected'],
    'missing' => ['released', 'Missing'],
    'blocked' => ['rejected', 'Blocked'],
  ];
@endphp
<div class="req-panel">
  <div class="req-head">
    <div>
      <strong>Requirements for {{ $relationship->relationshipLabel() }}</strong>
      <span class="muted-cell"> · {{ $metCount }} of {{ count($items) }} met</span>
    </div>
    @if ($metCount === count($items))
      <span class="badge active"><span class="dot"></span>All requirements met</span>
    @else
      <span class="badge transferred"><span class="dot"></span>Incomplete</span>
    @endif
  </div>

  @if ($relationship->pdl)
    @include('partials.relationship-compare', ['compare' => \App\Services\RelationshipCheck::forRelationship($relationship)])
  @endif

  <ul class="req-list">
    @foreach ($items as $item)
      @php [$badgeClass, $badgeText] = $statusBadge[$item['status']]; @endphp
      <li class="req-item">
        <div class="req-main">
          <div class="req-title">
            {{ $item['label'] }}
            <span class="badge {{ $badgeClass }}"><span class="dot"></span>{{ $badgeText }}</span>
          </div>
          <div class="req-desc">{{ $item['description'] }}</div>

          @if ($item['kind'] === 'document' && $item['document'])
            <div class="req-meta">
              <a href="{{ route('relationship-documents.file', $item['document']->document_id) }}" target="_blank" rel="noopener">View uploaded file</a>
              · uploaded {{ $item['document']->uploaded_at?->format('M j, Y H:i') }}
              @if ($item['status'] === 'rejected' && $item['note'])
                <div class="req-reject-note">Rejected: {{ $item['note'] }} (waiting for the visitor to upload a new one)</div>
              @endif
            </div>
            @include('partials.document-duplicates', ['doc' => $item['document']])
          @elseif ($item['kind'] === 'document')
            <div class="req-meta muted-cell">Not uploaded yet. The visitor can upload it from the CustodiCore app.</div>
          @elseif ($item['kind'] === 'valid_id' && $item['status'] !== 'met')
            <div class="req-meta muted-cell">Review it under Identity Documents on the visitor's page.</div>
          @elseif ($item['kind'] === 'confirmation' && $item['status'] === 'met' && $item['note'])
            <div class="req-meta">Recorded: {{ $item['note'] }}</div>
          @endif
        </div>

        {{-- One file at a time, approved accounts only (before approval, Return's checklist sends files back). --}}
        @if ($item['kind'] === 'document' && $item['document'] && in_array($item['document']->status, ['pending', 'verified'], true)
             && $relationship->verification_status !== 'rejected' && $relationship->visitor?->isVerified())
          <div class="req-actions">
            @include('partials.item-reject', [
              'action' => route('relationship-documents.reject', $item['document']->document_id),
              'label' => $item['label'],
              'approved' => $item['document']->status === 'verified',
            ])
          </div>
        @endif

        @unless ($locked)
          <div class="req-actions">
            {{-- The relationship's Approve approves the files; its Return sends them all back. --}}
            {{-- Officer confirmations: approving the relationship confirms them (its pop-up says so). --}}
            @if ($item['kind'] === 'confirmation' && $item['status'] !== 'met')
              <span class="muted-cell" style="font-size:12px;">Confirmed when you approve</span>
            @elseif ($item['key'] === 'children_together')
              <form method="POST" action="{{ route('visitor.relationships.update', [$visitorId, $relationship->relationship_id]) }}" class="req-inline-form"
                    data-confirm="Save whether they have children together? This decides which documents are required." data-confirm-title="Save details" data-confirm-ok="Save">
                @csrf
                @method('PATCH')
                <input type="hidden" name="relationship_type" value="{{ $relationship->relationship_type }}">
                <select name="has_children_together" required data-label="Children together">
                  <option value="">Select…</option>
                  <option value="1">Yes, they have children</option>
                  <option value="0">No children</option>
                </select>
                <button type="submit" class="btn btn-outline-neutral" style="padding:7px 12px;">Save</button>
              </form>
            @endif
          </div>
        @endunless
      </li>
    @endforeach
  </ul>

  @if ($relationship->supporting_document_path)
    <p class="req-meta" style="margin:8px 0 0 0;">
      Single file from an older app version (not matched to a requirement above, so it does not count toward the checklist):
      <a href="{{ route('visitor.relationships.legacy-file', [$visitorId, $relationship->relationship_id]) }}" target="_blank" rel="noopener">View file</a>
    </p>
  @endif

  {{-- Relationship details drive the checklist; changing them on a verified relationship sends it back to pending. --}}
  <details class="req-details" {{ $relationship->isLegacyType() ? 'open' : '' }}>
    <summary class="row-action">Change relationship details</summary>
    <form method="POST" action="{{ route('visitor.relationships.update', [$visitorId, $relationship->relationship_id]) }}" class="req-inline-form" style="margin-top:10px;"
          data-confirm="Change this relationship's details? The required documents may change{{ $locked ? ', and the relationship goes back to pending' : '' }}."
          data-confirm-title="Change relationship details" data-confirm-ok="Save">
      @csrf
      @method('PATCH')
      <select name="relationship_type" required data-rel-type data-label="Relationship">
        @if ($relationship->isLegacyType())
          <option value="">Select the specific relationship…</option>
        @endif
        @foreach (\App\Models\VisitorPdlRelationship::RELATIONSHIP_TYPES as $type)
          <option value="{{ $type }}" {{ $relationship->relationship_type === $type ? 'selected' : '' }}>{{ \App\Models\VisitorPdlRelationship::TYPE_LABELS[$type] }}</option>
        @endforeach
      </select>
      <select name="has_children_together" data-children-select data-label="Children together">
        <option value="">Children together: not recorded</option>
        <option value="1" {{ $relationship->has_children_together === true ? 'selected' : '' }}>Has children together</option>
        <option value="0" {{ $relationship->has_children_together === false ? 'selected' : '' }}>No children together</option>
      </select>
      <button type="submit" class="btn btn-outline-neutral" style="padding:7px 12px;">Save details</button>
    </form>
    @if ($locked)
      <p class="muted-cell" style="margin:6px 0 0 0;font-size:12px;">This relationship is approved. Changing its details sends it back to pending.</p>
    @endif
  </details>
</div>

@once
<script>
  // "Children together" only applies to live-in partners.
  document.addEventListener('change', function (e) {
    if (!e.target.matches('[data-rel-type]')) return;
    var children = e.target.form.querySelector('[data-children-select]');
    if (children) children.style.display = e.target.value === 'live_in_partner' ? '' : 'none';
  });
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-rel-type]').forEach(function (sel) {
      var children = sel.form.querySelector('[data-children-select]');
      if (children) children.style.display = sel.value === 'live_in_partner' ? '' : 'none';
    });
  });
</script>
@endonce
