/** @typedef {'all' | 'visits' | 'updates' | 'system'} NotificationFilterKey */
/** @typedef {'visits' | 'updates' | 'system'} NotificationCategory */
/** @typedef {'success' | 'warning' | 'information'} NotificationTone */
/** @typedef {'today' | 'yesterday' | 'thisWeek' | 'earlier'} NotificationDateGroupKey */

export const NOTIFICATION_FILTERS = [
  { key: 'all', label: 'All' },
  { key: 'visits', label: 'Visits' },
  { key: 'updates', label: 'Updates' },
  { key: 'system', label: 'System' },
];

export const NOTIFICATION_GROUP_ORDER = ['today', 'yesterday', 'thisWeek', 'earlier'];

export const NOTIFICATION_GROUP_LABELS = {
  today: 'Today',
  yesterday: 'Yesterday',
  thisWeek: 'This Week',
  earlier: 'Earlier',
};

/**
 * @param {Date} date
 */
function startOfDay(date) {
  const next = new Date(date);
  next.setHours(0, 0, 0, 0);
  return next;
}

/**
 * @param {string | null | undefined} isoDate
 * @returns {NotificationDateGroupKey}
 */
export function getNotificationDateGroup(isoDate) {
  if (!isoDate) return 'earlier';
  const parsed = new Date(isoDate);
  if (Number.isNaN(parsed.getTime())) return 'earlier';

  const today = startOfDay(new Date());
  const itemDay = startOfDay(parsed);
  const diffDays = Math.floor((today.getTime() - itemDay.getTime()) / 86_400_000);

  if (diffDays === 0) return 'today';
  if (diffDays === 1) return 'yesterday';

  const dayOfWeek = today.getDay();
  const mondayOffset = dayOfWeek === 0 ? 6 : dayOfWeek - 1;
  const weekStart = new Date(today);
  weekStart.setDate(today.getDate() - mondayOffset);

  if (itemDay >= weekStart) return 'thisWeek';
  return 'earlier';
}

/**
 * @param {Record<string, unknown>} raw
 * @returns {NotificationCategory}
 */
export function inferNotificationCategory(raw) {
  if (typeof raw.category === 'string') {
    const category = raw.category.toLowerCase();
    if (category === 'visits' || category === 'updates' || category === 'system') {
      return category;
    }
    // Backend notification_type values are kept as-is (e.g. `visit_confirmed`);
    // map visit-related types onto the Visits filter.
    if (category.startsWith('visit')) return 'visits';
    if (category.startsWith('verification') || category.startsWith('document')) return 'updates';
    // Phase 5B "Add Another PDL" request decisions (e.g. `pdl_request_rejected`).
    if (category.startsWith('pdl_request')) return 'updates';
    // Account and PDL relationship decisions (approved, returned, linked…).
    if (category.startsWith('account_') || category.startsWith('relationship_')) return 'updates';
    // The visitor's own photo (`photo_rejected`) and accepted replacements (`replacement_accepted`).
    if (category.startsWith('photo_') || category.startsWith('replacement_')) return 'updates';
    // Holds, violations and their changes (Profile › Compliance Record).
    if (category === 'compliance_record') return 'updates';
  }
  if (typeof raw.type === 'string') {
    const type = raw.type.toLowerCase();
    if (type === 'visits' || type === 'updates' || type === 'system') {
      return type;
    }
  }

  const title = String(raw.title ?? raw.subject ?? '').toLowerCase();
  if (title.includes('visit')) return 'visits';
  if (
    title.includes('schedule') ||
    title.includes('announcement') ||
    title.includes('update') ||
    title.includes('reminder')
  ) {
    return 'updates';
  }
  return 'system';
}

/**
 * Display tone for compact notification rows (Success / Warning / Information).
 * @param {Record<string, unknown>} raw
 * @returns {NotificationTone}
 */
export function inferNotificationTone(raw) {
  if (typeof raw.tone === 'string') {
    const tone = raw.tone.toLowerCase();
    if (tone === 'success' || tone === 'warning' || tone === 'information') {
      return tone;
    }
  }
  if (typeof raw.type === 'string') {
    const type = raw.type.toLowerCase();
    if (type === 'success' || type === 'warning' || type === 'information') {
      return type;
    }
  }
  // Compliance notices: good news when a hold or bar ends, otherwise a
  // warning (on hold, violation recorded or restored, suspension changed).
  if (typeof raw.category === 'string' && raw.category.toLowerCase() === 'compliance_record') {
    const t = String(raw.title ?? '').trim().toLowerCase();
    return t === 'hold released' || t === 'visitation restored' ? 'success' : 'warning';
  }

  // A not-accepted PDL request or relationship is a warning, although its
  // title ("… Not Approved") contains "approved". So is a rejected ID or
  // document ("Document Not Accepted") and a returned account.
  if (
    typeof raw.category === 'string' &&
    [
      'pdl_request_rejected',
      'document_rejected',
      'relationship_rejected',
      'account_rejected',
      'photo_rejected',
      // Refused at the gate for being late; still inside after the session ended.
      'visit_late_entry',
      'visit_reminder_checkout',
    ].includes(raw.category.toLowerCase())
  ) {
    return 'warning';
  }

  const title = String(raw.title ?? raw.subject ?? '').toLowerCase();
  if (
    title.includes('cancel') ||
    title.includes('maintenance') ||
    title.includes('security') ||
    title.includes('pending') ||
    title.includes('unable')
  ) {
    return 'warning';
  }
  if (
    title.includes('confirm') ||
    title.includes('approved') ||
    title.includes('verified') ||
    title.includes('eligible')
  ) {
    return 'success';
  }
  return 'information';
}

/**
 * @template {{ category: NotificationCategory; createdAt: string | null }} T
 * @param {T[]} items
 * @param {NotificationFilterKey} filter
 * @returns {T[]}
 */
export function filterNotificationsByCategory(items, filter) {
  if (filter === 'all') return items;
  return items.filter((item) => item.category === filter);
}

/**
 * @template {{ createdAt: string | null }} T
 * @param {T[]} items
 * @returns {{ title: string; data: T[]; isFirst: boolean }[]}
 */
export function groupNotificationsByDate(items) {
  /** @type {Record<NotificationDateGroupKey, T[]>} */
  const buckets = {
    today: [],
    yesterday: [],
    thisWeek: [],
    earlier: [],
  };

  items.forEach((item) => {
    const group = getNotificationDateGroup(item.createdAt);
    buckets[group].push(item);
  });

  NOTIFICATION_GROUP_ORDER.forEach((key) => {
    buckets[key].sort(
      (a, b) => new Date(b.createdAt ?? 0).getTime() - new Date(a.createdAt ?? 0).getTime(),
    );
  });

  return NOTIFICATION_GROUP_ORDER.filter((key) => buckets[key].length > 0).map((key, index) => ({
    title: NOTIFICATION_GROUP_LABELS[key],
    data: buckets[key],
    isFirst: index === 0,
  }));
}
