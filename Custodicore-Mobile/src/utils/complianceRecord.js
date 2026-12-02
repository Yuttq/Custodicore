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
 * Title, icon and tone of the status card.
 * @param {'clear'|'on_hold'|'suspended'|'barred'} state
 */
export function statusPresentation(state) {
  switch (state) {
    case 'barred':
      return { title: 'Visitation Barred', icon: 'ban-outline', tone: 'danger' };
    case 'suspended':
      return { title: 'Visits Suspended', icon: 'alert-circle-outline', tone: 'danger' };
    case 'on_hold':
      return { title: 'Account On Hold', icon: 'pause-circle-outline', tone: 'warning' };
    default:
      return { title: 'Clear', icon: 'shield-checkmark-outline', tone: 'success' };
  }
}

/**
 * Chip label and the one line under a record: how long it applies.
 * @param {{ state: string; until: string | null; resolvedOn: string | null }} record
 */
export function recordPresentation(record) {
  if (record.state === 'resolved') {
    return {
      chip: 'Resolved',
      tone: 'neutral',
      detail: record.resolvedOn ? `Resolved ${formatRecordDate(record.resolvedOn)}` : 'Resolved',
    };
  }
  if (record.state === 'expired') {
    return {
      chip: 'Ended',
      tone: 'neutral',
      detail: record.until ? `Ended ${formatRecordDate(record.until)}` : 'Ended',
    };
  }
  return {
    chip: 'Active',
    tone: 'danger',
    detail: record.until
      ? `Applies until ${formatRecordDate(record.until)}`
      : 'Applies until the facility resolves it',
  };
}
