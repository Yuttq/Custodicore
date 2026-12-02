{{--
  Warning under a relationship document when the exact same file was also
  uploaded elsewhere (RelationshipDocument::duplicates()).
  Expects: $doc — RelationshipDocument
--}}
@php $dupes = $doc->duplicates(); @endphp
@if ($dupes->isNotEmpty())
  <div class="doc-dup" role="alert">
    <strong>Same file also uploaded as:</strong>
    <ul>
      @foreach ($dupes as $dupe)
        <li>
          {{ $dupe->label() }} ·
          @if ($dupe->visitor_id === $doc->visitor_id)
            by this visitor
          @elseif ($dupe->visitor)
            by <a href="{{ route('visitor.show', $dupe->visitor_id) }}" target="_blank" rel="noopener">{{ $dupe->visitor->full_name }}</a>
          @else
            by another visitor
          @endif
          · uploaded {{ $dupe->uploaded_at?->format('M j, Y') }}
        </li>
      @endforeach
    </ul>
    <div>One document should not prove two things or two people. Check it closely before approving.</div>
  </div>
@endif
