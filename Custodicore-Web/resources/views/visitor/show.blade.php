@extends('layouts.app')
@section('title', 'Visitor Profile — CustodiCore')

@section('content')
@php
  $reviewStatus = $visitor->verification_status;
  $reviewBadge = $reviewStatus === 'verified' ? 'active' : ($reviewStatus === 'rejected' ? 'rejected' : 'transferred');
  $reviewLabel = ['verified' => 'APPROVED', 'rejected' => 'RETURNED'][$reviewStatus] ?? strtoupper($reviewStatus);
  // A pending walk-in waits for the Front Desk's decision, not for Records.
  if ($reviewStatus === 'pending' && $visitor->isWalkIn()) {
      $reviewLabel = 'AT FRONT DESK';
  }
  // The sign-up hints only help while a PDL still has to be linked or reviewed.
  $showSignUpHints = $visitor->relationships->isEmpty()
      || $visitor->relationships->contains(fn ($r) => $r->verification_status === 'pending');
  $otherVisits = $visitor->visitRequests ?? collect();
@endphp
<div class="topbar">
  <div class="pdl-header">
    @include('partials.visitor-avatar', ['visitor' => $visitor, 'class' => 'pdl-photo-lg visitor-photo-lg'])
    <div>
      <h1 style="margin:0;">{{ $visitor->listName() }}</h1>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
        <span class="badge {{ $reviewBadge }}"><span class="dot"></span>{{ $reviewLabel }}</span>
        @if ($visitor->isWalkIn())
          <span class="badge transferred"><span class="dot"></span>Walk-in · registered at the Front Desk</span>
        @endif
      </div>
      <div class="muted-cell" style="margin-top:4px;">
        {{ $visitor->account?->email ?? 'No email on file' }}{{ $visitor->account ? ($visitor->account->email_verified_at ? ' (verified)' : ' (not verified yet)') : '' }}
        @if ($visitor->verified_at) · Reviewed {{ $visitor->verified_at->format('M d, Y H:i') }} @endif
        @if ($visitor->photo_uploaded_at) · photo taken {{ $visitor->photo_uploaded_at->format('M j, Y H:i') }} @else · no photo yet (taken in the app when the account is created) @endif
      </div>
    </div>
  </div>
  <div class="right">
    <a class="btn btn-outline-neutral" href="{{ route('visitor.index') }}">Back to Visitor Management</a>
  </div>
</div>

<div class="panel" style="margin-bottom:20px;">
  <div class="panel-header"><h2>Profile</h2></div>
  <div class="row cols-4" style="margin-bottom:0;">
    <div><div class="stat-label">Date of Birth</div><div>{{ $visitor->date_of_birth->format('M d, Y') }} ({{ $visitor->date_of_birth->age }})</div></div>
    <div><div class="stat-label">Gender</div><div>{{ $visitor->gender ? ucfirst($visitor->gender) : 'Prefer not to say' }}</div></div>
    <div><div class="stat-label">Contact Number</div><div>{{ $visitor->contact_number }}</div></div>
    <div><div class="stat-label">Address</div><div>{{ $visitor->address ?? '—' }}</div></div>
  </div>
  @if ($visitor->emergency_contact_name || $visitor->emergency_contact_number)
  <div class="row" style="margin-top:12px;margin-bottom:0;">
    <div><div class="stat-label">Emergency Contact</div><div>{{ $visitor->emergency_contact_name ?? '—' }} {{ $visitor->emergency_contact_number ? '('.$visitor->emergency_contact_number.')' : '' }}</div></div>
  </div>
  @endif
  @if ($showSignUpHints && ($visitor->relationship_hint || $visitor->intended_pdl_name))
  {{-- Typed by the visitor; a search hint only. Link the PDL with "Add PDL Relationship" below. --}}
  <div class="row cols-2" style="margin-top:12px;margin-bottom:0;">
    @if ($visitor->relationship_hint)
      <div><div class="stat-label">Relationship Hint (from registration)</div><div>{{ $visitor->relationship_hint }}</div></div>
    @endif
    @if ($visitor->intended_pdl_name)
      <div><div class="stat-label">PDL Name Given at Registration (unverified)</div><div>{{ $visitor->intended_pdl_name }}</div></div>
    @endif
  </div>
  @endif
  @if ($visitor->hasGuardianDetails())
  <div class="row cols-3" style="margin-top:16px;margin-bottom:0;">
    <div><div class="stat-label">Guardian Full Name (from registration)</div><div>{{ $visitor->guardian_full_name ?: '—' }}</div></div>
    <div><div class="stat-label">Guardian's Relationship to Visitor</div><div>{{ $visitor->guardian_relationship ?: '—' }}</div></div>
    <div><div class="stat-label">Guardian Contact Number</div><div>{{ $visitor->guardian_contact_number ?: '—' }}</div></div>
  </div>
  @endif
</div>

