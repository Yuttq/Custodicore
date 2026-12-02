/**
 * Compliance Record (Profile › Compliance Record) from
 * GET /api/me/compliance-records:
 *   { status: { state: clear|on_hold|suspended|barred, message, until },
 *     records: [{ id, type, typeLabel, summary, state: active|expired|resolved,
 *                 recordedOn, until, resolvedOn }] }
 * The backend sends confirmed violations only; pending and dismissed
 * reports never reach the app.
 */

const STATES = ['clear', 'on_hold', 'suspended', 'barred'];
const RECORD_STATES = ['active', 'expired', 'resolved'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** Notification type the backend uses for every compliance notice. */
export const COMPLIANCE_NOTIFICATION_TYPE = 'compliance_record';

/** @param {unknown} v */
function text(v) {
  return typeof v === 'string' && v.trim() ? v.trim() : null;
}

/** @param {unknown} v — YYYY-MM-DD or null */
function isoDate(v) {
  return typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v) ? v : null;
}

/**
 * "Nov 6, 2026" for a YYYY-MM-DD date (no time-zone shift), else ''.
 * @param {string | null | undefined} iso
 */
export function formatRecordDate(iso) {
  const d = isoDate(iso);
  if (!d) return '';
  const [y, m, day] = d.split('-').map(Number);
  if (m < 1 || m > 12) return '';
  return `${MONTHS[m - 1]} ${day}, ${y}`;
}

/**
 * The response in a safe shape; unknown states fall back to clear/active
 * so a newer backend never crashes an older app.
 * @param {unknown} response
 */
export function normalizeComplianceRecords(response) {
  const r = /** @type {any} */ (response) ?? {};
  const s = r.status ?? {};
  const state = STATES.includes(s.state) ? s.state : 'clear';

  const records = (Array.isArray(r.records) ? r.records : [])
    .filter((row) => row && typeof row === 'object' && row.id != null)
    .map((row) => ({
      id: String(row.id),
      typeLabel: text(row.typeLabel) ?? 'Violation',
      summary: text(row.summary),
      state: RECORD_STATES.includes(row.state) ? row.state : 'active',
      recordedOn: isoDate(row.recordedOn),
      until: isoDate(row.until),
      resolvedOn: isoDate(row.resolvedOn),
    }));

  return {
    status: { state, message: text(s.message), until: isoDate(s.until) },
    records,
  };
}

/**
 * The one status card: title, icon, tone and its short lines. When the
 * account is clear and has no records, the card also says so, so the
 * screen needs no separate empty panel.
 * @param {{ state: string; message: string | null; until: string | null }} status
 * @param {number} recordCount
 */
export function statusSummary(status, recordCount) {
  switch (status.state) {
    case 'barred':
      return {
        title: 'Visitation barred', icon: 'ban-outline', tone: 'danger',
        lines: [status.message ?? 'You can no longer book visits.'],
      };
    case 'suspended':
      return {
        title: 'Visits suspended', icon: 'alert-circle-outline', tone: 'danger',
        lines: [status.until ? `Until ${formatRecordDate(status.until)}` : 'Until the facility resolves it'],
      };
    case 'on_hold':
      return {
        title: 'Account on hold', icon: 'pause-circle-outline', tone: 'warning',
        lines: [status.message ?? 'Your account is on hold pending review by the facility.'],
      };
    default:
      return {
        title: 'Clear', icon: 'shield-checkmark-outline', tone: 'success',
        lines: recordCount === 0
          ? ['No violations on record.', 'You may book visits.']
          : ['You may book visits.'],
      };
  }
}

/**
 * Chip and the one meta line of a history row:
 * "Oct 1, 2026 · until Nov 6, 2026", "… · resolved Sep 20, 2026",
 * "… · ended Oct 3, 2026" or "… · until resolved".
 * @param {{ state: string; recordedOn: string | null; until: string | null; resolvedOn: string | null }} record
 */
export function recordPresentation(record) {
  const recorded = formatRecordDate(record.recordedOn);
  let chip = 'Active';
  let tone = 'danger';
  let span;
  if (record.state === 'resolved') {
    chip = 'Resolved';
    tone = 'neutral';
    span = record.resolvedOn ? `resolved ${formatRecordDate(record.resolvedOn)}` : 'resolved';
  } else if (record.state === 'expired') {
    chip = 'Ended';
    tone = 'neutral';
    span = record.until ? `ended ${formatRecordDate(record.until)}` : 'ended';
  } else {
    span = record.until ? `until ${formatRecordDate(record.until)}` : 'until resolved';
  }
  return { chip, tone, meta: recorded ? `${recorded} · ${span}` : span.charAt(0).toUpperCase() + span.slice(1) };
}
