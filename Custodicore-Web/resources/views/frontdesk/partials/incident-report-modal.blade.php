{{--
    Gate incident report: one dialog for the three buttons on the
    Check-In / Check-Out page (each marked data-incident-report):
      - #incidentDenyBtn         after a check-in scan → Deny Entry / Report Violation
      - #qrCheckoutReportBtn     after a check-out scan → Report Incident
      - #manualCheckoutReportBtn a visitor picked from "inside" → Report Incident
    A button is shown once its visit is known (events from
    resources/js/frontdesk-checkin.js and the manual check-out search).

    Sends POST front-desk/visits/{visit}/incident-report (JSON). The report
    is `pending_review` for the Records Officer; the Front Desk never
    suspends anyone, and check-out is never blocked.
--}}
<dialog id="incidentReportModal" class="cc-modal">
    <form id="incidentReportForm" class="space-y-sm" novalidate>
        @csrf
        <input type="hidden" name="deny_entry" value="0">

        <div class="flex items-center justify-between">
            <p id="incidentReportTitle" class="text-card-title">Report Incident</p>
            <button type="button" class="cc-modal-close" data-incident-close>Close</button>
        </div>

        <p id="incidentReportVisitor" class="text-metadata text-text-secondary"></p>

        <div id="incidentReportFields" class="space-y-sm">
            <p id="incidentDenyNote" class="hidden rounded-lg border border-red-200 bg-red-50 p-sm text-metadata text-red-700">
                The visitor will not be admitted for this visit and cannot enter again today. Their QR pass is voided.
                The Records Officer reviews the report and decides on any suspension.
            </p>

            <label for="incidentCategory" class="cc-label">Violation category</label>
            <select id="incidentCategory" name="flag_type" required class="cc-input">
                <option value="">Choose…</option>
                @foreach (\App\Models\VisitorFlag::REPORT_TYPES as $type)
                    <option value="{{ $type }}">{{ ucwords(str_replace('_', ' ', $type)) }}</option>
                @endforeach
            </select>

            <label for="incidentDescription" class="cc-label">What happened (internal)</label>
            <textarea id="incidentDescription" name="description" rows="3" minlength="10" maxlength="1000" required
                      class="cc-input h-auto py-sm" placeholder="Describe what happened, where and when."></textarea>

            <label for="incidentAction" class="cc-label">
                Action at the gate <span id="incidentActionHint" class="font-normal text-text-secondary">(optional)</span>
            </label>
            <input id="incidentAction" name="action_taken" type="text" maxlength="255" class="cc-input"
                   placeholder="e.g. Blade confiscated; turned over to the duty officer">
        </div>

        <div id="incidentReportError" role="alert"
             class="hidden rounded-lg border border-red-200 bg-red-50 p-sm text-body font-semibold text-red-700"></div>
        <div id="incidentReportSuccess" role="status"
             class="hidden rounded-lg border border-green-200 bg-green-50 p-sm text-body font-semibold text-green-700"></div>

        <div class="flex justify-end gap-sm pt-sm">
            <button type="button" class="cc-btn-secondary" data-incident-close id="incidentCancelBtn">Cancel</button>
            <button type="submit" class="cc-btn-secondary text-danger" id="incidentSubmitBtn">Send Report</button>
            <button type="button" class="hidden cc-btn-primary" id="incidentDoneBtn">Done</button>
        </div>
    </form>
</dialog>