{{-- ================= WALK-IN ASSESSMENT ================= --}}
@if ($visitor->isWalkIn() && ($assessment = $visitor->walkInAssessments->first()))
  @php
    $options = \App\Models\WalkInAssessment::OPTIONS;
    $checks = app(\App\Services\WalkInService::class)->checks($visitor);
    // The decision is made once: locked when Approved or Rejected (or a visit is booked).
    $locked = $assessment->visit_request_id !== null || $assessment->isDecided();
    // Live checks until the decision; then what was saved with it.
    $auto = fn ($field) => $locked && $assessment->{$field} ? $assessment->{$field} : $checks[$field];
    $value = fn ($field) => old($field, $assessment->{$field});
    $tone = fn ($v) => in_array($v, ['verified', 'yes'], true) ? 'active' : ($v === 'no' || $v === 'not_found' ? 'rejected' : 'transferred');
    $statusBadge = fn ($status) => ['verified' => 'active', 'rejected' => 'rejected'][$status] ?? 'transferred';
    $decisionBadge = ['approved' => 'active', 'declined' => 'rejected'][$assessment->decision] ?? 'transferred';
    $linkedNames = $checks['linkedPdls']->pluck('full_name')->join(', ');
  @endphp
  <div class="panel" id="walk-in" style="margin-bottom:20px;">
    <div class="panel-header">
      <h2>Walk-in Assessment</h2>
      <span class="badge {{ $decisionBadge }}"><span class="dot"></span>{{ $assessment->label('decision') }}</span>
    </div>

    <div class="row cols-3" style="margin-bottom:16px;">
      <div><div class="stat-label">Visitor Type</div><div>Walk-In</div></div>
      <div><div class="stat-label">Registered at the Front Desk by</div><div>{{ $visitor->walkInRegisteredBy?->listName() ?? '—' }} · {{ $visitor->created_at?->format('M j, Y H:i') }}</div></div>
      <div><div class="stat-label">Purpose of Visit</div><div>{{ $assessment->visit_purpose }}</div></div>
      <div><div class="stat-label">PDL Name Given</div><div>{{ $visitor->intended_pdl_name ?: '—' }}</div></div>
      <div><div class="stat-label">PDL ID Number Given</div><div>{{ $visitor->intended_pdl_number ?: '—' }}</div></div>
      <div><div class="stat-label">Relationship Given</div><div>{{ $visitor->relationship_hint ?: '—' }}</div></div>
      <div><div class="stat-label">PDL Selected by the Front Desk</div><div>{{ $assessment->pdl ? $assessment->pdl->listName().' ('.$assessment->pdl->pdl_number.')' : '—' }}</div></div>
      <div><div class="stat-label">Requested Visit (Booked on Approval)</div><div>{{ $assessment->requestedVisitLabel() ?? 'Not chosen yet' }}</div>@foreach ($assessment->extraVisitLabels() as $label)<div>{{ $label }}</div>@endforeach</div>
    </div>

    {{-- 1. Checks the system fills in --}}
    <h3 style="margin:0 0 8px;font-size:14px;">Automatic Checks</h3>
    <table style="margin-bottom:16px;">
      <thead><tr><th style="width:170px;">Check</th><th style="width:130px;">Status</th><th>Remarks</th></tr></thead>
      <tbody>
        <tr>
          <td><strong>PDL Verification</strong></td>
          <td><span class="badge {{ $tone($auto('pdl_verification')) }}"><span class="dot"></span>{{ $options['pdl_verification'][$auto('pdl_verification')] ?? '—' }}</span></td>
          <td class="muted-cell">
            @if ($checks['linkedPdls']->isNotEmpty())
              Linked to {{ $checks['linkedPdls']->map(fn ($p) => "{$p->listName()} ({$p->pdl_number})")->join(', ') }}.
            @elseif ($checks['matches']->count() === 1)
              @php $match = $checks['matches']->first(); @endphp
              Matches {{ $match->listName() }} ({{ $match->pdl_number }}, {{ ucfirst($match->custody_status) }}).
              Linked automatically as {{ \App\Models\VisitorPdlRelationship::TYPE_LABELS[$assessment->relationship_type] ?? 'the given relationship' }} once every document is approved.
            @elseif ($checks['matches']->isNotEmpty())
              Several PDLs match the name or number given.
            @else
              No PDL matches "{{ $visitor->intended_pdl_name }}"{{ $visitor->intended_pdl_number ? ' / '.$visitor->intended_pdl_number : '' }}. The Front Desk selects the PDL.
            @endif
          </td>
        </tr>
        <tr>
          <td><strong>Visitor Eligibility</strong></td>
          <td><span class="badge {{ $tone($auto('visitor_eligibility')) }}"><span class="dot"></span>{{ $options['visitor_eligibility'][$auto('visitor_eligibility')] ?? '—' }}</span></td>
          <td class="muted-cell">
            Account {{ $visitor->verification_status === 'verified' ? 'approved' : 'not approved yet' }} ·
            ID {{ $visitor->hasVerifiedId() ? 'verified' : 'not verified yet' }} ·
            @if ($checks['flagged'] && ($walkInFlag = $visitor->longestActiveFlag()))
              <strong>Flagged: {{ $walkInFlag->typeLabel() }}</strong> ({{ $walkInFlag->durationLabel() }}),
              by {{ $walkInFlag->flaggedBy?->listName() ?? '—' }} on {{ $walkInFlag->created_at?->format('M j, Y') }}{{ $walkInFlag->description ? ': '.\Illuminate\Support\Str::limit($walkInFlag->description, 120) : '' }}.
              <a href="#flags" style="font-weight:700;">See flag</a>
            @elseif ($visitor->hasReviewHold())
              <strong>On hold:</strong> a Front Desk incident report is waiting for review.
              <a href="#flags" style="font-weight:700;">See report</a>
            @else
              No active flags
            @endif
          </td>
        </tr>
        <tr>
          <td><strong>Authorized Visitor</strong></td>
          <td><span class="badge {{ $tone($auto('authorized_visitor')) }}"><span class="dot"></span>{{ $options['authorized_visitor'][$auto('authorized_visitor')] ?? '—' }}</span></td>
          <td class="muted-cell">
            @if ($auto('authorized_visitor') === 'yes')
              Relationship to {{ $linkedNames }} approved: every requirement was checked.
            @elseif ($auto('authorized_visitor') === 'no')
              The relationship was rejected.
            @else
              Not approved yet. It is approved automatically once every document and the valid ID are approved.
            @endif
          </td>
        </tr>
      </tbody>
    </table>

    {{-- 2. Every file the visitor gave --}}
    @php
      $claimed = \App\Models\VisitorPdlRelationship::TYPE_LABELS[$assessment->relationship_type] ?? $visitor->relationship_hint;
      $relationshipTag = function ($doc) use ($claimed) {
          return $doc->relationship
              ? $doc->relationship->relationshipLabel().' · '.($doc->relationship->pdl?->listName() ?? 'PDL')
              : $claimed.' · not linked yet';
      };
    @endphp
    <h3 style="margin:0 0 4px;font-size:14px;">Files to Review <span class="count-chip">{{ $checks['pendingFiles'] }} waiting</span></h3>
    <p class="field-hint" style="margin:0 0 8px;">
      Open each file. Check the names and details match the visitor ({{ $visitor->full_name }})
      and the PDL{{ $linkedNames ? " ({$linkedNames})" : ($visitor->intended_pdl_name ? " ({$visitor->intended_pdl_name})" : '') }},
      e.g. that the marriage certificate names both of them, and that nothing looks altered.
    </p>
    <table style="margin-bottom:16px;">
      <thead><tr><th>File</th><th>Relationship</th><th>Status</th><th>Remarks</th><th>Actions</th></tr></thead>
      <tbody>
        <tr>
          <td>Photo of the Visitor</td>
          <td><span class="badge released"><span class="dot"></span>Identity</span></td>
          <td><span class="badge {{ $visitor->photo_path ? 'active' : 'rejected' }}"><span class="dot"></span>{{ $visitor->photo_path ? 'Taken' : 'Missing' }}</span></td>
          <td class="muted-cell">Taken at the Front Desk. Compare it with the ID.</td>
          <td>@if ($visitor->photo_path)<a class="row-action" href="{{ route('visitor.photo', $visitor->visitor_id) }}" target="_blank" rel="noopener">View</a>@endif</td>
        </tr>
        @foreach ($checks['ids'] as $doc)
          <tr>
            <td>{{ $doc->typeLabel() }} · {{ filled($doc->id_number) && strtoupper($doc->id_number) !== 'PENDING' ? $doc->id_number : 'No number given' }}</td>
            <td><span class="badge released"><span class="dot"></span>Identity</span></td>
            <td><span class="badge {{ $statusBadge($doc->verification_status) }}"><span class="dot"></span>{{ $doc->verification_status === 'superseded' ? 'Set aside' : ucfirst($doc->verification_status) }}</span></td>
            <td class="muted-cell">
              @if ($doc->verification_status === 'rejected') {{ $doc->rejection_reason ?: 'Rejected.' }}
              @elseif ($doc->verification_status === 'verified') Verified by {{ $doc->verifiedBy?->listName() ?? 'staff' }}
              @else Check it matches the visitor's photo and details.
              @endif
            </td>
            <td>
              <div style="display:flex;gap:8px;align-items:flex-start;">
                @if ($doc->file_path)
                  <a class="row-action" href="{{ route('visitor.ids.file', [$visitor->visitor_id, $doc->visitor_id_doc_id]) }}" target="_blank" rel="noopener">View</a>
                @endif
              </div>
            </td>
          </tr>
        @endforeach
        @foreach ($checks['documents'] as $doc)
          <tr>
            <td>{{ $doc->label() }}@include('partials.document-duplicates', ['doc' => $doc])</td>
            <td><span class="badge {{ $doc->relationship ? 'detained' : 'released' }}"><span class="dot"></span>{{ $relationshipTag($doc) }}</span></td>
            <td><span class="badge {{ $statusBadge($doc->status) }}"><span class="dot"></span>{{ ucfirst($doc->status) }}</span></td>
            <td class="muted-cell">
              @if ($doc->status === 'rejected') {{ $doc->rejection_reason ?: 'Rejected.' }}
              @elseif ($doc->status === 'verified') Verified by {{ $doc->reviewedBy?->listName() ?? 'staff' }}
              @else Check the names on it match the visitor and the PDL.
              @endif
            </td>
            <td>
              <div style="display:flex;gap:8px;align-items:flex-start;">
                <a class="row-action" href="{{ route('relationship-documents.file', $doc->document_id) }}" target="_blank" rel="noopener">View</a>
              </div>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>

    {{-- 3. The decision, made at the Front Desk --}}
    <p class="muted-cell" style="margin:0 0 12px;">
      @if ($locked)
        This walk-in was {{ $assessment->label('decision') }} at the Front Desk{{ $assessment->visit_request_id ? ' and its visit was booked' : '' }}. The decision is final;
        for another visit, the Front Desk records a new arrival.
      @else
        Waiting for the Front Desk's decision. The Front Desk checks the original ID and documents and approves or rejects walk-ins.
      @endif
    </p>
    <div class="row cols-3" style="margin-bottom:12px;">
      <div><div class="stat-label">Walk-In Decision</div><div>{{ $assessment->label('decision') }}</div></div>
      <div><div class="stat-label">Reason for Walk-In</div><div>{{ $assessment->processed_at ? ($assessment->walk_in_reason ?: '—') : '—' }}</div></div>
      <div><div class="stat-label">Officer Remarks</div><div>{{ $assessment->remarks ?: '—' }}</div></div>
      <div><div class="stat-label">Processed By</div><div>{{ $assessment->processedBy?->listName() ?? 'Not yet processed' }}</div></div>
      <div><div class="stat-label">Date and Time Processed</div><div>{{ $assessment->processed_at?->format('M j, Y H:i') ?? '—' }}</div></div>
    </div>
  </div>
