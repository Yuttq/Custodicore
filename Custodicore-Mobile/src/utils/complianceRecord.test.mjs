import test from 'node:test';
import assert from 'node:assert/strict';

import {
  formatRecordDate,
  normalizeComplianceRecords,
  recordPresentation,
  statusSummary,
} from './complianceRecord.js';

test('a clear account with no records', () => {
  assert.deepEqual(
    normalizeComplianceRecords({ status: { state: 'clear', message: 'Good standing.', until: null }, records: [] }),
    { status: { state: 'clear', message: 'Good standing.', until: null }, records: [] },
  );
});

test('a missing or odd response never crashes and reads as clear', () => {
  for (const bad of [null, undefined, 'oops', {}, { status: { state: 'unknown' }, records: 'x' }]) {
    const out = normalizeComplianceRecords(bad);
    assert.equal(out.status.state, 'clear');
    assert.deepEqual(out.records, []);
  }
});

test('records keep only the allowlisted fields', () => {
  const out = normalizeComplianceRecords({
    status: { state: 'suspended', message: 'Until Nov 6.', until: '2026-11-06' },
    records: [
      {
        id: 7, type: 'rule_violation', typeLabel: 'Rule Violation', summary: ' Late return. ',
        state: 'active', recordedOn: '2026-10-01', until: '2026-11-06', resolvedOn: null,
        description: 'internal',
      },
      { typeLabel: 'no id is skipped' },
    ],
  });
  assert.equal(out.status.until, '2026-11-06');
  assert.deepEqual(out.records, [{
    id: '7', typeLabel: 'Rule Violation', summary: 'Late return.', state: 'active',
    recordedOn: '2026-10-01', until: '2026-11-06', resolvedOn: null,
  }]);
});

test('dates format without a time-zone shift', () => {
  assert.equal(formatRecordDate('2026-11-06'), 'Nov 6, 2026');
  assert.equal(formatRecordDate('2026-01-31'), 'Jan 31, 2026');
  assert.equal(formatRecordDate('bad'), '');
  assert.equal(formatRecordDate(null), '');
});

test('clear with no records says so in the one card', () => {
  const s = statusSummary({ state: 'clear', message: 'x', until: null }, 0);
  assert.equal(s.title, 'Clear');
  assert.equal(s.tone, 'success');
  assert.deepEqual(s.lines, ['No violations on record.', 'You may book visits.']);
  assert.deepEqual(statusSummary({ state: 'clear', message: 'x', until: null }, 2).lines, ['You may book visits.']);
});

test('suspended, on hold and barred cards', () => {
  assert.deepEqual(statusSummary({ state: 'suspended', message: 'm', until: '2026-11-06' }, 1).lines, ['Until Nov 6, 2026']);
  assert.deepEqual(statusSummary({ state: 'suspended', message: 'm', until: null }, 1).lines, ['Until the facility resolves it']);
  const hold = statusSummary({ state: 'on_hold', message: 'Held pending review.', until: null }, 0);
  assert.equal(hold.tone, 'warning');
  assert.deepEqual(hold.lines, ['Held pending review.']);
  assert.equal(statusSummary({ state: 'barred', message: 'Limit reached.', until: null }, 3).tone, 'danger');
});

test('each history row has one short meta line', () => {
  assert.deepEqual(recordPresentation({ state: 'active', recordedOn: '2026-10-01', until: '2026-11-06', resolvedOn: null }),
    { chip: 'Active', tone: 'danger', meta: 'Oct 1, 2026 · until Nov 6, 2026' });
  assert.equal(recordPresentation({ state: 'active', recordedOn: '2026-10-01', until: null, resolvedOn: null }).meta,
    'Oct 1, 2026 · until resolved');
  assert.equal(recordPresentation({ state: 'resolved', recordedOn: '2026-09-10', until: null, resolvedOn: '2026-09-20' }).meta,
    'Sep 10, 2026 · resolved Sep 20, 2026');
  assert.equal(recordPresentation({ state: 'expired', recordedOn: null, until: '2026-10-03', resolvedOn: null }).meta,
    'Ended Oct 3, 2026');
});