<script>
(function () {
    const dialog = document.getElementById('incidentReportModal');
    const form = document.getElementById('incidentReportForm');
    if (!dialog || !form) return;

    const el = (id) => document.getElementById(id);
    const buttons = {
        deny: el('incidentDenyBtn'),
        manualDeny: el('manualDenyBtn'),
        qr: el('qrCheckoutReportBtn'),
        manual: el('manualCheckoutReportBtn'),
    };
    let current = null; // { visitId, deny }

    // Show a button once its visit is known; hide it when cleared.
    function arm(button, detail) {
        if (!button) return;
        const id = detail && detail.visitRequestId;
        if (id) {
            button.dataset.visitId = id;
            button.dataset.visitorName = detail.visitorName || '';
            button.dataset.visitorId = detail.visitorId != null ? String(detail.visitorId) : '';
            button.dataset.pdlName = detail.pdlName || '';
            button.classList.remove('hidden');
        } else {
            delete button.dataset.visitId;
            button.classList.add('hidden');
        }
    }

    // "Visitor: Juan Dela Cruz · Visitor ID: 12 · Visiting: Pedro Santos (PDL-0042)",
    // so the officer can check it is the right person before denying entry.
    function visitorLine(button) {
        const d = button.dataset;
        return [
            d.visitorName ? 'Visitor: ' + d.visitorName : '',
            d.visitorId ? 'Visitor ID: ' + d.visitorId : '',
            d.pdlName && d.pdlName !== '—' ? 'Visiting: ' + d.pdlName : '',
        ].filter(Boolean).join(' · ');
    }

    window.addEventListener('custodicore:checkin-scanned', (e) => arm(buttons.deny, e.detail));
    window.addEventListener('custodicore:checkin-scan-reset', () => arm(buttons.deny, null));
    window.addEventListener('custodicore:checkin-manual-selected', (e) => arm(buttons.manualDeny, e.detail));
    window.addEventListener('custodicore:checkout-scanned', (e) => arm(buttons.qr, e.detail));
    window.addEventListener('custodicore:checkout-manual-selected', (e) => arm(buttons.manual, e.detail));

    function message(box, text) {
        box.textContent = text || '';
        box.classList.toggle('hidden', !text);
    }

    function syncActionRequired() {
        const prohibited = el('incidentCategory').value === 'prohibited_item_attempt';
        el('incidentAction').required = prohibited;
        el('incidentActionHint').textContent = prohibited ? '(required: the item and what was done with it)' : '(optional)';
    }
    el('incidentCategory').addEventListener('change', syncActionRequired);

    function open(button) {
        const deny = button.dataset.incidentDeny === '1';
        current = { visitId: button.dataset.visitId, deny };
        form.reset();
        form.elements.deny_entry.value = deny ? '1' : '0';
        el('incidentReportTitle').textContent = deny ? 'Deny Entry / Report Violation' : 'Report Incident';
        el('incidentReportVisitor').textContent = visitorLine(button);
        el('incidentDenyNote').classList.toggle('hidden', !deny);
        el('incidentReportFields').classList.remove('hidden');
        el('incidentSubmitBtn').classList.remove('hidden');
        el('incidentSubmitBtn').textContent = deny ? 'Deny Entry and Report' : 'Send Report';
        el('incidentSubmitBtn').disabled = false;
        el('incidentCancelBtn').classList.remove('hidden');
        el('incidentDoneBtn').classList.add('hidden');
        message(el('incidentReportError'), '');
        message(el('incidentReportSuccess'), '');
        syncActionRequired();
        dialog.showModal();
    }

    document.addEventListener('click', (e) => {
        const button = e.target.closest('[data-incident-report]');
        if (button && button.dataset.visitId) open(button);
        if (e.target.closest('[data-incident-close]')) dialog.close();
    });

    el('incidentDoneBtn').addEventListener('click', () => {
        // A denied visit is closed: start the gate page fresh.
        if (current && current.deny) window.location.reload();
        dialog.close();
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!current) return;
        if (!form.reportValidity()) return;

        const submit = el('incidentSubmitBtn');
        submit.disabled = true;
        message(el('incidentReportError'), '');

        try {
            const response = await fetch('/front-desk/visits/' + encodeURIComponent(current.visitId) + '/incident-report', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': form.elements._token.value,
                },
                body: JSON.stringify({
                    flag_type: form.elements.flag_type.value,
                    description: form.elements.description.value,
                    action_taken: form.elements.action_taken.value,
                    deny_entry: current.deny,
                }),
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok || !data.success) {
                const first = data.errors ? Object.values(data.errors).flat()[0] : null;
                throw new Error(first || data.message || 'The report could not be sent.');
            }

            el('incidentReportFields').classList.add('hidden');
            submit.classList.add('hidden');
            el('incidentCancelBtn').classList.add('hidden');
            el('incidentDoneBtn').classList.remove('hidden');
            message(el('incidentReportSuccess'), data.message);
        } catch (error) {
            message(el('incidentReportError'), error.message || 'The report could not be sent. Please try again.');
            submit.disabled = false;
        }
    });
})();
</script>