@endif

{{-- ================= ACCOUNT REVIEW ================= --}}
{{-- Only while there is something to do; an approved account's status, email and date are in the header. --}}
{{-- Walk-ins are approved at the Front Desk, with their walk-in assessment. --}}
@if ($reviewStatus !== 'verified' && ! $visitor->isWalkIn())
<div class="panel" style="margin-bottom:20px;">
  <div class="panel-header"><h2>Account Review</h2></div>
  <div class="row cols-3" style="margin-bottom:0;">
    <div>
      <div class="stat-label">Review Status</div>
      <span class="badge {{ $visitor->verification_status === 'verified' ? 'active' : ($visitor->verification_status === 'rejected' ? 'rejected' : 'transferred') }}">
        <span class="dot"></span>{{ ['verified' => 'APPROVED', 'rejected' => 'RETURNED'][$visitor->verification_status] ?? strtoupper($visitor->verification_status) }}
      </span>
    </div>
    <div>
      <div class="stat-label">Email</div>
      <div>{{ $visitor->account?->email ?? '—' }} {{ $visitor->account?->email_verified_at ? '(verified)' : '(not verified yet)' }}</div>
    </div>
    <div>
      <div class="stat-label">Reviewed</div>
      <div>{{ $visitor->verified_at ? $visitor->verified_at->format('M d, Y H:i') : '—' }}</div>
    </div>
  </div>
  @if ($visitor->verification_status === 'rejected' && $visitor->rejection_reason)
    <div class="row" style="margin-top:16px;margin-bottom:0;">
      <div><div class="stat-label">What the visitor was asked to fix</div><div>{{ $visitor->rejection_reason }}</div></div>
    </div>
  @endif

  <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-start;margin-top:16px;">
    @if ($visitor->verification_status !== 'verified')
      <form method="POST" action="{{ route('visitor.approve', $visitor->visitor_id) }}"
            data-confirm="Approve {{ $visitor->full_name }}? This approves their ID, documents, account and PDL relationship together."
            data-confirm-title="Approve visitor" data-confirm-ok="Approve">
        @csrf
        @php
          $usableId = $visitor->idDocuments->whereIn('verification_status', ['pending', 'verified'])->isNotEmpty();
          $hasLink = $visitor->isWalkIn() || $visitor->relationships->contains(fn ($r) => $r->verification_status !== 'rejected');
          // Rejected items not replaced yet, and duplicate IDs: the final Approve is refused.
          $corrections = $visitor->itemReviewState()['needsReplacement'];
        @endphp
        @if (! $usableId)
          <button class="btn btn-blue" type="submit" disabled style="opacity:.45;cursor:not-allowed;" title="The visitor has to upload a government ID first">Approve Visitor</button>
          <div class="field-hint" style="margin-top:6px;">Waiting for the visitor to upload a government ID.</div>
        @elseif ($corrections !== [])
          <button class="btn btn-blue" type="submit" disabled style="opacity:.45;cursor:not-allowed;" title="Still needed: {{ implode(', ', $corrections) }}">Approve Visitor</button>
          <div class="field-hint" style="margin-top:6px;">Still needed before approving: {{ implode(', ', $corrections) }}.</div>
        @elseif (! $hasLink)
          <a class="btn btn-blue" href="{{ route('account-reviews.index') }}">Approve in the Review Queue</a>
          <div class="field-hint" style="margin-top:6px;">Confirm the PDL they will visit on their Review Queue card, or add the PDL relationship below, then approve.</div>
        @else
          <button class="btn btn-blue" type="submit">Approve Visitor</button>
          <div class="field-hint" style="margin-top:6px;">Approves the ID, documents and PDL relationship together with the account.</div>
        @endif
      </form>
    @endif
  </div>
</div>
@endif

{{-- ================= IDENTITY VERIFICATION ================= --}}
<div class="panel" id="identity" style="margin-bottom:20px;">
  <div class="panel-header"><h2>Identity Documents</h2></div>

  {{-- Approved visitor: replacements staff asked for (each with Reject), then Accept replacements. --}}
  @if ($visitor->isVerified())
    @include('partials.replacements-review', ['visitor' => $visitor, 'compact' => false])
  @endif

  @php
    $pendingIdRows = $visitor->idDocuments->where('verification_status', 'pending');
    // Request replacement only on the current (newest) ID; older ones are history.
    $currentIdRow = $visitor->currentGovernmentId()?->visitor_id_doc_id;
  @endphp
  @if ($visitor->idDocuments->isEmpty() && ! $visitor->photo_path)
    <p class="empty-note">No ID documents uploaded yet.</p>
  @else
    @if ($pendingIdRows->count() > 1)
      <div class="elig-note is-warn" style="margin:0 0 10px;">{{ $pendingIdRows->count() }} government IDs are waiting. Approve uses the newest one; the older ones are set aside (kept, not approved).</div>
    @endif
    <div class="table-scroll">
    <table>
      <thead><tr><th>Type</th><th>ID Number</th><th>Status</th><th>Expiry</th><th>Reviewed By</th><th></th></tr></thead>
      <tbody>
        @if ($visitor->photo_path)
          {{-- The visitor's own photo: reject only (approved with the account). --}}
          @php $photoStatus = $visitor->photo_status; @endphp
          <tr>
            <td>Visitor Photo</td>
            <td class="muted-cell">
              Taken {{ $visitor->photo_uploaded_at?->format('M j, Y H:i') ?? '—' }}
              @if ($photoStatus === 'rejected' && $visitor->photo_rejection_reason)
                <div style="color:var(--red);">Rejected: {{ $visitor->photo_rejection_reason }}</div>
              @elseif ($photoStatus === 'pending' && $visitor->photo_rejection_reason)
                <div>Retaken after: {{ $visitor->photo_rejection_reason }}</div>
              @endif
            </td>
            <td>
              <span class="badge {{ $photoStatus === 'verified' ? 'active' : ($photoStatus === 'rejected' ? 'rejected' : 'transferred') }}">
                <span class="dot"></span>{{ ['verified' => 'APPROVED', 'rejected' => 'REJECTED', 'pending' => 'NOT CHECKED YET'][$photoStatus] ?? '—' }}
              </span>
            </td>
            <td class="muted-cell">—</td>
            <td class="muted-cell">{{ $photoStatus !== 'pending' ? ($visitor->photoReviewedBy?->listName() ?? '—') : '—' }}</td>
            <td>
              <div style="display:flex;gap:8px;align-items:flex-start;">
                <a class="row-action" href="{{ route('visitor.photo', $visitor->visitor_id) }}" target="_blank" rel="noopener">View</a>
                {{-- A walk-in's photo is retaken at the Front Desk. --}}
                @if ($visitor->isVerified() && in_array($photoStatus, ['pending', 'verified'], true) && ! $visitor->isWalkIn())
                  @include('partials.item-reject', ['action' => route('visitor.photo.reject', $visitor->visitor_id), 'label' => 'photo', 'approved' => $photoStatus === 'verified', 'compact' => false])
                @endif
              </div>
            </td>
          </tr>
        @endif
        @foreach ($visitor->idDocuments as $doc)
        <tr>
          <td>{{ $doc->typeLabel() }}</td>
          {{-- 'PENDING' is stored when the visitor gave no number; it is not an ID number. --}}
          <td class="muted-cell">{{ filled($doc->id_number) && strtoupper($doc->id_number) !== 'PENDING' ? $doc->id_number : 'No number given' }}</td>
          <td>
            <span class="badge {{ $doc->verification_status === 'verified' ? 'active' : ($doc->verification_status === 'rejected' ? 'rejected' : ($doc->verification_status === 'superseded' ? 'released' : 'transferred')) }}">
              <span class="dot"></span>{{ ['verified' => 'APPROVED', 'pending' => 'NOT CHECKED YET', 'superseded' => 'SET ASIDE'][$doc->verification_status] ?? strtoupper($doc->verification_status) }}
            </span>
            @if (in_array($doc->verification_status, ['rejected', 'superseded'], true) && $doc->rejection_reason)
              <div class="muted-cell" style="margin-top:2px;">{{ $doc->rejection_reason }}</div>
            @endif
          </td>
          <td>
            @if (in_array($doc->verification_status, ['pending', 'verified'], true))
              @include('partials.id-expiry', ['doc' => $doc, 'visitor' => $visitor, 'editable' => $doc->visitor_id_doc_id === $currentIdRow])
            @else
              <span class="muted-cell">—</span>
            @endif
          </td>
          <td class="muted-cell">{{ $doc->verifiedBy?->listName() ?? '—' }}</td>
          <td>
            <div style="display:flex;gap:8px;">
              @if ($doc->file_path)
                <a class="row-action" href="{{ route('visitor.ids.file', [$visitor->visitor_id, $doc->visitor_id_doc_id]) }}" target="_blank" rel="noopener">View ID</a>
              @endif
              {{-- Reject only: IDs are approved with the account (or Accept replacements). --}}
              {{-- Approved accounts only: before approval, items go back with Return's checklist. --}}
              @if ($visitor->isVerified() && in_array($doc->verification_status, ['pending', 'verified'], true) && $doc->visitor_id_doc_id === $currentIdRow)
                @include('partials.item-reject', ['action' => route('visitor.ids.reject', [$visitor->visitor_id, $doc->visitor_id_doc_id]), 'label' => $doc->typeLabel(), 'approved' => $doc->verification_status === 'verified', 'compact' => false])
              @endif
            </div>
          </td>
        </tr>
        @endforeach
      </tbody>
    </table>
    </div>
  @endif
</div>

{{-- ================= RELATIONSHIP VERIFICATION ================= --}}
<div class="panel" id="relationships" style="margin-bottom:20px;">
  <div class="panel-header"><h2>Relationships to PDLs</h2></div>

  @if ($visitor->relationships->isEmpty())
    <p class="empty-note">No PDL relationships registered for this visitor yet.</p>
  @else
    <div class="table-scroll">
    <table>
      <thead><tr><th>PDL</th><th>Relationship</th><th>Priority</th><th>Status</th><th></th></tr></thead>
      <tbody>
        @foreach ($visitor->relationships as $rel)
        @php
          $relRequirements = \App\Services\RelationshipRequirements::for($rel);
          // Ready once only documents waiting for review are left: Approve approves them too.
          $relReady = \App\Services\RelationshipApproval::ready($relRequirements);
          $relBlockers = \App\Services\RelationshipApproval::blockers($relRequirements);
          // An approved relationship is finished: its requirements (and Reject) fold into one line.
          $relApproved = $rel->verification_status === 'verified';
          $relMet = collect($relRequirements)->where('status', 'met')->count();
        @endphp
        <tr>
          <td>
            @if ($rel->pdl)
              <a href="{{ route('pdl.show', $rel->pdl->pdl_id) }}" style="color:var(--text);text-decoration:none;font-weight:600;">
                {{ $rel->pdl->listName() }}
              </a>
            @else
              <span class="muted-cell">PDL not found</span>
            @endif
          </td>
          <td class="muted-cell">{{ $rel->relationshipLabel() }}</td>
          <td>
            @if ($rel->isHighPriority())
              <span class="pill" style="background:var(--blue-bg);color:var(--blue);">HIGH PRIORITY</span>
            @else
              <span class="muted-cell">Needs approval</span>
            @endif
          </td>
          <td>
            <span class="badge {{ $rel->verification_status === 'verified' ? 'active' : ($rel->verification_status === 'rejected' ? 'rejected' : 'transferred') }}">
              <span class="dot"></span>{{ strtoupper($rel->verification_status === 'verified' ? 'approved' : $rel->verification_status) }}
            </span>
          </td>
          <td>
            <div style="display:flex;gap:8px;">
              {{-- Only a pending relationship: a rejected one is reopened by a new Add Another PDL request. --}}
              @if ($rel->verification_status === 'pending')
                @include('visitor.partials.relationship-approve', ['rel' => $rel])
              @endif
              {{-- Pending: Approve or Return (what to fix). Approved: Revoke Approval sits in the folded details below. --}}
              @if ($rel->verification_status === 'pending')
                @include('visitor.partials.relationship-return', ['rel' => $rel])
              @elseif ($relApproved)
                <span class="muted-cell">{{ $relMet }} of {{ count($relRequirements) }} met</span>
              @endif
            </div>
          </td>
        </tr>
        <tr class="req-row">
          <td colspan="5">
            @if ($relApproved)
              <details>
                <summary class="row-action" style="cursor:pointer;">Show requirements and files</summary>
                <div style="margin-top:10px;">
                  @include('partials.relationship-requirements', ['relationship' => $rel, 'items' => $relRequirements])
                  <div style="margin-top:10px;">
                    @include('visitor.partials.relationship-reject', ['rel' => $rel])
                  </div>
                </div>
              </details>
            @else
              @include('partials.relationship-requirements', ['relationship' => $rel, 'items' => $relRequirements])
            @endif
          </td>
        </tr>
        @endforeach
      </tbody>
    </table>
    </div>
  @endif

  @include('partials.registration-documents', ['visitor' => $visitor])

  <details style="margin-top:14px;" {{ $errors->hasAny(['pdl_id', 'relationship_type', 'has_children_together']) && ! old('schedule_id') ? 'open' : '' }}>
    <summary class="row-action" style="cursor:pointer;">Add PDL Relationship</summary>
    @if ($relatablePdls->isEmpty())
      <p class="empty-note" style="margin-top:12px;">No other PDLs are available to relate to this visitor.</p>
    @else
      <form method="POST" action="{{ route('visitor.relationships.store', $visitor->visitor_id) }}" style="margin-top:12px;"
            data-confirm="Add this PDL relationship for {{ $visitor->full_name }}? It starts as pending until its requirements are met."
            data-confirm-title="Add relationship" data-confirm-ok="Add">
        @csrf
        <div class="row cols-3">
          @php
            // Re-select the PDL after a failed submit (not the assign-visit form's pdl_id).
            $preselected = ! old('schedule_id') && old('pdl_id') ? $relatablePdls->firstWhere('pdl_id', (int) old('pdl_id')) : null;
          @endphp
          <div class="field-m pdl-search" data-pdl-search data-url="{{ route('visitor.relatable-pdls', $visitor->visitor_id) }}">
            <label for="pdlSearchInput">PDL</label>
            <input type="hidden" name="pdl_id" value="{{ $preselected?->pdl_id }}" data-pdl-id>
            <div class="pdl-search-box">
              <input type="text" id="pdlSearchInput" name="pdl_search" autocomplete="off" data-label="PDL"
                     role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="pdlSearchResults"
                     placeholder="Search name, alias, PDL number or ID"
                     value="{{ $preselected ? $preselected->listName() . ' (' . $preselected->pdl_number . ')' : '' }}">
              <ul class="pdl-search-results" id="pdlSearchResults" role="listbox" hidden></ul>
            </div>
            <p class="field-hint" data-pdl-hint>Type at least 1 character, then pick the PDL from the list.</p>
          </div>
          <div class="field-m">
            <label>Relationship Type</label>
            <select name="relationship_type" required data-rel-type>
              <option value="">— Select type —</option>
              @foreach (\App\Models\VisitorPdlRelationship::RELATIONSHIP_TYPES as $type)
                <option value="{{ $type }}" {{ old('relationship_type') === $type ? 'selected' : '' }}>{{ \App\Models\VisitorPdlRelationship::TYPE_LABELS[$type] }}</option>
              @endforeach
            </select>
          </div>
          <div class="field-m">
            <label>Children together (live-in partners)</label>
            <select name="has_children_together" data-children-select>
              <option value="">Not recorded yet</option>
              <option value="1" {{ old('has_children_together') === '1' ? 'selected' : '' }}>Has children together</option>
              <option value="0" {{ old('has_children_together') === '0' ? 'selected' : '' }}>No children together</option>
            </select>
          </div>
        </div>
        <div class="muted-cell" style="margin-bottom:12px;font-size:12px;">
          Only direct relationships can visit. Friends and non-relatives are not allowed; extended relatives need official authorization.
          Spouse, parent and legal guardian get high priority automatically. The relationship starts as pending, and the visitor
          then uploads the required documents from the app.
        </div>
        <button class="btn btn-blue" type="submit">Add Relationship</button>
      </form>
    @endif
  </details>
</div>

@include('partials.pdl-search-script')

{{-- ================= RECENT VISITS (pending requests are listed at the top) ================= --}}
@if ($otherVisits->isNotEmpty())
<div class="panel" style="margin-bottom:20px;">
  <div class="panel-header"><h2>Recent Visits</h2></div>
  <div class="table-scroll">
  <table>
    <thead><tr><th>PDL</th><th>Schedule</th><th>Status</th><th>Assigned</th></tr></thead>
    <tbody>
      @foreach ($otherVisits as $vr)
      <tr>
        <td>{{ $vr->pdl?->listName() ?? '—' }}</td>
        <td class="muted-cell">
          @if ($vr->schedule)
            {{ $vr->schedule->schedule_date->format('M d, Y') }}
            · {{ ($vr->sessionSchedules->isNotEmpty() ? $vr->sessionSchedules : collect([$vr->schedule]))->map(fn ($s) => substr($s->time_slot_start, 0, 5).'–'.substr($s->time_slot_end, 0, 5))->implode(' and ') }}
            @if ($vr->sessionSchedules->count() > 1)
              (whole day)
            @endif
          @else
            —
          @endif
        </td>
        <td>
          {{-- `assigned` is a visitor-submitted request awaiting staff review. --}}
          <span class="badge transferred"><span class="dot"></span>{{ $vr->status === 'assigned' ? 'AWAITING REVIEW' : strtoupper(str_replace('_', ' ', $vr->status)) }}</span>
        </td>
        <td class="muted-cell">{{ optional($vr->assigned_at)->format('M d, Y') ?? '—' }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>
  </div>
</div>
@endif

{{-- ================= VISITOR HISTORY / FLAGS ================= --}}
<div class="panel" id="flags">
  <div class="panel-header">
    <h2>Flags</h2>
    @if ($visitor->flags->isEmpty())
      <span class="muted-cell">None — clean history.</span>
    @endif
  </div>

  @php
    $activeViolations = $visitor->flags->filter(fn ($f) => $f->isActive());
    $pendingReports = $visitor->flags->filter(fn ($f) => $f->isPendingReview());
    $reviewedFlags = $visitor->flags->reject(fn ($f) => $f->isPendingReview());
  @endphp

  {{-- Front Desk reports waiting for a decision. Confirm makes it a flag in
       force; Dismiss sets it aside (never counts toward the limit). --}}
  @foreach ($pendingReports as $report)
    <div class="elig-note is-warn pending-report" id="report-{{ $report->flag_id }}" style="margin:0 0 14px;">
      <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center;">
        <strong>Incident report: {{ $report->typeLabel() }}</strong>
        <span class="badge {{ $report->statusBadge() }}"><span class="dot"></span>{{ $report->statusLabel() }}</span>
      </div>
      <p style="margin:6px 0 0;">
        Reported by {{ $report->flaggedBy?->listName() ?? '—' }} on {{ $report->created_at?->format('M j, Y H:i') }}
        @if ($report->relatedVisit)
          · Visit #{{ $report->relatedVisit->visit_request_id }}
          ({{ $report->relatedVisit->schedule?->schedule_date?->format('M j, Y') ?? '—' }}, PDL {{ $report->relatedVisit->pdl?->full_name ?? '—' }})
        @endif
      </p>
      <p style="margin:6px 0 0;"><strong>What happened:</strong> {{ $report->description }}</p>
      @if ($report->action_taken)
        <p style="margin:4px 0 0;"><strong>Action at the gate:</strong> {{ $report->action_taken }}</p>
      @endif
      @if ($report->isHold())
        <p style="margin:6px 0 0;">The visitor's account is <strong>on hold</strong> until this is reviewed or the hold is released: no new bookings and no entry at the gate. Booked visits and QR passes are kept.</p>
      @endif

      {{-- Hold: an officer's decision with a reason (recorded in the history). --}}
      <form method="POST" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;"
            action="{{ $report->isHold() ? route('visitor.flags.release-hold', [$visitor->visitor_id, $report->flag_id]) : route('visitor.flags.hold', [$visitor->visitor_id, $report->flag_id]) }}"
            data-confirm="{{ $report->isHold() ? 'Release the hold? The visitor can book and enter again while the report is still reviewed.' : 'Put the account on hold? The visitor cannot book or enter until it is released or the report is reviewed. Booked visits are kept.' }}"
            data-confirm-title="{{ $report->isHold() ? 'Release hold' : 'Place hold' }}" data-confirm-ok="{{ $report->isHold() ? 'Release' : 'Place hold' }}">
        @csrf
        <div class="field-m" style="flex:1;min-width:220px;">
          <label for="hold-reason-{{ $report->flag_id }}">{{ $report->isHold() ? 'Reason for releasing the hold (internal)' : 'Reason for the hold (internal)' }}</label>
          <input id="hold-reason-{{ $report->flag_id }}" type="text" name="reason" required minlength="10" maxlength="500"
                 placeholder="{{ $report->isHold() ? 'e.g. Item verified as allowed by the duty officer.' : 'e.g. Blade found; hold until the report is reviewed.' }}">
        </div>
        <button class="btn" type="submit">{{ $report->isHold() ? 'Release Hold' : 'Place Hold' }}</button>
      </form>

      <div class="row cols-2" style="margin-top:12px;">
        <form method="POST" action="{{ route('visitor.flags.confirm', [$visitor->visitor_id, $report->flag_id]) }}"
              data-confirm="Confirm this report? It becomes a violation on record and the visitor's covered upcoming visits are cancelled."
              data-confirm-title="Confirm report" data-confirm-ok="Confirm" data-confirm-danger>
          @csrf
          <div class="field-m">
            <label for="confirm-duration-{{ $report->flag_id }}">How long?</label>
            <select id="confirm-duration-{{ $report->flag_id }}" name="duration" required>
              @foreach (\App\Models\VisitorFlag::DURATIONS as $value => $label)
                <option value="{{ $value }}" @selected((string) $value === '30')>{{ $label }}</option>
              @endforeach
            </select>
          </div>
          <div class="field-m" style="margin-top:8px;">
            <label for="confirm-summary-{{ $report->flag_id }}">What the visitor sees (optional)</label>
            <textarea id="confirm-summary-{{ $report->flag_id }}" name="visitor_summary" maxlength="500"
                      placeholder="e.g. You attempted to bring a prohibited item into the facility."></textarea>
            <p class="field-hint">Shown in the visitor's app. The description above, the action taken and officer names are never shown.</p>
          </div>
          <button class="btn btn-blue" type="submit" style="margin-top:8px;">Confirm Report</button>
        </form>

        <form method="POST" action="{{ route('visitor.flags.dismiss', [$visitor->visitor_id, $report->flag_id]) }}"
              data-confirm="Dismiss this report? It will not count toward the violation limit and the visitor will not see it."
              data-confirm-title="Dismiss report" data-confirm-ok="Dismiss">
          @csrf
          <div class="field-m">
            <label for="dismiss-note-{{ $report->flag_id }}">Reason for dismissing (internal)</label>
            <textarea id="dismiss-note-{{ $report->flag_id }}" name="review_note" required minlength="10" maxlength="500"
                      placeholder="e.g. Item was allowed; warning given at the gate."></textarea>
          </div>
          <button class="btn" type="submit" style="margin-top:8px;">Dismiss Report</button>
        </form>
      </div>
    </div>
  @endforeach
  @if ($visitor->isBarredFromVisitation())
    <div class="alert error violation-block-note" role="alert" style="margin-bottom:14px;">
      <strong>{{ $visitor->full_name }} can no longer visit.</strong>
      This visitor has {{ $visitor->violationCount() }} violations counted (the limit is {{ \App\Models\VisitorFlag::BAR_AFTER_VIOLATIONS }}),
      so every booking is refused and every visit request is automatically rejected, even after the violations are resolved or expire.
      Only the Warden can lift a permanent bar.
    </div>
  @elseif ($activeViolations->isNotEmpty())
    <div class="alert error violation-block-note" role="alert" style="margin-bottom:14px;">
      <strong>{{ $visitor->full_name }} will be automatically rejected from visitation.</strong>
      Violations on record:
      <ul style="margin:6px 0 0 18px;">
        @foreach ($activeViolations as $violation)
          <li>{{ $violation->typeLabel() }} — {{ $violation->durationLabel() }}</li>
        @endforeach
      </ul>
      New bookings are refused and visit requests are rejected while a violation applies. Resolve it, or wait until it ends, to allow visits again.
      At {{ \App\Models\VisitorFlag::BAR_AFTER_VIOLATIONS }} violations counted ({{ $visitor->violationCount() }} so far), the visitor can no longer visit at all.
    </div>
  @endif

  @if ($visitor->bar_lifted_at)
    <p class="muted-cell" style="margin:0 0 14px;">
      The Warden lifted a permanent bar on {{ $visitor->bar_lifted_at->format('M j, Y') }}.
      {{ $visitor->violationCount() }} {{ \Illuminate\Support\Str::plural('violation', $visitor->violationCount()) }} counted since then
      ({{ $visitor->totalViolationCount() }} on record in total; earlier ones stay in the history but no longer count).
    </p>
  @endif

  @if ($reviewedFlags->isNotEmpty())
    <div class="table-scroll">
    <table>
      <thead><tr><th>Type</th><th>Description</th><th>Status</th><th>How Long</th><th>Flagged By</th><th>Reviewed By</th><th>Date</th><th></th></tr></thead>
      <tbody>
        @foreach ($reviewedFlags as $flag)
        <tr>
          <td>{{ $flag->typeLabel() }}</td>
          <td class="muted-cell">
            {{ $flag->description }}
            @if ($flag->action_taken)<br><span>Action at the gate: {{ $flag->action_taken }}</span>@endif
            @if ($flag->isDismissed() && $flag->review_note)<br><span>Dismissed: {{ $flag->review_note }}</span>@endif
          </td>
          <td>
            <span class="badge {{ $flag->statusBadge() }}">
              <span class="dot"></span>{{ $flag->statusLabel() }}
            </span>
          </td>
          <td class="muted-cell">{{ $flag->durationLabel() }}</td>
          <td class="muted-cell">{{ $flag->flaggedBy?->listName() ?? '—' }}</td>
          <td class="muted-cell">{{ $flag->reviewedBy?->listName() ?? '—' }}</td>
          <td class="muted-cell">{{ $flag->created_at->format('M d, Y') }}</td>
          <td>
            @if ($flag->status === 'active')
              <form method="POST" action="{{ route('visitor.flags.resolve', [$visitor->visitor_id, $flag->flag_id]) }}"
                    data-confirm="Mark this flag as resolved?" data-confirm-title="Resolve flag" data-confirm-ok="Resolve">
                @csrf
                <button type="submit" class="row-action">Resolve</button>
              </form>
            @endif
          </td>
        </tr>
        @endforeach
      </tbody>
    </table>
    </div>
  @endif

  {{-- Restriction history: every hold, release, review, revision and bar
       lift, kept forever (append-only). --}}
  @if ($visitor->restrictionActions->isNotEmpty())
    <details style="margin-top:14px;" id="restriction-history">
      <summary class="row-action" style="cursor:pointer;">Restriction history ({{ $visitor->restrictionActions->count() }})</summary>
      <div class="table-scroll" style="margin-top:8px;">
      <table>
        <thead><tr><th>When</th><th>Action</th><th>Record</th><th>By</th><th>Reason</th></tr></thead>
        <tbody>
          @foreach ($visitor->restrictionActions as $action)
          <tr>
            <td class="muted-cell">{{ $action->created_at?->format('M j, Y H:i') }}</td>
            <td>{{ $action->label() }}</td>
            <td class="muted-cell">{{ $action->flag?->typeLabel() ?? '—' }}</td>
            <td class="muted-cell">{{ $action->staff?->listName() ?? 'System' }}</td>
            <td class="muted-cell">{{ $action->reason }}</td>
          </tr>
          @endforeach
        </tbody>
      </table>
      </div>
    </details>
  @endif

  <details style="{{ $reviewedFlags->isNotEmpty() ? 'margin-top:14px;' : '' }}">
    <summary class="row-action" style="cursor:pointer;">Flag This Visitor</summary>
    @php
      // Same count as the bar (VisitorProfile::violationCount); a new flag
      // is dated now, so it always counts. Display only: rules unchanged.
      $flagCounted = $visitor->violationCount();
      $flagLimit = \App\Models\VisitorFlag::BAR_AFTER_VIOLATIONS;
      $flagWillBar = $flagCounted + 1 === $flagLimit;
    @endphp
    <form method="POST" action="{{ route('visitor.flags.store', $visitor->visitor_id) }}" style="margin-top:12px;"
          data-confirm="{{ $flagWillBar
              ? "This will be violation {$flagLimit} of {$flagLimit}: {$visitor->full_name} will be PERMANENTLY BARRED from visiting. Only the Warden can lift a permanent bar. Add the flag?"
              : "Flag {$visitor->full_name}? While the flag applies, the visitor is automatically rejected from visitation." }}"
          data-confirm-title="{{ $flagWillBar ? 'Flag and permanently bar' : 'Flag visitor' }}" data-confirm-ok="Add flag" data-confirm-danger>
      <p class="field-hint" data-flag-violation-count style="margin:0 0 8px;">
        Violations counted: <strong>{{ $flagCounted }} of {{ $flagLimit }}</strong>.
        @if ($flagCounted >= $flagLimit)
          This visitor is already permanently barred.
        @endif
      </p>
      @if ($flagWillBar)
        <p class="field-hint" data-flag-bar-warning role="alert" style="margin:0 0 10px;color:#b91c1c;font-weight:600;">
          Warning: this flag would be violation {{ $flagLimit }} of {{ $flagLimit }}. The visitor will be permanently barred from visiting.
        </p>
      @endif
      @csrf
      <div class="row cols-2">
        <div class="field-m">
          <label>Flag Type</label>
          <select name="flag_type" required>
            <option value="denied_visit">Denied Visit</option>
            <option value="disciplinary_issue">Disciplinary Issue</option>
            <option value="officer_conflict">Officer Conflict</option>
            <option value="rule_violation">Rule Violation</option>
            <option value="prohibited_item_attempt">Prohibited Item Attempt</option>
            <option value="disruptive_behavior">Disruptive Behavior</option>
            <option value="other">Other</option>
          </select>
        </div>
      </div>
      <div class="row">
        <div class="field-m">
          <label for="flag_description">What happened (internal — the visitor does not see this)</label>
          <textarea id="flag_description" name="description" required minlength="10" maxlength="1000">{{ old('description') }}</textarea>
        </div>
      </div>
      <div class="row">
        <div class="field-m">
          <label for="flag_visitor_summary">Message to the visitor (optional)</label>
          <textarea id="flag_visitor_summary" name="visitor_summary" maxlength="500"
                    placeholder="Shown in the visitor's notification and Compliance Record.">{{ old('visitor_summary') }}</textarea>
          <p class="field-hint">Shown to the visitor. Keep it short and factual; do not copy internal notes here.</p>
        </div>
      </div>
      <div class="row cols-2">
        <div class="field-m">
          <label for="flag_duration">How long?</label>
          <select id="flag_duration" name="duration" required>
            @foreach (\App\Models\VisitorFlag::DURATIONS as $value => $label)
              <option value="{{ $value }}" @selected(old('duration', '30') === (string) $value)>{{ $label }}</option>
            @endforeach
          </select>
          <p class="field-hint">While the flag applies, this visitor is automatically rejected from visitation and their upcoming visits are cancelled. It ends automatically after this time, or when resolved.</p>
        </div>
      </div>
      <button class="btn btn-blue" type="submit">Add Flag</button>
    </form>
  </details>
</div>

{{-- ================= ACTIVITY HISTORY ================= --}}
<div class="panel" style="margin-top:20px;">
  <div class="panel-header">
    <h2>Activity History</h2>
    <a class="row-action" href="{{ route('activity-log.index', ['q' => $visitor->full_name]) }}">Open in Activity Log</a>
  </div>
  {{-- Latest 5 events; the rest (and "Registered") behind Show all. --}}
  @if ($activity->count() <= 5)
    @include('partials.activity-timeline', ['entries' => $activity, 'registeredAt' => $visitor->created_at])
  @else
    @include('partials.activity-timeline', ['entries' => $activity->take(5)])
    <details style="margin-top:8px;">
      <summary class="row-action" style="cursor:pointer;">Show {{ $activity->count() - 5 + 1 }} older</summary>
      <div class="timeline-scroll" style="margin-top:8px;">
        @include('partials.activity-timeline', ['entries' => $activity->slice(5)->values(), 'registeredAt' => $visitor->created_at])
      </div>
    </details>
  @endif
</div>
@endsection
