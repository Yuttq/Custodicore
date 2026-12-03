// Date finders of the ID expiry scan (public/js/id-expiry-scan.js).
// Run: node --test tests/js/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

// Run the browser script as a browser would (a plain script, not a module)
// and take the finders it exposes as IdExpiryScan.
const sandbox = {};
sandbox.globalThis = sandbox;
vm.runInNewContext(readFileSync(new URL('../../public/js/id-expiry-scan.js', import.meta.url), 'utf8'), sandbox);
const { findExpiryDate, findExpiryInLines, findInResult, mrzExpiry, mrzCheckDigit, datesIn, checkIdentity } = sandbox.IdExpiryScan;

const TODAY = '2026-12-02';
// Copied into this realm, so deepEqual compares plain objects.
const plain = (found) => (found ? { ...found } : found);
const find = (text) => plain(findExpiryDate(text, TODAY));
const line = (text, x0, y0, x1, y1) => ({ text, bbox: { x0, y0, x1, y1 } });

// ----------------------------------------------------------- plain text

test('LTO driver\'s license: year-first date after "Expiration Date"', () => {
  const text = `REPUBLIC OF THE PHILIPPINES
LAND TRANSPORTATION OFFICE
DRIVER'S LICENSE
DELA CRUZ, JUAN SANTOS
License No. Expiration Date Agency Code
N01-12-345678 2028/03/04 N01`;
  assert.deepEqual(find(text), { date: '2028-03-04', how: 'label' });
});

test('label on one line, date on the next', () => {
  assert.deepEqual(find('VALID UNTIL\n04 MAR 2029'), { date: '2029-03-04', how: 'label' });
  assert.deepEqual(find('Date of Expiry\nMarch 4, 2029'), { date: '2029-03-04', how: 'label' });
});

test('month-name and numeric formats', () => {
  assert.equal(find('Expiry: 4 March 2030').date, '2030-03-04');
  assert.equal(find('EXP DATE MAR 04 2030').date, '2030-03-04');
  assert.equal(find('Valid thru 03/04/2030').date, '2030-03-04', 'month first');
  assert.equal(find('Valid thru 25/03/2030').date, '2030-03-25', 'day first when it cannot be a month');
});

test('common OCR slips in digits are fixed', () => {
  assert.equal(find('EXPIRATION DATE 2O28/O3/O4').date, '2028-03-04');
});

test('without a label, the only future date is offered as a weaker guess', () => {
  const text = `UNIFIED MULTI-PURPOSE ID
DATE OF BIRTH 1990/05/10
2029/08/15`;
  assert.deepEqual(find(text), { date: '2029-08-15', how: 'latest' });
});

test('birth and issue dates are never taken as the expiry', () => {
  assert.equal(find('Date of Birth 2030/01/01'), null);
  assert.equal(find('Date Issued\n2030/01/01'), null);
});

test('nothing found: null (the officer types or selects the date)', () => {
  assert.equal(find('PHILIPPINE IDENTIFICATION CARD\nPCN 1234-5678-9012-3456'), null);
  assert.equal(find(''), null);
  assert.equal(find('Expiry: 2028/02/30'), null, 'an impossible date is ignored');
});

test('two possible future dates without a label: no guess', () => {
  assert.equal(find('2029/01/01\n2030/01/01'), null);
});

// ------------------------------------------------------------- passport

test('MRZ check digit follows ICAO 9303', () => {
  assert.equal(mrzCheckDigit('310304'), 9);
  assert.equal(mrzCheckDigit('900510'), 1);
  assert.equal(mrzCheckDigit('P1234567A'), 1);
});

test('passport machine-readable lines give the expiry when the check digit matches', () => {
  const text = `P<PHLDELA<CRUZ<<JUAN<SANTOS<<<<<<<<<<<<<<<<<<
P1234567A1PHL9005101M3103049<<<<<<<<<<<<<<`;
  assert.deepEqual(find(text), { date: '2031-03-04', how: 'mrz' });
  assert.equal(mrzExpiry('P1234567A1PHL9005101M 310304 9<<<<'), '2031-03-04', 'spaces from OCR are ignored');
});

test('a misread MRZ digit (check digit fails) is not filled in', () => {
  assert.equal(mrzExpiry('P1234567A1PHL9005101M3103059<<<<<<<<<<<<<<'), null);
});

// ------------------------------------------------------- line positions

test('LTO layout: date under "Expiration Date" in a row of several labels', () => {
  // The label row holds three labels; the values row below holds three values.
  const lines = [
    line('DRIVER\'S LICENSE', 300, 40, 700, 80),
    line('Date of Birth', 420, 180, 600, 205),
    line('1990/05/10', 420, 210, 580, 235),
    line('License No. Expiration Date Agency Code', 100, 300, 900, 325),
    line('N01-12-345678 2028/03/04 N01', 100, 330, 900, 355),
  ];
  assert.deepEqual(plain(findExpiryInLines(lines)), { date: '2028-03-04', how: 'label' });
});

