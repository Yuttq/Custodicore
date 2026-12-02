{{--
    One Warden restriction action: a <dialog> with a required reason (and,
    for Revise, the new end), sent with the Warden's password
    (data-password-confirm → partials/password-confirm; enforced by the
    `reauth` route). Used by admin/visitors/show.

    $id       dialog id          $action   form URL
    $title    dialog title       $intro    what the action does
    $button   submit label       $confirm  password-popup message
    $revise   (bool) add the new-end fields
--}}
<dialog id="{{ $id }}" class="cc-modal">
    <form method="POST" action="{{ $action }}" class="space-y-sm" data-password-confirm="{{ $confirm }}">
        @csrf
        <div class="flex items-center justify-between">
            <p class="text-card-title">{{ $title }}</p>
            <button type="button" class="cc-modal-close" onclick="document.getElementById('{{ $id }}').close()">Close</button>
        </div>
        <p class="text-metadata text-text-secondary">{{ $intro }}</p>

        @if ($revise ?? false)
            <label for="{{ $id }}-end" class="cc-label">New end date</label>
            <input id="{{ $id }}-end" type="date" name="end_date" min="{{ now()->toDateString() }}" class="cc-input">
            <label class="flex items-center gap-sm text-metadata">
                <input type="checkbox" name="until_resolved" value="1"> Until resolved (no end date)
            </label>
        @endif

        <label for="{{ $id }}-reason" class="cc-label">Reason (required, internal)</label>
        <textarea id="{{ $id }}-reason" name="reason" rows="2" minlength="10" maxlength="500" required
                  class="cc-input h-auto py-sm"></textarea>

        <div class="flex justify-end gap-sm pt-sm">
            <button type="button" class="cc-btn-secondary" onclick="document.getElementById('{{ $id }}').close()">Cancel</button>
            <button type="submit" class="cc-btn-secondary text-danger">{{ $button }}</button>
        </div>
    </form>
</dialog>
