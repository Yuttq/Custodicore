import test from 'node:test';
import assert from 'node:assert/strict';

import {
  formatRecordDate,
  normalizeComplianceRecords,
  recordPresentation,
  statusPresentation,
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

test('each status has a title and tone', () => {
  assert.equal(statusPresentation('clear').tone, 'success');
  assert.equal(statusPresentation('on_hold').title, 'Account On Hold');
  assert.equal(statusPresentation('suspended').tone, 'danger');
  assert.equal(statusPresentation('barred').title, 'Visitation Barred');
});

test('each record says how long it applies', () => {
  assert.equal(recordPresentation({ state: 'active', until: '2026-11-06', resolvedOn: null }).detail,
    'Applies until Nov 6, 2026');
  assert.equal(recordPresentation({ state: 'active', until: null, resolvedOn: null }).detail,
    'Applies until the facility resolves it');
  assert.equal(recordPresentation({ state: 'expired', until: '2026-10-03', resolvedOn: null }).chip, 'Ended');
  assert.equal(recordPresentation({ state: 'resolved', until: null, resolvedOn: '2026-09-20' }).detail,
    'Resolved Sep 20, 2026');
});