test('value on a separate line to the right of the label', () => {
  const lines = [
    line('Valid Until', 100, 400, 260, 425),
    line('2029/07/31', 300, 401, 460, 426),
  ];
  assert.deepEqual(plain(findExpiryInLines(lines)), { date: '2029-07-31', how: 'label' });
});

test('a birth date below the label is skipped, the expiry under it is taken', () => {
  const lines = [
    line('EXPIRY DATE', 500, 100, 700, 125),
    line('DATE OF BIRTH 1990/01/01', 480, 130, 780, 155),
    line('2030/12/31', 500, 160, 660, 185),
  ];
  assert.deepEqual(plain(findExpiryInLines(lines)), { date: '2030-12-31', how: 'label' });
});

test('findInResult falls back to plain text when positions find nothing', () => {
  const data = { lines: [line('UMID', 0, 0, 100, 20)], text: 'UMID\n2029/08/15' };
  assert.deepEqual(plain(findInResult(data, TODAY)), { date: '2029-08-15', how: 'latest' });
});

// ------------------------------------------------- "Select date on ID"

test('a selected date is read in any common format', () => {
  assert.deepEqual([...datesIn('2028/03/04')], ['2028-03-04']);
  assert.deepEqual([...datesIn('04 MAR 2028')], ['2028-03-04']);
  assert.deepEqual([...datesIn('MAR. 04, 2028')], ['2028-03-04']);
  assert.deepEqual([...datesIn('Valid Until: 2O28-O3-O4')], ['2028-03-04']);
});

// ----------------------------------- matches what the visitor gave?

const statusOf = (results) => Object.fromEntries([...results].map((r) => [r.key, r.status]));

const LICENSE_TEXT = `SAMPLE DRIVER'S LICENSE
Last Name, First Name, Middle Name
DELA CRUZ, JUAN SANTOS
Nationality Sex Date of Birth
PHL M 1990/05/10
License No. Expiration Date Agency Code
X00-12-345678 2028/03/04 X00`;

test('name, birthday and ID number all match', () => {
  const r = checkIdentity(LICENSE_TEXT, {
    first: 'Juan', middle: 'Santos', last: 'Dela Cruz', birth: '1990-05-10', idNumber: 'X00 12 345678',
  });
  assert.deepEqual(statusOf(r), { name: 'ok', birth: 'ok', number: 'ok' });
});

test('another person on the ID is flagged', () => {
  const r = checkIdentity(LICENSE_TEXT, { first: 'Ramon', last: 'Villanueva', birth: '1985-11-20', idNumber: 'N99-00-111111' });
  assert.deepEqual(statusOf(r), { name: 'missing', birth: 'missing', number: 'missing' });
});

test('only the last name found is a partial match', () => {
  const r = checkIdentity(LICENSE_TEXT, { first: 'Pedro', last: 'Dela Cruz' });
  assert.equal(statusOf(r).name, 'partial');
});

test('accents, case, run-together surnames and OCR slips in numbers are tolerated', () => {
  const r = checkIdentity('DELACRUZ, JUAN\nX0O-12-34S678\n10/05/1990', {
    first: 'Juán', last: 'Dela Cruz', birth: '1990-05-10', idNumber: 'X00-12-345678',
  });
  // 10/05/1990 is read month first (Oct 5) but day first it is May 10: still a match.
  assert.deepEqual(statusOf(r), { name: 'ok', birth: 'ok', number: 'ok' });
});

test('passport: name and birthday from the machine-readable lines', () => {
  const r = checkIdentity(`P<PHLSANTOS<<MARIA<LUISA<<<<<<<<<<<<<<<<<<<<
P1234567A1PHL9005101F3103049<<<<<<<<<<<<<<00`, {
    first: 'Maria Luisa', last: 'Santos', birth: '1990-05-10', idNumber: 'P1234567A',
  });
  assert.deepEqual(statusOf(r), { name: 'ok', birth: 'ok', number: 'ok' });
});

test('older records with only a full name, and nothing to compare', () => {
  assert.equal(statusOf(checkIdentity(LICENSE_TEXT, { full: 'Juan Santos Dela Cruz' })).name, 'ok');
  assert.equal(statusOf(checkIdentity(LICENSE_TEXT, { full: 'Juan Reyes' })).name, 'partial');
  assert.deepEqual([...checkIdentity(LICENSE_TEXT, {})], []);
  assert.deepEqual([...checkIdentity(LICENSE_TEXT, { idNumber: 'PENDING' })], [], 'placeholder number is skipped');
});
